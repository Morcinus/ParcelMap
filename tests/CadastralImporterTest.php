<?php

declare(strict_types=1);

use ParcelMap\Import\CadastralImporter;
use ParcelMap\Import\CuzkArchive;
use PHPUnit\Framework\TestCase;

final class CadastralImporterTest extends TestCase
{
    private string $dataPath;
    private CadastralImporter $importer;
    private array $responses = [];

    protected function setUp(): void
    {
        $this->dataPath = sys_get_temp_dir() . '/parcelmap-' . bin2hex(random_bytes(6));
        mkdir($this->dataPath . '/cache/cpx', 0775, true);
        $archive = new CuzkArchive(function (string $url, array $requestHeaders, $output): array {
            self::assertNotEmpty($this->responses, "Unexpected request to {$url}");
            [$code, $status, $expectedHeaders, $body, $responseHeaders] = array_shift($this->responses);
            self::assertSame(CuzkArchive::url($code), $url);
            self::assertSame($expectedHeaders, $requestHeaders);
            self::assertSame(strlen($body), fwrite($output, $body));
            return ['status' => $status, 'headers' => $responseHeaders];
        });
        $this->importer = new CadastralImporter($this->dataPath, dirname(__DIR__) . '/config/inspire-cpx.gfs', $archive);
        $this->seedArchive($this->fixtureXml());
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
        self::assertSame([], $this->responses, 'Expected archive requests were not made.');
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
        self::assertSame('CPX.fixture-1', $id);
        self::assertArrayNotHasKey('land_type_link', $feature['properties']);
        self::assertArrayNotHasKey('land_use_link', $feature['properties']);

        $details = new PDO("sqlite:{$directory}/parcels.sqlite");
        $query = $details->prepare('SELECT * FROM parcels WHERE parcel_id = ?');
        $query->execute([$id]);
        self::assertSame([
            'parcel_id' => 'CPX.fixture-1',
            'parcel_number' => 'st. 4678',
            'cadastral_area_code' => '659541',
            'cadastral_area_name' => 'Jičín',
            'area_m2' => 321.0,
            'land_type' => 'Ostatní plocha',
            'land_use' => 'Ostatní komunikace',
        ], $query->fetch(PDO::FETCH_ASSOC));
    }

