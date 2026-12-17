<?php

declare(strict_types=1);

namespace ParcelMap\Import;

use PDO;
use RuntimeException;

final readonly class CadastralImporter
{
    private Gdal $gdal;
    private CuzkArchive $archive;

    public function __construct(private string $dataPath, string $schemaPath)
    {
        $this->gdal = new Gdal($schemaPath);
        $this->archive = new CuzkArchive();
    }

    /**
     * @param array<int, string> $areas Cadastral area codes and their names.
     * @return array<string, mixed> Published snapshot metadata.
     */
    public function run(array $areas): array
    {
        if ($areas === []) {
            throw new RuntimeException('Configure at least one cadastral area.');
        }

        $cachePath = $this->dataPath . '/cache';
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

            $id = gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(6));
            $stagingPath = "{$snapshotsPath}/.building-{$id}";
            $this->createDirectory($stagingPath);
            try {
                return $this->build($areas, $id, $stagingPath, $cachePath);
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

    private function build(array $areas, string $id, string $stagingPath, string $cachePath): array
    {
        $packagePath = $stagingPath . '/source.gpkg';
        $tilesPath = $stagingPath . '/parcels.mbtiles';
        $detailsPath = $stagingPath . '/parcels.sqlite';

        foreach ($areas as $areaCode => $areaName) {
            $code = (string) $areaCode;
            if (!preg_match('/\A[0-9]{6}\z/', $code)) {
                throw new RuntimeException("Invalid cadastral area code: {$code}.");
            }

            fwrite(STDOUT, "Importing {$areaName} ({$code}).\n");
            $xmlPath = $this->archive->extract($code, "{$cachePath}/{$code}.zip", $stagingPath);
            $this->gdal->appendArea($code, $xmlPath, $packagePath);
            unlink($xmlPath);
        }

        $areaSummary = $this->writeParcelDetails($areas, $packagePath, $detailsPath);
        $this->gdal->writeTiles($packagePath, $tilesPath);
        unlink($packagePath);

        $snapshot = [
            'snapshot_id' => $id,
            'imported_at' => gmdate(DATE_ATOM),
            'bounds' => $this->readTileBounds($tilesPath),
            'areas' => $areaSummary,
        ];
        $metadata = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($stagingPath . '/snapshot.json', $metadata . "\n") === false
            || !rename($stagingPath, $this->dataPath . "/snapshots/{$id}")) {
            throw new RuntimeException('Cannot finalize the staged snapshot.');
        }
        $pointerPath = $this->dataPath . '/current.json';
        if (file_put_contents($pointerPath . '.tmp', $metadata . "\n") === false
            || !rename($pointerPath . '.tmp', $pointerPath)) {
            throw new RuntimeException('Cannot update the current snapshot.');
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
                area_m2 REAL
            ) WITHOUT ROWID'
        );
        $insert = $details->prepare('INSERT INTO parcels VALUES (?, ?, ?, ?, ?)');
        $counts = array_fill_keys(array_keys($areas), 0);
        $details->beginTransaction();
        $parcels = $source->query('SELECT parcel_id, parcel_number, cadastral_area_code, area_m2 FROM parcels');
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
