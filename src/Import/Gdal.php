<?php

declare(strict_types=1);

namespace ParcelMap\Import;

use RuntimeException;

final readonly class Gdal
{
    public function __construct(private string $schemaPath)
    {
    }

    public function appendArea(string $code, string $xmlPath, string $packagePath): void
    {
        $gmlOptions = [
            '-if', 'GML',
            '-oo', "GFS_TEMPLATE={$this->schemaPath}",
            '-oo', 'GML_ATTRIBUTES_TO_OGR_FIELDS=YES',
            '-oo', 'EXPOSE_GML_ID=YES',
            '-oo', 'DOWNLOAD_SCHEMA=NO',
            '-oo', 'WRITE_GFS=NO',
        ];
        $codeLiteral = "'{$code}'";

        $this->run([
            'ogr2ogr', '-f', 'GPKG', ...$gmlOptions,
            ...(is_file($packagePath) ? ['-update', '-append'] : []),
            '-nln', 'parcels', '-nlt', 'PROMOTE_TO_MULTI', '-unsetFid',
            '-sql', "SELECT gml_id AS parcel_id, label AS parcel_number, area_value AS area_m2, "
                . "{$codeLiteral} AS cadastral_area_code, land_type_link, land_use_link FROM CadastralParcel",
            $packagePath, $xmlPath,
        ]);
        $this->run([
            'ogr2ogr', '-f', 'GPKG', ...$gmlOptions,
            '-update', '-append', '-nln', 'coverage', '-nlt', 'PROMOTE_TO_MULTI', '-unsetFid',
            '-sql', "SELECT label AS area_name, {$codeLiteral} AS cadastral_area_code FROM CadastralZoning",
            $packagePath, $xmlPath,
        ]);
    }

    public function writeTiles(string $packagePath, string $tilesPath): void
    {
        $layers = json_encode([
            'coverage' => ['minzoom' => 9, 'maxzoom' => 13],
            'parcels' => ['minzoom' => 14, 'maxzoom' => 18],
        ], JSON_THROW_ON_ERROR);

        $this->run([
            'ogr2ogr', '-f', 'MBTiles',
            '-dsco', 'MINZOOM=9',
            '-dsco', 'MAXZOOM=18',
            '-dsco', "CONF={$layers}",
            $tilesPath, $packagePath,
        ]);
    }

    private function run(array $command): void
    {
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new RuntimeException("GDAL failed while running {$command[0]}.");
        }
    }
}
