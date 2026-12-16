<?php
declare(strict_types=1);

// Router for PHP's local development server; production uses public/.htaccess.
if (PHP_SAPI !== 'cli-server') {
    exit(1);
}

$public = dirname(__DIR__) . '/public';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
switch ($path) {
    case '/':
        require $public . '/collection.php';
        break;
    case '/collection.php':
    case '/collection.js':
    case '/collection.css':
        return false;
    default:
        require $public . '/index.php';
}
