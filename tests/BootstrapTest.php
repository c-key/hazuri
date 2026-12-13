<?php
declare(strict_types=1);

namespace Tests;

use App\Application\ImportUrlsService;
use App\Application\SaveUrlService;
use App\Bootstrap;
use App\Config\AppConfig;
use App\Domain\Port\UrlRepository;
use App\Domain\Port\UrlStore;
use App\Domain\Port\UserRepository;
use App\Infrastructure\Http\Action\ImportUrlsAction;
use App\Infrastructure\Http\Action\SaveUrlAction;
use App\Infrastructure\Http\Middleware\ApiTokenAuthMiddleware;
use App\Infrastructure\Persistence\FileSystemUrlRepository;
use App\Infrastructure\Persistence\FileUserRepository;
use App\Infrastructure\Persistence\SqliteUrlStore;
use App\Infrastructure\Security\ApiTokenAuthenticator;
use League\Route\Router;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests für {@see Bootstrap::buildContainer()}.
 *
 * Es wird ein isoliertes tmp-Projektverzeichnis mit eigenem
 * `config/config.php` (tmp storage_dir) sowie einer Kopie der
 * echten `config/container.php` angelegt, damit weder das echte
 * Projekt-Storage noch die echte SQLite-DB berührt werden.
 */
final class BootstrapTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'urlsaver_bootstrap_' . uniqid('', true);
        mkdir($this->projectDir . DIRECTORY_SEPARATOR . 'config', 0775, true);
        mkdir($this->projectDir . DIRECTORY_SEPARATOR . 'storage', 0775, true);

        $storageDir = $this->projectDir . DIRECTORY_SEPARATOR . 'storage';
        $configPhp  = "<?php\ndeclare(strict_types=1);\nreturn ['storage_dir' => "
            . var_export($storageDir, true) . "];\n";
        file_put_contents(
            $this->projectDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php',
            $configPhp
        );

        copy(
            dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'container.php',
            $this->projectDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'container.php'
        );
    }

    protected function tearDown(): void
    {
        $this->deleteRecursively($this->projectDir);
    }

    public function testBuildContainerReturnsContainerInterface(): void
    {
        $container = (new Bootstrap($this->projectDir))->buildContainer();
        self::assertInstanceOf(ContainerInterface::class, $container);
    }

    public function testConfigValuesAreExposed(): void
    {
        $container  = (new Bootstrap($this->projectDir))->buildContainer();
        $storageDir = $this->projectDir . DIRECTORY_SEPARATOR . 'storage';

        $appConfig = $container->get(AppConfig::class);
        self::assertInstanceOf(AppConfig::class, $appConfig);
        self::assertSame($storageDir, $appConfig->storageDir());
        self::assertSame(
            $storageDir . DIRECTORY_SEPARATOR . 'logs',
            $appConfig->logDir()
        );
        // Legacy Container-Keys dürfen nicht mehr existieren.
        self::assertFalse($container->has('config.storage_dir'));
        self::assertFalse($container->has('config.log_dir'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bindingsProvider')]
    public function testContainerBindingResolves(string $id, string $expectedType): void
    {
        $container = (new Bootstrap($this->projectDir))->buildContainer();
        $service   = $container->get($id);
        self::assertInstanceOf($expectedType, $service);
    }

    /**
     * @return array<string, array{0:string,1:string}>
     */
    public static function bindingsProvider(): array
    {
        return [
            'LoggerInterface'                => [LoggerInterface::class, LoggerInterface::class],
            'Psr17Factory'                   => [Psr17Factory::class, Psr17Factory::class],
            'ResponseFactoryInterface'       => [ResponseFactoryInterface::class, Psr17Factory::class],
            'ServerRequestFactoryInterface'  => [ServerRequestFactoryInterface::class, Psr17Factory::class],
            'StreamFactoryInterface'         => [StreamFactoryInterface::class, Psr17Factory::class],
            'UploadedFileFactoryInterface'   => [UploadedFileFactoryInterface::class, Psr17Factory::class],
            'UriFactoryInterface'            => [UriFactoryInterface::class, Psr17Factory::class],
            'ServerRequestCreator'           => [ServerRequestCreator::class, ServerRequestCreator::class],
            'UrlRepository'                  => [UrlRepository::class, FileSystemUrlRepository::class],
            'UserRepository'                 => [UserRepository::class, FileUserRepository::class],
            'UrlStore'                       => [UrlStore::class, SqliteUrlStore::class],
            'ApiTokenAuthenticator'          => [ApiTokenAuthenticator::class, ApiTokenAuthenticator::class],
            'ApiTokenAuthMiddleware'         => [ApiTokenAuthMiddleware::class, ApiTokenAuthMiddleware::class],
            'SaveUrlService'                 => [SaveUrlService::class, SaveUrlService::class],
            'SaveUrlAction'                  => [SaveUrlAction::class, SaveUrlAction::class],
            'ImportUrlsService'              => [ImportUrlsService::class, ImportUrlsService::class],
            'ImportUrlsAction'               => [ImportUrlsAction::class, ImportUrlsAction::class],
            'Router'                         => [Router::class, Router::class],
        ];
    }

    public function testGlobalImportIsNotRoutable(): void
    {
        $router = (new Bootstrap($this->projectDir))->buildContainer()->get(Router::class);
        $this->expectException(\League\Route\Http\Exception\NotFoundException::class);
        $router->dispatch((new Psr17Factory())->createServerRequest('POST', '/import'));
    }

    public function testPsr17FactoryIsSharedAcrossInterfaces(): void
    {
        $container = (new Bootstrap($this->projectDir))->buildContainer();
        $factory   = $container->get(Psr17Factory::class);

        self::assertSame($factory, $container->get(ResponseFactoryInterface::class));
        self::assertSame($factory, $container->get(ServerRequestFactoryInterface::class));
        self::assertSame($factory, $container->get(StreamFactoryInterface::class));
        self::assertSame($factory, $container->get(UploadedFileFactoryInterface::class));
        self::assertSame($factory, $container->get(UriFactoryInterface::class));
    }

    public function testContainerEntriesAreSingletons(): void
    {
        $container = (new Bootstrap($this->projectDir))->buildContainer();
        self::assertSame($container->get(Router::class), $container->get(Router::class));
        self::assertSame($container->get(UrlStore::class), $container->get(UrlStore::class));
        self::assertSame($container->get(LoggerInterface::class), $container->get(LoggerInterface::class));
    }

    private function deleteRecursively(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->deleteRecursively($path . DIRECTORY_SEPARATOR . $entry);
        }
        @rmdir($path);
    }
}
