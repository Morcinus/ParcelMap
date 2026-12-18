<?php

declare(strict_types=1);

use ParcelMap\Import\CadastralImporter;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $arguments = array_slice($argv, 1);
    if ($arguments !== [] && $arguments !== ['--refresh']) {
        throw new InvalidArgumentException('Usage: php scripts/import.php [--refresh]');
    }
    $importer = new CadastralImporter('/data', dirname(__DIR__) . '/config/inspire-cpx.gfs');
    $areas = require dirname(__DIR__) . '/config/cadastral-areas.php';
    $snapshot = $importer->run($areas, refresh: $arguments === ['--refresh']);
    if ($snapshot === null) {
        fwrite(STDOUT, "Source data unchanged. The current snapshot is up to date.\n");
    } else {
        fwrite(STDOUT, "Published snapshot {$snapshot['snapshot_id']}.\n");
    }
} catch (Throwable $exception) {
    fwrite(STDERR, "Import failed: {$exception->getMessage()}\n");
    exit(1);
}
