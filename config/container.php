<?php
declare(strict_types=1);

use App\Application\ImportUrlsService;
use App\Application\ResolveCollectionContext;
use App\Infrastructure\Http\Action\SearchAction;
use App\Infrastructure\Http\Middleware\CollectionAuthMiddleware;
use App\Infrastructure\Persistence\FileCollectionCredentialLookup;
use App\Infrastructure\Persistence\Sqlite\Query\SearchUris;
use App\Application\SaveUrlService;
use App\Application\UrlFileCollector;
use App\Config\AppConfig;
use App\Domain\Port\UrlRepository;
use App\Domain\Port\UrlStore;
use App\Domain\Port\UserRepository;
use App\Infrastructure\Http\Action\SaveUrlAction;
use App\Infrastructure\Http\Middleware\ApiTokenAuthMiddleware;
use App\Infrastructure\Persistence\FileSystemUrlRepository;
use App\Infrastructure\Persistence\FileUserRepository;
use App\Infrastructure\Persistence\SqliteUrlStore;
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

return [
    // --- Konfiguration ---------------------------------------------------
    // AppConfig ist der einzige Zugriffspunkt auf Konfigurationswerte.
    AppConfig::class => factory([AppConfig::class, 'fromArray'])->parameter('config', require __DIR__ . '/config.php'),
    App\Infrastructure\Http\SapiEmitter::class => get(App\Infrastructure\Http\ResponseSender::class),

    // --- Logger (PSR-3) --------------------------------------------------
    LoggerInterface::class => factory(static function (ContainerInterface $c): LoggerInterface {
        $logDir = $c->get(AppConfig::class)->logDir();
        if (is_link($logDir) || (!is_dir($logDir) && !@mkdir($logDir, 0700, true) && !is_dir($logDir))) {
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
    UrlRepository::class => factory(static fn (ContainerInterface $c): UrlRepository
        => new FileSystemUrlRepository(
            $c->get(AppConfig::class)->storageDir(),
            $c->get(LoggerInterface::class),
            $c->get(AppConfig::class),
            true
        )),

    UserRepository::class => factory(static fn (ContainerInterface $c): UserRepository
        => new FileUserRepository($c->get(AppConfig::class)->storageDir())),

    UrlStore::class => factory(static fn (ContainerInterface $c): UrlStore
        => new SqliteUrlStore(
            $c->get(AppConfig::class)->storageDir(),
            $c->get(LoggerInterface::class),
            null,
            null,
            $c->get(AppConfig::class),
            true
        )),

    ApiTokenAuthenticator::class    => autowire(),
    ApiTokenAuthMiddleware::class   => autowire(),
    SaveUrlService::class           => autowire(),
    SaveUrlAction::class            => factory(static fn (ContainerInterface $c): SaveUrlAction => new SaveUrlAction(
        $c->get(SaveUrlService::class),
        $c->get(AppConfig::class)->collectionRegistryPath === null ? null : $c->get(UrlRepository::class),
    )),
    SearchAction::class => factory(static fn (ContainerInterface $c): SearchAction => new SearchAction(
        $c->get(SearchUris::class), $c->get(AppConfig::class)->collectionRegistryPath !== null,
        $c->get(AppConfig::class)->archiveDispatchEnabled,
    )),
    ImportUrlsService::class        => factory(static fn (ContainerInterface $c): ImportUrlsService
        => new ImportUrlsService(
            $c->get(AppConfig::class)->storageDir(),
            $c->get(UrlStore::class),
            $c->get(LoggerInterface::class),
            new UrlFileCollector(
                $c->get(AppConfig::class)->storageDir(),
                $c->get(LoggerInterface::class),
                $c->get(AppConfig::class)
            ),
            $c->get(AppConfig::class)->collectionRegistryPath === null ? null : $c->get(UrlStore::class),
        )),

    // --- Routing ---------------------------------------------------------
    Router::class => factory(static function (ContainerInterface $c): Router {
        $router = new Router();
        $registry = $c->get(AppConfig::class)->collectionRegistryPath;
        $auth = $registry === null
            ? $c->get(ApiTokenAuthMiddleware::class)
            : new CollectionAuthMiddleware(new ResolveCollectionContext(new FileCollectionCredentialLookup($registry)));
        $router->map('POST', '/users/{username}/urls', $c->get(SaveUrlAction::class))->middleware($auth);
        $router->map('POST', '/users/{username}/search', $c->get(SearchAction::class))->middleware($auth);
        if ($registry !== null) {
            $router->map('POST', '/users/{username}/archive', new \App\Infrastructure\Http\Action\ArchiveRequestAction($c->get(UrlStore::class)))->middleware($auth);
            if ($c->get(AppConfig::class)->archiveDispatchEnabled) {
                $router->map('POST', '/users/{username}/archive-dispatch', new \App\Infrastructure\Http\Action\ArchiveRequestAction($c->get(UrlStore::class), dispatch: true))->middleware($auth);
            }
            $router->map('POST', '/users/{username}/tags', new \App\Infrastructure\Http\Action\ReplaceBookmarkTagsAction($c->get(UrlStore::class)))->middleware($auth);
        }
        return $router;
    }),
];
