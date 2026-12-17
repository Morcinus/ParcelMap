<?php

declare(strict_types=1);

use ParcelMap\Import\CadastralImporter;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $importer = new CadastralImporter('/data', dirname(__DIR__) . '/config/inspire-cp.gfs');
    $snapshot = $importer->run(require dirname(__DIR__) . '/config/cadastral-areas.php');
    fwrite(STDOUT, "Published snapshot {$snapshot['snapshot_id']}.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, "Import failed: {$exception->getMessage()}\n");
    exit(1);
}
