<?php

declare(strict_types=1);

use ParcelMap\Import\CadastralImporter;
use PHPUnit\Framework\TestCase;

final class CadastralImporterTest extends TestCase
{
    private string $dataPath;
    private CadastralImporter $importer;

    protected function setUp(): void
    {
        $this->dataPath = sys_get_temp_dir() . '/parcelmap-' . bin2hex(random_bytes(6));
        mkdir($this->dataPath . '/cache', 0775, true);
        $this->importer = new CadastralImporter($this->dataPath, dirname(__DIR__) . '/config/inspire-cp.gfs');
        $this->seedArchive(file_get_contents(__DIR__ . '/fixtures/659541.xml'));
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dataPath, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($this->dataPath);
    }

    public function testTilePolygonMatchesPublishedParcelDetails(): void
    {
        $snapshot = $this->importer->run([659541 => 'Jičín']);
        self::assertSame($snapshot, $this->currentSnapshot());
        self::assertSame(1, $snapshot['areas'][0]['parcel_count']);
        self::assertEqualsWithDelta(15.3750, $snapshot['bounds'][0], 0.0001);
        self::assertEqualsWithDelta(50.4499, $snapshot['bounds'][1], 0.0001);
        $directory = $this->dataPath . '/snapshots/' . $snapshot['snapshot_id'];

        exec(
            'ogrinfo -ro -json -features ' . escapeshellarg($directory . '/parcels.mbtiles') . ' parcels',
            $output,
            $status,
        );
        self::assertSame(0, $status);
        $tile = json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR);
        $feature = $tile['layers'][0]['features'][0];
        self::assertContains($feature['geometry']['type'], ['Polygon', 'MultiPolygon']);
        $id = $feature['properties']['parcel_id'];
        self::assertSame('CP.fixture-1', $id);

        $details = new PDO("sqlite:{$directory}/parcels.sqlite");
        $query = $details->prepare('SELECT * FROM parcels WHERE parcel_id = ?');
        $query->execute([$id]);
        self::assertSame([
            'parcel_id' => 'CP.fixture-1',
            'parcel_number' => 'st. 4678',
            'cadastral_area_code' => '659541',
            'cadastral_area_name' => 'Jičín',
            'area_m2' => 321.0,
        ], $query->fetch(PDO::FETCH_ASSOC));
    }

    public function testFailedBuildKeepsTheCurrentSnapshot(): void
    {
        $snapshot = $this->importer->run([659541 => 'Jičín']);
        $this->seedArchive('<?xml version="1.0"?><invalid/>');

        try {
            $this->importer->run([659541 => 'Jičín']);
            self::fail('An invalid source must fail the import.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('GDAL failed', $exception->getMessage());
        }

        self::assertSame($snapshot, $this->currentSnapshot());
        self::assertSame([], glob($this->dataPath . '/snapshots/.building-*'));
        $directory = $this->dataPath . '/snapshots/' . $snapshot['snapshot_id'];
        self::assertFileExists($directory . '/parcels.mbtiles');
        self::assertFileExists($directory . '/parcels.sqlite');
    }

    private function seedArchive(string $xml): void
    {
        $archive = new ZipArchive();
        self::assertTrue($archive->open($this->dataPath . '/cache/659541.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE));
        self::assertTrue($archive->addFromString('659541.xml', $xml));
        self::assertTrue($archive->close());
    }

    private function currentSnapshot(): array
    {
        return json_decode(file_get_contents($this->dataPath . '/current.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
