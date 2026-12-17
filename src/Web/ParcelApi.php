<?php

declare(strict_types=1);

namespace ParcelMap\Web;

use PDO;
use RuntimeException;

final readonly class ParcelApi
{
    private const IMMUTABLE = 'public, max-age=31536000, immutable';

    public function __construct(private string $dataPath)
    {
    }

    public function handle(string $method, string $path): Response
    {
        if ($method !== 'GET') {
            return Response::json(405, ['error' => 'method_not_allowed'], ['Allow' => 'GET']);
        }
        if ($path === '/api/snapshot') {
            return $this->current();
        }
        if (preg_match('~\A/api/snapshots/([^/]+)/tiles/([^/]+)/([^/]+)/([^/]+)\.pbf\z~', $path, $parts)) {
            return $this->tile($parts[1], $parts[2], $parts[3], $parts[4]);
        }
        if (preg_match('~\A/api/snapshots/([^/]+)/parcels/([^/]+)\z~', $path, $parts)) {
            return $this->parcel($parts[1], rawurldecode($parts[2]));
        }
        return Response::json(404, ['error' => 'not_found']);
    }

    private function current(): Response
    {
        $path = $this->dataPath . '/current.json';
        $contents = is_readable($path) && is_file($path) ? file_get_contents($path) : false;
        $snapshot = $contents === false ? null : json_decode($contents, true);
        $id = $snapshot['snapshot_id'] ?? null;
        $bounds = $snapshot['bounds'] ?? null;

        if (!is_string($id) || !is_array($bounds) || !array_is_list($bounds) || count($bounds) !== 4
            || count(array_filter($bounds, is_numeric(...))) !== 4 || !is_array($snapshot['areas'] ?? null)
            || $this->snapshotPath($id) === null) {
            return Response::json(503, ['error' => 'snapshot_unavailable'], ['Cache-Control' => 'no-store']);
        }

        return Response::json(200, $snapshot, ['Cache-Control' => 'no-store']);
    }

    private function tile(string $id, string $z, string $x, string $y): Response
    {
        if (!ctype_digit($z) || !ctype_digit($x) || !ctype_digit($y) || (int) $z > 22) {
            return Response::json(400, ['error' => 'invalid_tile_coordinates']);
        }
        $width = 1 << (int) $z;
        if ((int) $x >= $width || (int) $y >= $width) {
            return Response::json(400, ['error' => 'invalid_tile_coordinates']);
        }
        $directory = $this->snapshotPath($id);
        if ($directory === null) {
            return Response::json(404, ['error' => 'snapshot_not_found']);
        }

        $database = $this->open($directory . '/parcels.mbtiles');
        $query = $database->prepare('SELECT tile_data FROM tiles WHERE zoom_level = ? AND tile_column = ? AND tile_row = ?');
        $query->bindValue(1, (int) $z, PDO::PARAM_INT);
        $query->bindValue(2, (int) $x, PDO::PARAM_INT);
        // The browser counts rows down from the top. MBTiles counts them up from the bottom.
        $query->bindValue(3, $width - 1 - (int) $y, PDO::PARAM_INT);
        $query->execute();
        $tile = $query->fetchColumn();
        if ($tile === false) {
            return new Response(204, ['Cache-Control' => self::IMMUTABLE]);
        }

        return new Response(200, [
            'Content-Type' => 'application/vnd.mapbox-vector-tile',
            'Content-Encoding' => 'gzip',
            'Cache-Control' => self::IMMUTABLE,
        ], $tile);
    }

    private function parcel(string $id, string $parcelId): Response
    {
        if ($parcelId === '' || strlen($parcelId) > 128 || str_contains($parcelId, '/')) {
            return Response::json(400, ['error' => 'invalid_parcel_id']);
        }
        $directory = $this->snapshotPath($id);
        if ($directory === null) {
            return Response::json(404, ['error' => 'snapshot_not_found']);
        }

        $database = $this->open($directory . '/parcels.sqlite');
        $query = $database->prepare(
            'SELECT parcel_id, parcel_number, cadastral_area_code, cadastral_area_name, area_m2
             FROM parcels WHERE parcel_id = ?'
        );
        $query->execute([$parcelId]);
        $parcel = $query->fetch(PDO::FETCH_ASSOC);
        if ($parcel === false) {
            return Response::json(404, ['error' => 'parcel_not_found']);
        }
        return Response::json(200, $parcel, ['Cache-Control' => self::IMMUTABLE]);
    }

    private function snapshotPath(string $id): ?string
    {
        if (!preg_match('/\A[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}\z/', $id)) {
            return null;
        }
        $directory = $this->dataPath . '/snapshots/' . $id;
        if (!is_file($directory . '/parcels.mbtiles') || !is_file($directory . '/parcels.sqlite')) {
            return null;
        }
        return $directory;
    }

    private function open(string $path): PDO
    {
        if (!is_readable($path)) {
            throw new RuntimeException('Snapshot file is not readable.');
        }
        return new PDO('sqlite:' . $path, null, null, [
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);
    }
}