    public function testUnknownLandUseIsStoredAsNull(): void
    {
        $this->seedArchive(str_replace(
            'xlink:href="https://services.cuzk.cz/registry/codelist/LandUseValue/OtherRoads"',
            'xsi:nil="true" nilReason="http://inspire.ec.europa.eu/codelist/VoidReasonValue/Unknown"',
            $this->fixtureXml(),
        ));
        $snapshot = $this->importer->run([659541 => 'Jičín']);
        $database = new PDO("sqlite:{$this->dataPath}/snapshots/{$snapshot['snapshot_id']}/parcels.sqlite");

        self::assertSame(['land_type' => 'Ostatní plocha', 'land_use' => null], $database->query(
            'SELECT land_type, land_use FROM parcels'
        )->fetch(PDO::FETCH_ASSOC));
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

    public function testFirstRefreshDownloadsAnArchiveAndTheNextRefreshUsesItsEtag(): void
    {
        $cache = $this->dataPath . '/cache/cpx/659541.zip';
        $body = file_get_contents($cache);
        unlink($cache);
        $this->queueResponse('659541', 200, body: $body, headers: [
            'etag' => '"jicin-1"',
            'last-modified' => 'Wed, 16 Dec 2026 01:33:25 GMT',
        ]);
        $this->queueResponse('659541', 304, ['If-None-Match: "jicin-1"']);
        $areas = [659541 => 'Jičín'];
        $legacyArchive = $this->dataPath . '/cache/659541.zip';
        $this->writeArchive($legacyArchive, '659541', '<legacy-archive/>');

        $snapshot = $this->importer->run($areas, refresh: true);

        self::assertSame($snapshot, $this->currentSnapshot());
        self::assertSame($body, file_get_contents($cache));
        self::assertFileExists($legacyArchive);
        self::assertNull($this->importer->run($areas, refresh: true));
        self::assertSame($snapshot, $this->currentSnapshot());
    }

    public function testRefreshRebuildsBothAreasWhenOnlyOneArchiveChanges(): void
    {
        $areas = [659541 => 'Jičín', 776530 => 'Valdice'];
        $before = 'Wed, 16 Dec 2026 00:44:40 GMT';
        $this->queueResponse('659541', 200, body: file_get_contents($this->dataPath . '/cache/cpx/659541.zip'), headers: [
            'etag' => '"jicin-1"',
        ]);
        $this->queueResponse('776530', 200, body: $this->zipContents('776530', $this->fixtureXml('776530')), headers: [
            'last-modified' => $before,
        ]);
        $original = $this->importer->run($areas, refresh: true);
        $this->queueResponse('659541', 304, ['If-None-Match: "jicin-1"']);
        $this->queueResponse(
            '776530',
            200,
            ["If-Modified-Since: {$before}"],
            $this->zipContents('776530', $this->fixtureXml('776530', 444)),
        );

        $updated = $this->importer->run($areas, refresh: true);

        self::assertNotSame($original['snapshot_id'], $updated['snapshot_id']);
        self::assertSame($updated, $this->currentSnapshot());
        self::assertSame(['659541' => 321, '776530' => 444], $this->parcelAreas($updated));
        self::assertSame(['659541' => 321, '776530' => 321], $this->parcelAreas($original));
        self::assertFileExists($this->dataPath . '/snapshots/' . $original['snapshot_id'] . '/parcels.mbtiles');
    }

    public function testIdenticalDownloadKeepsTheSnapshotAndUpdatesTheValidator(): void
    {
        $cache = $this->dataPath . '/cache/cpx/659541.zip';
        $body = file_get_contents($cache);
        $areas = [659541 => 'Jičín'];
        $original = $this->importer->run($areas);
        file_put_contents($cache . '.json', json_encode(['sha256' => str_repeat('0', 64), 'etag' => '"stale"']));
        $this->queueResponse('659541', 200, body: $body, headers: ['etag' => '"jicin-2"']);
        $this->queueResponse('659541', 304, ['If-None-Match: "jicin-2"']);

        self::assertNull($this->importer->run($areas, refresh: true));
        self::assertNull($this->importer->run($areas, refresh: true));
        self::assertSame($original, $this->currentSnapshot());
    }

    public function testLegacySnapshotIsRebuiltOnceEvenWhenTheArchiveBytesAreIdentical(): void
    {
        $areas = [659541 => 'Jičín'];
        $original = $this->importer->run($areas);
        $directory = $this->dataPath . '/snapshots/' . $original['snapshot_id'];
        file_put_contents($directory . '/snapshot.json', json_encode($original));

        $this->queueResponse('659541', 200, body: file_get_contents($this->dataPath . '/cache/cpx/659541.zip'), headers: [
            'etag' => '"jicin-1"',
        ]);
        $this->queueResponse('659541', 304, ['If-None-Match: "jicin-1"']);

        $upgraded = $this->importer->run($areas, refresh: true);
        self::assertNotSame($original['snapshot_id'], $upgraded['snapshot_id']);
        self::assertNull($this->importer->run($areas, refresh: true));
        self::assertSame($upgraded, $this->currentSnapshot());
    }

    public function testRetryPublishesAnAlreadyCachedChangeAfterAnotherAreaFails(): void
    {
        $areas = [659541 => 'Jičín', 776530 => 'Valdice'];
        $this->queueResponse('659541', 200, body: file_get_contents($this->dataPath . '/cache/cpx/659541.zip'), headers: [
            'etag' => '"jicin-1"',
        ]);
        $this->queueResponse('776530', 200, body: $this->zipContents('776530', $this->fixtureXml('776530')), headers: [
            'etag' => '"valdice-1"',
        ]);
        $original = $this->importer->run($areas, refresh: true);

        $this->queueResponse(
            '659541',
            200,
            ['If-None-Match: "jicin-1"'],
            $this->zipContents('659541', $this->fixtureXml(area: 444)),
            ['etag' => '"jicin-2"'],
        );
        $this->queueResponse('776530', 503, ['If-None-Match: "valdice-1"']);
        try {
            $this->importer->run($areas, refresh: true);
            self::fail('An unavailable archive must fail the refresh.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('HTTP 503', $exception->getMessage());
        }
        self::assertSame($original, $this->currentSnapshot());

        $this->queueResponse('659541', 304, ['If-None-Match: "jicin-2"']);
        $this->queueResponse('776530', 304, ['If-None-Match: "valdice-1"']);
        $retried = $this->importer->run($areas, refresh: true);

        self::assertNotSame($original['snapshot_id'], $retried['snapshot_id']);
        self::assertSame($retried, $this->currentSnapshot());
        self::assertSame(['659541' => 444, '776530' => 321], $this->parcelAreas($retried));
    }

    public function testDownloadWithTheWrongZipMemberKeepsTheCacheAndSnapshot(): void
    {
        $areas = [659541 => 'Jičín'];
        $original = $this->importer->run($areas);
        $cache = $this->dataPath . '/cache/cpx/659541.zip';
        $body = file_get_contents($cache);
        $this->queueResponse('659541', 200, body: $this->zipContents('776530', $this->fixtureXml('776530')));
        try {
            $this->importer->run($areas, refresh: true);
            self::fail('An archive with the wrong area document must fail the refresh.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('missing the expected GML document', $exception->getMessage());
        }

        self::assertSame($body, file_get_contents($cache));
        self::assertSame($original, $this->currentSnapshot());
        self::assertSame([], glob($this->dataPath . '/cache/cpx/*.part'));
    }

    private function queueResponse(
        string $code,
        int $status,
        array $expectedHeaders = [],
        string $body = '',
        array $headers = [],
    ): void {
        $this->responses[] = [$code, $status, $expectedHeaders, $body, $headers];
    }

    private function fixtureXml(string $code = '659541', int $area = 321): string
    {
        $xml = file_get_contents(__DIR__ . '/fixtures/659541.xml');
        if ($code !== '659541') {
            $xml = str_replace(['659541', 'CPX.fixture-1', 'Jičín'], [$code, "CPX.fixture-{$code}", 'Valdice'], $xml);
        }
        return str_replace('>321<', ">{$area}<", $xml);
    }

    private function zipContents(string $code, string $xml): string
    {
        $path = $this->dataPath . '/response.zip';
        $this->writeArchive($path, $code, $xml);
        $body = file_get_contents($path);
        unlink($path);
        return $body;
    }

    private function parcelAreas(array $snapshot): array
    {
        $path = $this->dataPath . '/snapshots/' . $snapshot['snapshot_id'] . '/parcels.sqlite';
        $details = new PDO("sqlite:{$path}");
        return array_map(
            intval(...),
            $details->query('SELECT cadastral_area_code, area_m2 FROM parcels ORDER BY cadastral_area_code')->fetchAll(PDO::FETCH_KEY_PAIR),
        );
    }

    private function seedArchive(string $xml): void
    {
        $this->writeArchive($this->dataPath . '/cache/cpx/659541.zip', '659541', $xml);
    }

    private function writeArchive(string $path, string $code, string $xml): void
    {
        $archive = new ZipArchive();
        self::assertTrue($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        self::assertTrue($archive->addFromString("{$code}.xml", $xml));
        self::assertTrue($archive->close());
    }

    private function currentSnapshot(): array
    {
        return json_decode(file_get_contents($this->dataPath . '/current.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
