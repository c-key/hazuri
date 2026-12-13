<?php
declare(strict_types=1);

use App\Application\SaveUrlService;
use App\Infrastructure\Http\Action\SaveUrlAction;
use App\Infrastructure\Http\Response;
use App\Infrastructure\Persistence\FileSystemUrlRepository;
use App\Infrastructure\Persistence\FileUserRepository;
use App\Infrastructure\Security\ApiTokenAuthenticator;

require dirname(__DIR__) . '/src/autoload.php';
$config = require dirname(__DIR__) . '/config/config.php';

// --- Composition Root (Hexagonal Wiring) ---------------------------------
$repository    = new FileSystemUrlRepository($config['storage_dir']);
$service       = new SaveUrlService($repository);
$action        = new SaveUrlAction($service);
$userRepo      = new FileUserRepository($config['storage_dir']);
$authenticator = new ApiTokenAuthenticator($userRepo);

// --- Request lesen --------------------------------------------------------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri    = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$uri    = '/' . trim($uri, '/');

$headers = function_exists('getallheaders') ? getallheaders() : [];
if (!$headers) {
    foreach ($_SERVER as $k => $v) {
        if (strncmp($k, 'HTTP_', 5) === 0) {
            $name = str_replace('_', '-', substr($k, 5));
            $headers[$name] = $v;
        }
    }
}

// --- Routing: POST /users/{username}/urls --------------------------------
// Auth ist pro Benutzer: zuerst Username aus der Route extrahieren,
// dann gegen den hinterlegten Token dieses Benutzers prüfen.
if ($method === 'POST'
    && preg_match('#^/users/([^/]+)/urls$#', $uri, $m) === 1
) {
    $routeUsername = rawurldecode($m[1]);

    $token = $authenticator->authenticate($headers, $routeUsername);
    if ($token === null) {
        Response::json(401, ['error' => 'Unauthorized']);
        return;
    }

    $raw  = file_get_contents('php://input') ?: '';
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        Response::json(400, ['error' => 'Invalid JSON body']);
        return;
    }
    $action->handle($routeUsername, $token, $body);
    return;
}

Response::json(404, ['error' => 'Not found']);
