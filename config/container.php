<?php
declare(strict_types=1);

use App\Application\SaveUrlService;
use App\Domain\Port\UrlRepository;
use App\Domain\Port\UserRepository;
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
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function DI\autowire;
use function DI\factory;
use function DI\get;

/**
 * PHP-DI Container-Definitionen (Composition Root).
 *
 * KISS: Nur die Bindings, die wirklich nötig sind:
 *  - Konfigurationswerte (storage_dir, log_dir)
 *  - Ports -> Adapter (UrlRepository, UserRepository)
 *  - PSR-17 Factories -> nyholm/psr7 Psr17Factory
 *  - LoggerInterface -> Monolog mit RotatingFileHandler (Fallback NullLogger)
 *  - Router mit registrierter Route
 *  - Alle übrigen Klassen via Autowiring.
 */
$config = require __DIR__ . '/config.php';

return [
    // --- Konfiguration ---------------------------------------------------
    'config.storage_dir' => $config['storage_dir'],
    'config.log_dir'     => $config['storage_dir'] . DIRECTORY_SEPARATOR . 'logs',

    // --- Logger (PSR-3) --------------------------------------------------
    LoggerInterface::class => factory(static function (ContainerInterface $c): LoggerInterface {
        $logDir = $c->get('config.log_dir');
        if (!is_dir($logDir) && !@mkdir($logDir, 0775, true) && !is_dir($logDir)) {
            return new NullLogger();
        }
        $logger = new Logger('app');
        $logger->pushHandler(new RotatingFileHandler($logDir . DIRECTORY_SEPARATOR . 'app.log', 7));
        return $logger;
    }),

    // --- PSR-17 Factories (nyholm/psr7) ----------------------------------
    Psr17Factory::class               => autowire(),
    ResponseFactoryInterface::class   => get(Psr17Factory::class),
    ServerRequestFactoryInterface::class => get(Psr17Factory::class),
    StreamFactoryInterface::class     => get(Psr17Factory::class),
    UploadedFileFactoryInterface::class => get(Psr17Factory::class),
    UriFactoryInterface::class        => get(Psr17Factory::class),

    ServerRequestCreator::class => autowire()
        ->constructorParameter('serverRequestFactory', get(Psr17Factory::class))
        ->constructorParameter('uriFactory', get(Psr17Factory::class))
        ->constructorParameter('uploadedFileFactory', get(Psr17Factory::class))
        ->constructorParameter('streamFactory', get(Psr17Factory::class)),

    // --- Persistenz / Security (Ports -> Adapter) ------------------------
    UrlRepository::class => autowire(FileSystemUrlRepository::class)
        ->constructorParameter('baseDir', get('config.storage_dir')),

    UserRepository::class => autowire(FileUserRepository::class)
        ->constructorParameter('baseDir', get('config.storage_dir')),

    ApiTokenAuthenticator::class    => autowire(),
    ApiTokenAuthMiddleware::class   => autowire(),
    SaveUrlService::class           => autowire(),
    SaveUrlAction::class            => autowire(),

    // --- Routing ---------------------------------------------------------
    Router::class => factory(static function (ContainerInterface $c): Router {
        $router = new Router();
        $router->map('POST', '/users/{username}/urls', $c->get(SaveUrlAction::class))
               ->middleware($c->get(ApiTokenAuthMiddleware::class));
        return $router;
    }),
];
