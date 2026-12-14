<?php
declare(strict_types=1);

use App\Application\ImportUrlsService;
use App\Bootstrap;
use App\Config\AppConfig;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

try {
    umask(0077);
    $root = dirname(__DIR__);
    require $root . '/vendor/autoload.php';
    $container = (new Bootstrap($root))->buildContainer();
    $base = $container->get(AppConfig::class)->storageDir();
    if (is_link($base) || is_link($base . '/.import.lock') || !is_dir($base) || !is_readable($base)) {
        throw new RuntimeException('Storage unavailable');
    }
    $lock = fopen($base . '/.import.lock', 'c');
    if (!$lock) {
        throw new RuntimeException('Cannot open lock');
    }
    if (!flock($lock, LOCK_EX | LOCK_NB, $busy)) {
        fwrite(STDERR, $busy ? "Import already running\n" : "Lock unavailable\n");
        exit($busy ? 75 : 1);
    }
    $stats = $container->get(ImportUrlsService::class)->import(20);
    echo json_encode($stats->toArray(), JSON_THROW_ON_ERROR), PHP_EOL;
    exit($stats->failed() > 0 ? 1 : 0);
} catch (Throwable) {
    fwrite(STDERR, "Import failed; check configuration and logs.\n");
    exit(1);
}
