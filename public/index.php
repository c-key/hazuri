<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

(new App\Bootstrap(
    projectDir: dirname(__DIR__),
    isProd: ($_SERVER['APP_ENV'] ?? 'dev') === 'prod',
))->run();
