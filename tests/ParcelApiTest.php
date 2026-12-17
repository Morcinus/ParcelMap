<?php

declare(strict_types=1);

use ParcelMap\Web\ParcelApi;
use PHPUnit\Framework\TestCase;

final class ParcelApiTest extends TestCase
{
    private const ID = '20261217T105821Z-76e4496aea5f';

    private string $dataPath;
    private ParcelApi $api;
    private string $tile;

    protected function setUp(): void
    {
        $this->dataPath = sys_get_temp_dir() . '/parcelmap-api-' . bin2hex(random_bytes(6));
        $snapshot = $this->dataPath . '/snapshots/' . self::ID;
        mkdir($snapshot, 0775, true);
        $this->api = new ParcelApi($this->dataPath);

        $tiles = new PDO("sqlite:{$snapshot}/parcels.mbtiles");
        $tiles->exec('CREATE TABLE tiles (zoom_level INTEGER, tile_column INTEGER, tile_row INTEGER, tile_data BLOB)');
        $query = $tiles->prepare('INSERT INTO tiles VALUES (14, 8900, 10078, ?)');
        $this->tile = gzencode('fixture tile');
        $query->bindValue(1, $this->tile, PDO::PARAM_LOB);
        $query->execute();

        $parcels = new PDO("sqlite:{$snapshot}/parcels.sqlite");
        $parcels->exec('CREATE TABLE parcels (parcel_id TEXT PRIMARY KEY, parcel_number TEXT,
            cadastral_area_code TEXT, cadastral_area_name TEXT, area_m2 REAL)');
        $parcels->exec("INSERT INTO parcels VALUES ('CP.fixture-1', 'st. 4678', '659541', 'Jičín', 321)");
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

    public function testCurrentSnapshotRequiresAUsableManifest(): void
    {
        self::assertSame(503, $this->api->handle('GET', '/api/snapshot')->status);
        $data = ['snapshot_id' => self::ID, 'bounds' => [15.3, 50.4, 15.5, 50.5], 'areas' => []];
        file_put_contents($this->dataPath . '/current.json', json_encode($data, JSON_THROW_ON_ERROR));

        $response = $this->api->handle('GET', '/api/snapshot');
        self::assertSame(200, $response->status);
        self::assertSame('no-store', $response->headers['Cache-Control']);
        self::assertSame($data, json_decode($response->body, true, flags: JSON_THROW_ON_ERROR));
    }

    public function testTileUsesTheTmsRowAndReturnsTheStoredGzip(): void
    {
        $prefix = '/api/snapshots/' . self::ID . '/tiles';
        $response = $this->api->handle('GET', $prefix . '/14/8900/6305.pbf');
        self::assertSame(200, $response->status);
        self::assertSame('application/vnd.mapbox-vector-tile', $response->headers['Content-Type']);
        self::assertSame('gzip', $response->headers['Content-Encoding']);
        self::assertSame($this->tile, $response->body);

        $empty = $this->api->handle('GET', $prefix . '/14/8900/10078.pbf');
        self::assertSame(204, $empty->status);
        self::assertSame('', $empty->body);
        self::assertSame(400, $this->api->handle('GET', $prefix . '/14/16384/6305.pbf')->status);
        self::assertSame(400, $this->api->handle('GET', $prefix . '/23/1/1.pbf')->status);
    }

    public function testParcelDetailsComeFromTheRequestedSnapshot(): void
    {
        $prefix = '/api/snapshots/' . self::ID . '/parcels/';
        $response = $this->api->handle('GET', $prefix . 'CP.fixture-1');
        self::assertSame(200, $response->status);
        self::assertSame([
            'parcel_id' => 'CP.fixture-1',
            'parcel_number' => 'st. 4678',
            'cadastral_area_code' => '659541',
            'cadastral_area_name' => 'Jičín',
            'area_m2' => 321,
        ], json_decode($response->body, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(404, $this->api->handle('GET', $prefix . 'missing')->status);
        self::assertSame(404, $this->api->handle('GET', '/api/snapshots/20261217T105821Z-000000000000/parcels/CP.fixture-1')->status);
    }
}
