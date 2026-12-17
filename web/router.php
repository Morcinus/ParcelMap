<?php

declare(strict_types=1);

use ParcelMap\Web\ParcelApi;
use ParcelMap\Web\Response;

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = is_string($path) ? $path : '';
if ($path === '/' || preg_match('~\A/assets/[a-zA-Z0-9][a-zA-Z0-9_.-]*\z~', $path)) {
    return false;
}

require_once __DIR__ . '/../src/Web/Response.php';
require_once __DIR__ . '/../src/Web/ParcelApi.php';

try {
    (new ParcelApi('/data'))->handle($_SERVER['REQUEST_METHOD'], $path)->send();
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    Response::json(500, ['error' => 'internal_error'])->send();
}
