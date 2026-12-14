<?php
declare(strict_types=1);

umask(0077);
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
    require dirname(__DIR__) . '/vendor/autoload.php';
    (new App\Bootstrap(dirname(__DIR__), ($_SERVER['APP_ENV'] ?? 'dev') === 'prod'))->run();
} catch (Throwable) {
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo '{"error":"Internal error"}';
    }
}
