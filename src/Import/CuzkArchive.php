<?php

declare(strict_types=1);

namespace ParcelMap\Import;

use RuntimeException;
use ZipArchive;

final class CuzkArchive
{
    public static function url(string $code): string
    {
        return "https://services.cuzk.gov.cz/gml/inspire/cp/epsg-4258/{$code}.zip";
    }

    public function extract(string $code, string $archivePath, string $directory): string
    {
        if (!is_file($archivePath)) {
            $this->download($code, $archivePath);
        }

        $archive = new ZipArchive();
        if ($archive->open($archivePath, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
            throw new RuntimeException("Cannot read the cached ZIP for area {$code}.");
        }

        try {
            $entry = $archive->statName("{$code}.xml") ?: $archive->statName("{$code}.gml");
            if ($entry === false || $entry['size'] === 0) {
                throw new RuntimeException("ZIP for area {$code} is missing the expected GML document.");
            }

            if (!$archive->extractTo($directory, $entry['name'])) {
                throw new RuntimeException("Cannot extract the GML document for area {$code}.");
            }

            return $directory . '/' . $entry['name'];
        } finally {
            $archive->close();
        }
    }

    private function download(string $code, string $archivePath): void
    {
        $temporaryPath = $archivePath . '.part';
        $output = fopen($temporaryPath, 'wb');
        if ($output === false) {
            throw new RuntimeException("Cannot open the ZIP cache for area {$code}.");
        }

        try {
            $request = curl_init(self::url($code));
            curl_setopt_array($request, [
                CURLOPT_FILE => $output,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 120,
                CURLOPT_FAILONERROR => true,
            ]);
            try {
                if (curl_exec($request) !== true || curl_getinfo($request, CURLINFO_RESPONSE_CODE) !== 200) {
                    throw new RuntimeException("Download failed for area {$code}: " . curl_error($request));
                }
            } finally {
                fclose($output);
            }

            $archive = new ZipArchive();
            if ($archive->open($temporaryPath, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
                throw new RuntimeException("ČÚZK returned an invalid ZIP for area {$code}.");
            }
            $archive->close();
            if (!rename($temporaryPath, $archivePath)) {
                throw new RuntimeException("Cannot save the ZIP for area {$code}.");
            }
        } finally {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }
        }
    }
}
