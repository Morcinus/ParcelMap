<?php

declare(strict_types=1);

namespace ParcelMap\Import;

use Closure;
use CurlHandle;
use RuntimeException;
use ZipArchive;

final readonly class CuzkArchive
{
    private Closure $request;

    /**
     * The transport writes the response body to an open file and returns its status and headers.
     *
     * @param (Closure(string, list<string>, resource): array{status: int, headers: array<string, string>})|null $request
     */
    public function __construct(?Closure $request = null)
    {
        $this->request = $request ?? $this->requestArchive(...);
    }

    /**
     * Return the ČÚZK extended parcel ZIP URL for a cadastral area in EPSG:4258.
     *
     * @param string $code The six-digit cadastral area code.
     */
    public static function url(string $code): string
    {
        return "https://services.cuzk.gov.cz/gml/inspire/cpx/epsg-4258/{$code}.zip";
    }

    /**
     * Use the cached ZIP or download it if needed. Refresh mode checks ČÚZK for changes.
     *
     * @param string $code The six-digit cadastral area code.
     * @param string $archivePath Local path to the cached ZIP.
     * @param bool $refresh Whether to check for a newer ZIP when the cached copy exists.
     * @return string The SHA-256 checksum of the ZIP ready for import.
     * @throws RuntimeException If the ZIP cannot be read, downloaded, validated, or saved.
     */
    public function prepare(string $code, string $archivePath, bool $refresh): string
    {
        $cachedChecksum = is_file($archivePath) ? $this->checksum($archivePath) : null;
        if (!$refresh && $cachedChecksum !== null) {
            return $cachedChecksum;
        }

        return $this->download($code, $archivePath, $cachedChecksum);
    }

    /**
     * Extract the expected GML document from a prepared ZIP.
     *
     * @param string $code The six-digit area code used to identify the XML or GML entry.
     * @param string $archivePath Local path to the prepared ZIP.
     * @param string $directory Destination directory for the extracted document.
     * @return string Path to the extracted GML document.
     * @throws RuntimeException If the ZIP cannot be opened or the expected document cannot be extracted.
     */
    public function extract(string $code, string $archivePath, string $directory): string
    {
        $archive = $this->openArchive($archivePath);
        try {
            $entryName = $this->gmlEntryName($archive, $code);
            if (!$archive->extractTo($directory, $entryName)) {
                throw new RuntimeException("Cannot extract the GML document for area {$code}.");
            }
            return $directory . '/' . $entryName;
        } finally {
            $archive->close();
        }
    }

    private function download(string $code, string $archivePath, ?string $cachedChecksum): string
    {
        $validatorPath = $archivePath . '.json';
        $temporaryPath = $archivePath . '.part';
        $temporaryValidators = $validatorPath . '.part';
        $headers = $cachedChecksum === null ? [] : $this->conditionalHeaders($validatorPath, $cachedChecksum);
        $output = fopen($temporaryPath, 'wb');
        if ($output === false) {
            throw new RuntimeException("Cannot open the ZIP cache for area {$code}.");
        }

        try {
            try {
                $response = ($this->request)(self::url($code), $headers, $output);
            } finally {
                fclose($output);
            }

            if ($response['status'] === 304 && $headers !== [] && $cachedChecksum !== null) {
                fwrite(STDOUT, "Area {$code}: cached ZIP is current (HTTP 304).\n");
                return $cachedChecksum;
            }
            if ($response['status'] !== 200) {
                throw new RuntimeException("Download failed for area {$code}: HTTP {$response['status']}.");
            }

            $archive = $this->openArchive($temporaryPath);
            try {
                $this->gmlEntryName($archive, $code);
            } finally {
                $archive->close();
            }

            $checksum = $this->checksum($temporaryPath);
            $validators = json_encode([
                'sha256' => $checksum,
                'etag' => $this->validatorValue($response['headers']['etag'] ?? null),
                'last_modified' => $this->validatorValue($response['headers']['last-modified'] ?? null),
            ], JSON_THROW_ON_ERROR);
            if (file_put_contents($temporaryValidators, $validators) !== strlen($validators)
                || !rename($temporaryPath, $archivePath)
                || !rename($temporaryValidators, $validatorPath)) {
                throw new RuntimeException("Cannot save the ZIP for area {$code}.");
            }
            fwrite(STDOUT, "Area {$code}: downloaded ZIP (HTTP 200).\n");
            return $checksum;
        } finally {
            foreach ([$temporaryPath, $temporaryValidators] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    /** @return list<string> */
    private function conditionalHeaders(string $validatorPath, string $cachedChecksum): array
    {
        if (!is_readable($validatorPath) || !is_file($validatorPath)) {
            return [];
        }
        $contents = file_get_contents($validatorPath);
        $validators = $contents === false ? null : json_decode($contents, true);
        // A replaced ZIP can outlive an interrupted sidecar write.
        if (($validators['sha256'] ?? null) !== $cachedChecksum) {
            return [];
        }
        $etag = $this->validatorValue($validators['etag'] ?? null);
        if ($etag !== null) {
            return ["If-None-Match: {$etag}"];
        }
        $lastModified = $this->validatorValue($validators['last_modified'] ?? null);
        return $lastModified === null ? [] : ["If-Modified-Since: {$lastModified}"];
    }

    private function validatorValue(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[\x20-\x7e]+\z/', $value) === 1 ? $value : null;
    }

    /** @param resource $output */
    private function requestArchive(string $url, array $headers, $output): array
    {
        $responseHeaders = [];
        $request = curl_init($url);
        curl_setopt_array($request, [
            CURLOPT_FILE => $output,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $request, string $line) use (&$responseHeaders): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $responseHeaders = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
                return strlen($line);
            },
        ]);
        if (curl_exec($request) !== true) {
            throw new RuntimeException("Download failed for {$url}: " . curl_error($request));
        }
        return ['status' => curl_getinfo($request, CURLINFO_RESPONSE_CODE), 'headers' => $responseHeaders];
    }

    private function openArchive(string $path): ZipArchive
    {
        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
            throw new RuntimeException("Cannot read ZIP archive {$path}.");
        }
        return $archive;
    }

    private function gmlEntryName(ZipArchive $archive, string $code): string
    {
        $entry = $archive->statName("{$code}.xml") ?: $archive->statName("{$code}.gml");
        if ($entry === false || $entry['size'] === 0) {
            throw new RuntimeException("ZIP for area {$code} is missing the expected GML document.");
        }
        return $entry['name'];
    }

    private function checksum(string $path): string
    {
        $checksum = hash_file('sha256', $path);
        if ($checksum === false) {
            throw new RuntimeException("Cannot read the checksum of {$path}.");
        }
        return $checksum;
    }
}
