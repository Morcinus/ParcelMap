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
            return $this->getCurrentSnapshot();
        }
        if (preg_match(
            '~\A/api/snapshots/(?<snapshotId>[^/]+)/tiles/(?<zoom>[^/]+)/(?<x>[^/]+)/(?<y>[^/]+)\.pbf\z~',
            $path,
            $route,
        )) {
            return $this->getTile($route['snapshotId'], $route['zoom'], $route['x'], $route['y']);
        }
        if (preg_match('~\A/api/snapshots/(?<snapshotId>[^/]+)/parcels/(?<parcelId>[^/]+)\z~', $path, $route)) {
            return $this->getParcel($route['snapshotId'], rawurldecode($route['parcelId']));
        }
        return Response::json(404, ['error' => 'not_found']);
    }

    private function getCurrentSnapshot(): Response
    {
        $path = $this->dataPath . '/current.json';
        $contents = is_readable($path) && is_file($path) ? file_get_contents($path) : false;
        $snapshot = $contents === false ? null : json_decode($contents, true);
        $snapshotId = $snapshot['snapshot_id'] ?? null;
        $bounds = $snapshot['bounds'] ?? null;

        if (!is_string($snapshotId) || !is_array($bounds) || !array_is_list($bounds) || count($bounds) !== 4
            || count(array_filter($bounds, is_numeric(...))) !== 4 || !is_array($snapshot['areas'] ?? null)
            || $this->findSnapshotDirectory($snapshotId) === null) {
            return Response::json(503, ['error' => 'snapshot_unavailable'], ['Cache-Control' => 'no-store']);
        }

        return Response::json(200, $snapshot, ['Cache-Control' => 'no-store']);
    }

    private function getTile(string $snapshotId, string $zoom, string $x, string $y): Response
    {
        if (!ctype_digit($zoom) || !ctype_digit($x) || !ctype_digit($y) || (int) $zoom > 22) {
            return Response::json(400, ['error' => 'invalid_tile_coordinates']);
        }
        $zoomLevel = (int) $zoom;
        $tileColumn = (int) $x;
        $xyzRow = (int) $y;
        $tilesPerAxis = 1 << $zoomLevel;
        if ($tileColumn >= $tilesPerAxis || $xyzRow >= $tilesPerAxis) {
            return Response::json(400, ['error' => 'invalid_tile_coordinates']);
        }
        $snapshotDirectory = $this->findSnapshotDirectory($snapshotId);
        if ($snapshotDirectory === null) {
            return Response::json(404, ['error' => 'snapshot_not_found']);
        }

        // The browser counts rows down from the top. MBTiles counts them up from the bottom.
        $tmsRow = $tilesPerAxis - 1 - $xyzRow;
        $database = $this->openReadOnlyDatabase($snapshotDirectory . '/parcels.mbtiles');
        $query = $database->prepare('SELECT tile_data FROM tiles WHERE zoom_level = ? AND tile_column = ? AND tile_row = ?');
        $query->bindValue(1, $zoomLevel, PDO::PARAM_INT);
        $query->bindValue(2, $tileColumn, PDO::PARAM_INT);
        $query->bindValue(3, $tmsRow, PDO::PARAM_INT);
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

    private function getParcel(string $snapshotId, string $parcelId): Response
    {
        if ($parcelId === '' || strlen($parcelId) > 128 || str_contains($parcelId, '/')) {
            return Response::json(400, ['error' => 'invalid_parcel_id']);
        }
        $snapshotDirectory = $this->findSnapshotDirectory($snapshotId);
        if ($snapshotDirectory === null) {
            return Response::json(404, ['error' => 'snapshot_not_found']);
        }

        $database = $this->openReadOnlyDatabase($snapshotDirectory . '/parcels.sqlite');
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

    private function findSnapshotDirectory(string $snapshotId): ?string
    {
        if (!preg_match('/\A[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}\z/', $snapshotId)) {
            return null;
        }
        $directory = $this->dataPath . '/snapshots/' . $snapshotId;
        if (!is_file($directory . '/parcels.mbtiles') || !is_file($directory . '/parcels.sqlite')) {
            return null;
        }
        return $directory;
    }

    private function openReadOnlyDatabase(string $path): PDO
    {
        if (!is_readable($path)) {
            throw new RuntimeException('Snapshot file is not readable.');
        }
        return new PDO('sqlite:' . $path, null, null, [
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);
    }
}
