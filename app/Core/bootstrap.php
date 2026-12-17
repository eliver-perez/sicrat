<?php

declare(strict_types=1);

use App\Auth\Session;
use App\Core\Response;
use App\Core\Security\EncryptionService;

define('BASE_PATH', dirname(__DIR__, 2));
define('APP_PATH', BASE_PATH . '/app');
define('PUBLIC_PATH', BASE_PATH . '/public');
define('STORAGE_PATH', BASE_PATH . '/storage');

require BASE_PATH . '/vendor/autoload.php';
require_once APP_PATH . '/Support/helpers.php';

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

set_exception_handler(function (Throwable $exception): void {
    if (PHP_SAPI === 'cli') {
        $message = $exception instanceof \App\Services\Common\ServiceFailure || $exception instanceof InvalidArgumentException
            ? $exception->getMessage() : 'No se completó el comando. Revisar configuración y estado de los servicios.';
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '';
    if (str_contains($path, '/api/')) {
        (new Response())->exception($exception);
    } else {
        error_log((string) $exception);
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
        echo 'No fue posible cargar la página. Inténtalo de nuevo.';
    }
});

loadEnv(BASE_PATH . '/.env');
if (PHP_SAPI !== 'cli') {
    // Private HTML must not survive logout in the HTTP cache.
    header('Cache-Control: no-store');
    // JSON enables compression in Response. Binary media/downloads keep their exact Content-Length.
    $requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    if (!str_contains($requestPath, '/api/') && !str_contains($requestPath, '/media/')) {
        \App\Core\HttpCompression::start();
    }
}
if (PHP_SAPI !== 'cli' && \App\Services\Common\Maintenance::active()) {
    http_response_code(503);
    header('Retry-After: 300');
    header('Cache-Control: no-store');
    exit('SICRAT se encuentra en mantenimiento.');
}
date_default_timezone_set(\App\Services\Operations\OperationalTime::zone()->getName());
$config = require __DIR__ . '/config.php';
$encryptionService = new EncryptionService(env('APP_ENCRYPTION_KEY', ''));
// El sondeo de red es público y puede coincidir con la regeneración de la sesión del login.
$reachabilityProbe=($_SERVER['REQUEST_METHOD'] ?? '')==='GET'
    && parse_url($_SERVER['REQUEST_URI'] ?? '',PHP_URL_PATH)===parse_url(base_url('/api/pwa/ping'),PHP_URL_PATH);
if (!$reachabilityProbe) Session::start();
