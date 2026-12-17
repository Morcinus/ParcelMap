<?php

declare(strict_types=1);

use ParcelMap\Import\CadastralImporter;

require dirname(__DIR__) . '/vendor/autoload.php';

// Keep fixture data on a separate mount from the demo's parcel-data volume.
$dataPath = '/fixture-data';
if (!is_dir($dataPath)) {
    throw new RuntimeException('Mount the isolated browser test volume at /fixture-data.');
}
if (!is_dir($dataPath . '/cache') && !mkdir($dataPath . '/cache', 0775)) {
    throw new RuntimeException('Cannot create the fixture cache.');
}
$archive = new ZipArchive();
if ($archive->open($dataPath . '/cache/659541.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true
    || !$archive->addFile(__DIR__ . '/fixtures/659541.xml', '659541.xml') || !$archive->close()) {
    throw new RuntimeException('Cannot create the fixture archive.');
}

$importer = new CadastralImporter($dataPath, dirname(__DIR__) . '/config/inspire-cp.gfs');
$importer->run([659541 => 'Jičín']);
