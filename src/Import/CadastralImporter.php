<?php

declare(strict_types=1);

namespace ParcelMap\Import;

use PDO;
use RuntimeException;

final readonly class CadastralImporter
{
    private Gdal $gdal;
    private CuzkArchive $archive;
    private array $landClassifications;

    public function __construct(private string $dataPath, string $schemaPath, ?CuzkArchive $archive = null)
    {
        $this->gdal = new Gdal($schemaPath);
        $this->archive = $archive ?? new CuzkArchive();
        $this->landClassifications = require dirname(__DIR__, 2) . '/config/land-classifications.php';
    }

    /**
     * @param array<int, string> $areas Cadastral area codes and their names.
     * @return array<string, mixed>|null Published snapshot metadata, or null if a refresh found no changes.
     */
    public function run(array $areas, bool $refresh = false): ?array
    {
        if ($areas === []) {
            throw new RuntimeException('Configure at least one cadastral area.');
        }

        $cachePath = $this->dataPath . '/cache/cpx';
        $snapshotsPath = $this->dataPath . '/snapshots';
        $this->createDirectory($cachePath);
        $this->createDirectory($snapshotsPath);
        $lock = fopen($this->dataPath . '/import.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open the import lock.');
        }

        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('A cadastral import is already running.');
            }

            $fingerprint = $this->prepareInputs($areas, $cachePath, $refresh);
            if ($refresh && $this->hasCurrentInputs($fingerprint)) {
                return null;
            }

            $id = gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(6));
            $stagingPath = "{$snapshotsPath}/.building-{$id}";
            $this->createDirectory($stagingPath);
            try {
                return $this->build($areas, $id, $stagingPath, $cachePath, $fingerprint);
            } finally {
                if (is_dir($stagingPath)) {
                    foreach (new \FilesystemIterator($stagingPath) as $entry) {
                        unlink($entry->getPathname());
                    }
                    rmdir($stagingPath);
                }
            }
        } finally {
            fclose($lock);
        }
    }

    private function prepareInputs(array $areas, string $cachePath, bool $refresh): string
    {
        $inputs = [];
        foreach ($areas as $areaCode => $areaName) {
            $code = (string) $areaCode;
            if (!preg_match('/\A[0-9]{6}\z/', $code)) {
                throw new RuntimeException("Invalid cadastral area code: {$code}.");
            }
            $inputs[] = [
                'code' => $code,
                'name' => $areaName,
                'source_url' => CuzkArchive::url($code),
                'sha256' => $this->archive->prepare($code, "{$cachePath}/{$code}.zip", $refresh),
            ];
        }
        return hash('sha256', json_encode([
            'archives' => $inputs,
            'land_classifications' => $this->landClassifications,
        ], JSON_THROW_ON_ERROR));
    }

    private function hasCurrentInputs(string $fingerprint): bool
    {
        $current = $this->readManifest($this->dataPath . '/current.json');
        $id = $current['snapshot_id'] ?? null;
        if (!is_string($id) || !preg_match('/\A[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}\z/', $id)) {
            return false;
        }
        $directory = $this->dataPath . "/snapshots/{$id}";
        $snapshot = $this->readManifest($directory . '/snapshot.json');

        return ($snapshot['source_fingerprint'] ?? null) === $fingerprint
            && is_file($directory . '/parcels.mbtiles')
            && is_file($directory . '/parcels.sqlite');
    }

    private function readManifest(string $path): ?array
    {
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        $manifest = $contents === false ? null : json_decode($contents, true);
        return is_array($manifest) ? $manifest : null;
    }

    private function build(array $areas, string $id, string $stagingPath, string $cachePath, string $fingerprint): array
    {
        $packagePath = $stagingPath . '/source.gpkg';
        $tilesPath = $stagingPath . '/parcels.mbtiles';
        $detailsPath = $stagingPath . '/parcels.sqlite';

        foreach ($areas as $areaCode => $areaName) {
            $code = (string) $areaCode;
            fwrite(STDOUT, "Importing {$areaName} ({$code}).\n");
            $xmlPath = $this->archive->extract($code, "{$cachePath}/{$code}.zip", $stagingPath);
            $this->gdal->appendArea($code, $xmlPath, $packagePath);
            unlink($xmlPath);
        }

        $areaSummary = $this->writeParcelDetails($areas, $packagePath, $detailsPath);
        // The land classifications are available in the parcel detail database.
        (new PDO("sqlite:{$packagePath}"))->exec(
            'ALTER TABLE parcels DROP COLUMN land_type_link; ALTER TABLE parcels DROP COLUMN land_use_link'
        );
        $this->gdal->writeTiles($packagePath, $tilesPath);
        unlink($packagePath);

        $snapshot = [
            'snapshot_id' => $id,
            'imported_at' => gmdate(DATE_ATOM),
            'bounds' => $this->readTileBounds($tilesPath),
            'areas' => $areaSummary,
        ];
        $jsonFlags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $manifest = json_encode($snapshot + ['source_fingerprint' => $fingerprint], $jsonFlags) . "\n";
        $metadata = json_encode($snapshot, $jsonFlags) . "\n";
        if (file_put_contents($stagingPath . '/snapshot.json', $manifest) !== strlen($manifest)
            || !rename($stagingPath, $this->dataPath . "/snapshots/{$id}")) {
            throw new RuntimeException('Cannot finalize the staged snapshot.');
        }
        $pointerPath = $this->dataPath . '/current.json';
        $temporaryPointer = $pointerPath . '.tmp';
        try {
            if (file_put_contents($temporaryPointer, $metadata) !== strlen($metadata)
                || !rename($temporaryPointer, $pointerPath)) {
                throw new RuntimeException('Cannot update the current snapshot.');
            }
        } finally {
            if (is_file($temporaryPointer)) {
                unlink($temporaryPointer);
            }
        }

        return $snapshot;
    }

    private function writeParcelDetails(array $areas, string $packagePath, string $detailsPath): array
    {
        $source = new PDO("sqlite:{$packagePath}", null, null, [
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);
        $details = new PDO("sqlite:{$detailsPath}");
        $details->exec(
            'CREATE TABLE parcels (
                parcel_id TEXT PRIMARY KEY NOT NULL,
                parcel_number TEXT NOT NULL,
                cadastral_area_code TEXT NOT NULL,
                cadastral_area_name TEXT NOT NULL,
                area_m2 REAL,
                land_type TEXT,
                land_use TEXT
            ) WITHOUT ROWID'
        );
        $insert = $details->prepare('INSERT INTO parcels VALUES (?, ?, ?, ?, ?, ?, ?)');
        $counts = array_fill_keys(array_keys($areas), 0);
        $details->beginTransaction();
        $parcels = $source->query(
            'SELECT parcel_id, parcel_number, cadastral_area_code, area_m2, land_type_link, land_use_link FROM parcels'
        );
        while (($parcel = $parcels->fetch(PDO::FETCH_ASSOC)) !== false) {
            $code = $parcel['cadastral_area_code'];
            if ($parcel['parcel_id'] === null || $parcel['parcel_id'] === ''
                || $parcel['parcel_number'] === null || $parcel['parcel_number'] === '') {
                throw new RuntimeException("A parcel in area {$code} is missing its source ID or number.");
            }
            $insert->execute([
                $parcel['parcel_id'],
                $parcel['parcel_number'],
                $code,
                $areas[$code],
                $parcel['area_m2'],
                $this->landClassifications['land_type'][basename($parcel['land_type_link'] ?? '')] ?? null,
                $this->landClassifications['land_use'][basename($parcel['land_use_link'] ?? '')] ?? null,
            ]);
            ++$counts[$code];
        }
        $details->commit();
        $this->checkDatabase($details, 'parcel details');

        $summary = [];
        $coverage = $source->prepare('SELECT count(*) FROM coverage WHERE cadastral_area_code = ? AND geometry IS NOT NULL');
        foreach ($areas as $code => $name) {
            $coverage->execute([(string) $code]);
            if ($counts[$code] === 0 || (int) $coverage->fetchColumn() === 0) {
                throw new RuntimeException("Import produced no parcels or no coverage boundary for area {$code}.");
            }
            $summary[] = [
                'code' => (string) $code,
                'name' => $name,
                'source_url' => CuzkArchive::url((string) $code),
                'parcel_count' => $counts[$code],
            ];
        }

        return $summary;
    }

    private function readTileBounds(string $tilesPath): array
    {
        $tiles = new PDO("sqlite:{$tilesPath}", null, null, [
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);
        $this->checkDatabase($tiles, 'vector tiles');
        $format = $tiles->query("SELECT value FROM metadata WHERE name = 'format'")->fetchColumn();
        $bounds = $tiles->query("SELECT value FROM metadata WHERE name = 'bounds'")->fetchColumn();
        $extent = explode(',', (string) $bounds);
        $zoomCount = (int) $tiles->query('SELECT count(DISTINCT zoom_level) FROM tiles')->fetchColumn();
        if ($format !== 'pbf' || count($extent) !== 4
            || count(array_filter($extent, 'is_numeric')) !== 4 || $zoomCount !== 10) {
            throw new RuntimeException('GDAL did not produce vector tiles with valid bounds at every configured zoom.');
        }

        return array_map('floatval', $extent);
    }

    private function checkDatabase(PDO $database, string $name): void
    {
        if ($database->query('PRAGMA quick_check')->fetchColumn() !== 'ok') {
            throw new RuntimeException("The generated database for {$name} failed its integrity check.");
        }
    }

    private function createDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
            throw new RuntimeException("Cannot create {$path}.");
        }
    }
}
