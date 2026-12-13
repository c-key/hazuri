<?php
declare(strict_types=1);

use App\Application\SaveUrlService;
use App\Infrastructure\Http\Action\SaveUrlAction;
use App\Infrastructure\Http\Middleware\ApiTokenAuthMiddleware;
use App\Infrastructure\Persistence\FileSystemUrlRepository;
use App\Infrastructure\Persistence\FileUserRepository;
use App\Infrastructure\Security\ApiTokenAuthenticator;
use League\Route\Router;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;

require dirname(__DIR__) . '/vendor/autoload.php';

$config = require dirname(__DIR__) . '/config/config.php';

// --- Logger (PSR-3) ------------------------------------------------------
if (class_exists(Logger::class)) {
    $logDir = $config['storage_dir'] . DIRECTORY_SEPARATOR . 'logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    $logger = new Logger('app');
    $logger->pushHandler(new RotatingFileHandler($logDir . DIRECTORY_SEPARATOR . 'app.log', 7));
} else {
    $logger = new NullLogger();
}

// --- Composition Root (Hexagonal Wiring) ---------------------------------
$repository    = new FileSystemUrlRepository($config['storage_dir'], $logger);
$service       = new SaveUrlService($repository);
$action        = new SaveUrlAction($service);
$userRepo      = new FileUserRepository($config['storage_dir']);
$authenticator = new ApiTokenAuthenticator($userRepo);
$authMiddleware = new ApiTokenAuthMiddleware($authenticator);

// --- PSR-7 ServerRequest aus Globals -------------------------------------
$psr17  = new Psr17Factory();
$creator = new ServerRequestCreator($psr17, $psr17, $psr17, $psr17);
$request = $creator->fromGlobals();

// --- Routing (league/route, PSR-15) --------------------------------------
$router = new Router();
$router->map('POST', '/users/{username}/urls', $action)
       ->middleware($authMiddleware);

try {
    $response = $router->dispatch($request);
} catch (\League\Route\Http\Exception\NotFoundException) {
    $response = $psr17->createResponse(404)
        ->withHeader('Content-Type', 'application/json')
        ->withBody($psr17->createStream(json_encode(['error' => 'Not found'])));
} catch (\League\Route\Http\Exception\MethodNotAllowedException) {
    $response = $psr17->createResponse(405)
        ->withHeader('Content-Type', 'application/json')
        ->withBody($psr17->createStream(json_encode(['error' => 'Method not allowed'])));
}

// --- Mini-Emitter (keine extra Lib nötig) --------------------------------
emit($response);

function emit(ResponseInterface $response): void
{
    http_response_code($response->getStatusCode());
    foreach ($response->getHeaders() as $name => $values) {
        foreach ($values as $value) {
            header(sprintf('%s: %s', $name, $value), false);
        }
    }
    $body = $response->getBody();
    if ($body->isSeekable()) {
        $body->rewind();
    }
    echo $body->getContents();
}
