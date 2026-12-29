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

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testProductionRoundTrip(): void
    {
        $container = (new Bootstrap($this->projectDir, true))->buildContainer();
        $container->get(\App\Infrastructure\Http\HttpKernel::class);
        $config = $container->get(AppConfig::class);
        self::assertSame($this->projectDir . '/storage', $config->storageDir());
        $token = 'testtoken';
        mkdir($config->userDir(hash('sha256', 'alice'), hash('sha256', $token)), 0700);
        $send = static function (string $route, string $body = '', string $key = 'testtoken') use ($container) {
            $request = new \Nyholm\Psr7\ServerRequest('POST', '/users/alice/' . $route, ['AUTHORIZATION' => 'Bearer ' . $key], $body);
            return $container->get(Router::class)->dispatch($request);
        };
        self::assertSame(401, $send('search', '', 'wrong')->getStatusCode());
        $body = '{"url":"tel:+491234;ext=12"}';
        self::assertSame(201, $send('urls', $body)->getStatusCode());
        self::assertSame(409, $send('urls', $body)->getStatusCode());
        self::assertSame(413, $send('urls', str_repeat(' ', 16385))->getStatusCode());
        self::assertSame(1, $container->get(ImportUrlsService::class)->import()->imported());
        $response = $send('search');
        self::assertSame(200, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"items":["tel:+491234;ext=12"],"more":false}', (string) $response->getBody());
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testCollectionModePreservesDataAcrossTokenRotation(): void
    {
        $storage = $this->projectDir . '/storage';
        $private = $storage . '/credentials';
        mkdir($private, 0700);
        $registry = $private . '/registry.json';
        self::assertTrue(copy(dirname(__DIR__) . '/config/config.php', $this->projectDir . '/config/config.php'));

        $admin = new \App\Infrastructure\Persistence\FileCollectionCredentialAdmin($registry);
        $admin->initialize();
        $alice = new \App\Domain\Model\Username('alice');
        $old = $admin->issue($alice);
        $replacement = $admin->issue($alice, $old['collectionId']);
        $separate = $admin->issue($alice);
        $legacy = $storage . '/' . $alice->hash() . '_' . hash('sha256', 'legacy-fixture');
        mkdir($legacy . '/urls', 0700, true);

        $container = (new Bootstrap($this->projectDir, true))->buildContainer();
        $config = $container->get(AppConfig::class);
        $router = $container->get(Router::class);
        $root = $config->collectionDir($old['collectionId']);
        $uri = 'https://example.org/shared-by-rotated-tokens';
        $hash = hash('sha256', $uri);
        file_put_contents($legacy . '/urls/' . $hash, $uri);
        $title = 'Notizen <Entwurf> & Grüße';
        $body = json_encode(['url' => $uri, 'title' => $title], JSON_THROW_ON_ERROR);
        $send = static function (string $route, string $token, string $body = '', string $username = 'alice', array $headers = []) use ($router): \Psr\Http\Message\ResponseInterface {
            return $router->dispatch(new \Nyholm\Psr7\ServerRequest(
                'POST', '/users/' . $username . '/' . $route, ['Authorization' => 'Bearer ' . $token] + $headers, $body,
            ));
        };
        $oldToken = $old['token']->value();
        $newToken = $replacement['token']->value();
        $separateToken = $separate['token']->value();
        self::assertSame(401, $send('urls', 'legacy-fixture', $body)->getStatusCode());
        self::assertSame(401, $send('search', $newToken, username: 'bob')->getStatusCode());
        self::assertSame(500, $send('urls', $oldToken, $body)->getStatusCode());
        self::assertDirectoryDoesNotExist($root);
        mkdir($root, 0700);
        $invalidBody = json_encode(['url' => $uri, 'title' => ['not text']], JSON_THROW_ON_ERROR);
        self::assertSame(400, $send('urls', $oldToken, $invalidBody)->getStatusCode());
        self::assertSame(201, $send('urls', $oldToken, $body)->getStatusCode());
        $duplicateBody = json_encode(['url' => $uri, 'title' => 'Anderer Titel'], JSON_THROW_ON_ERROR);
        self::assertSame(409, $send('urls', $newToken, $duplicateBody)->getStatusCode());
        self::assertFileDoesNotExist($root . '/db.sqlite');
        self::assertJsonStringEqualsJsonString('{"items":[],"more":false}', (string) $send('search', $newToken)->getBody());

        $admin->revoke($alice, $old['collectionId'], $old['tokenId']);
        self::assertSame(401, $send('urls', $oldToken, $body)->getStatusCode());
        self::assertSame(401, $send('search', $oldToken)->getStatusCode());
        self::assertSame(1, $container->get(ImportUrlsService::class)->import()->imported());
        self::assertFileExists($legacy . '/urls/' . $hash);
        self::assertFileExists($root . '/urls/' . $hash . '.done');
        self::assertSame(409, $send('urls', $newToken, $body)->getStatusCode());
        $result = $send('search', $newToken);
        self::assertSame(200, $result->getStatusCode());
        self::assertSame('no-store', $result->getHeaderLine('Cache-Control'));
        self::assertSame(['items' => [$uri], 'more' => false], json_decode((string) $result->getBody(), true, flags: JSON_THROW_ON_ERROR));
        $details = ['X-Bookmark-Details' => '1', 'X-Search' => rawurlencode('Notizen')];
        $withTitle = $send('search', $newToken, headers: $details);
        self::assertSame(200, $withTitle->getStatusCode());
        self::assertSame('application/json', $withTitle->getHeaderLine('Content-Type'));
        self::assertSame(['items' => [['url' => $uri, 'title' => $title, 'tags' => [], 'archive' => ['pending' => false, 'eligible' => true]]], 'more' => false], json_decode((string) $withTitle->getBody(), true, flags: JSON_THROW_ON_ERROR));

        $json = ['Content-Type' => 'application/json'];
        $archiveBody = static fn (string $url, bool $pending, bool $confirmed): string => json_encode(
            ['url' => $url, 'pending' => $pending, 'confirmedPublic' => $confirmed], JSON_THROW_ON_ERROR,
        );
        $queue = $archiveBody($uri, true, true);
        self::assertSame(401, $send('archive', $oldToken, $queue, headers: $json)->getStatusCode());
        self::assertSame(415, $send('archive', $newToken, $queue)->getStatusCode());
        self::assertSame(413, $send('archive', $newToken, str_repeat(' ', 16385), headers: $json)->getStatusCode());
        self::assertSame(400, $send('archive', $newToken, $archiveBody($uri, true, false), headers: $json)->getStatusCode());
        foreach ([
            'https://example.org/private?key=fake',
            'https://example.org/#private',
            'https://user:fake@example.org/',
            'https://example.org:443/',
            'https://127.0.0.1/',
            'https://[::1]/',
            'https://example.org.internal/',
            'ftp://example.org/public',
        ] as $ineligible) {
            self::assertSame(400, $send('archive', $newToken, $archiveBody($ineligible, true, true), headers: $json)->getStatusCode());
        }
        self::assertSame(404, $send('archive', $newToken, $archiveBody('https://example.org/not-imported', true, true), headers: $json)->getStatusCode());
        for ($i = 0; $i < 2; ++$i) {
            $archiveResponse = $send('archive', $newToken, $queue, headers: $json);
            self::assertSame(200, $archiveResponse->getStatusCode());
            self::assertSame('no-store', $archiveResponse->getHeaderLine('Cache-Control'));
            self::assertJsonStringEqualsJsonString('{"pending":true}', (string) $archiveResponse->getBody());
        }

        $tagBody = static fn (mixed $tags): string => json_encode(['url' => $uri, 'tags' => $tags], JSON_THROW_ON_ERROR);
        self::assertSame(401, $send('tags', $oldToken, $tagBody(['Privat']))->getStatusCode());
        self::assertSame(400, $send('tags', $newToken, $tagBody((object) ['tag' => 'Privat']))->getStatusCode());
        $tagResponse = $send('tags', $newToken, $tagBody([' Projekt ', 'Projekt', 'Leseliste']));
        self::assertSame(200, $tagResponse->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"tags":["Projekt","Leseliste"]}', (string) $tagResponse->getBody());
        $tagSearch = ['X-Bookmark-Details' => '1', 'X-Search' => 'Leseliste'];
        $tagged = $send('search', $newToken, headers: $tagSearch);
        self::assertSame(200, $tagged->getStatusCode());
        self::assertSame(['items' => [['url' => $uri, 'title' => $title, 'tags' => ['Leseliste', 'Projekt'], 'archive' => ['pending' => true, 'eligible' => true]]], 'more' => false], json_decode((string) $tagged->getBody(), true, flags: JSON_THROW_ON_ERROR));

        // Even a copy of the other collection's database must not expose its rows.
        $separateDir = $config->collectionDir($separate['collectionId']);
        mkdir($separateDir, 0700);
        $snapshot = new \PDO('sqlite:' . $root . '/db.sqlite');
        $snapshot->exec('VACUUM INTO ' . $snapshot->quote($separateDir . '/db.sqlite'));
        self::assertJsonStringEqualsJsonString('{"items":[],"more":false}', (string) $send('search', $separateToken)->getBody());
        self::assertJsonStringEqualsJsonString('{"items":[],"more":false}', (string) $send('search', $separateToken, headers: $details)->getBody());
        self::assertSame(404, $send('archive', $separateToken, $queue, headers: $json)->getStatusCode());
        $cancel = $archiveBody($uri, false, false);
        for ($i = 0; $i < 2; ++$i) {
            $cancelled = $send('archive', $newToken, $cancel, headers: $json);
            self::assertSame(200, $cancelled->getStatusCode());
            self::assertJsonStringEqualsJsonString('{"pending":false}', (string) $cancelled->getBody());
        }
        $afterCancel = json_decode((string) $send('search', $newToken, headers: $details)->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['pending' => false, 'eligible' => true], $afterCancel['items'][0]['archive']);
        self::assertSame(404, $send('tags', $separateToken, $tagBody(['Andere Sammlung']))->getStatusCode());
        self::assertSame(400, $send('tags', $newToken, $tagBody(['kein,Tag']))->getStatusCode());
        self::assertSame(200, $send('tags', $newToken, $tagBody([]))->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"items":[],"more":false}', (string) $send('search', $newToken, headers: $tagSearch)->getBody());

        self::assertTrue(rename($registry, $registry . '.offline'));
        self::assertSame(503, $send('search', $newToken)->getStatusCode());
        self::assertSame(503, $send('urls', 'legacy-fixture', $body)->getStatusCode());
        $this->expectException(\League\Route\Http\Exception\NotFoundException::class);
        $send('archive-dispatch', $newToken, $queue, headers: $json);
    }

    public function testArchiveDispatchRequiresFreshConsentAndDoesNotConvertNominations(): void
    {
        $fixture = $this->projectDir . '/config/config.php';
        $configPhp = file_get_contents(dirname(__DIR__) . '/config/config.php');
        file_put_contents($fixture, str_replace('return [', "return [\n    'archive_dispatch_enabled' => true,", $configPhp));
        $container = (new Bootstrap($this->projectDir))->buildContainer();
        $config = $container->get(AppConfig::class);
        mkdir(dirname($config->collectionRegistryPath), 0700);
        $admin = new \App\Infrastructure\Persistence\FileCollectionCredentialAdmin($config->collectionRegistryPath);
        $admin->initialize();
        $issued = $admin->issue(new \App\Domain\Model\Username('alice'));
        $id = $issued['collectionId'];
        mkdir($config->collectionDir($id), 0700);
        $url = new \App\Domain\Model\Url('https://example.org/public-document');
        $store = $container->get(UrlStore::class);
        self::assertTrue($store->storeForCollection($id, $url));
        $router = $container->get(Router::class);
        $send = static fn (string $route, array $data, string $token) => $router->dispatch(new \Nyholm\Psr7\ServerRequest(
            'POST', '/users/alice/' . $route,
            ['Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json'],
            json_encode(['url' => $url->value()] + $data, JSON_THROW_ON_ERROR),
        ));
        $token = $issued['token']->value();
        $capability = $router->dispatch(new \Nyholm\Psr7\ServerRequest('POST', '/users/alice/search', [
            'Authorization' => 'Bearer ' . $token, 'X-Bookmark-Details' => '1',
        ]));
        self::assertSame(200, $capability->getStatusCode());
        self::assertTrue(json_decode((string) $capability->getBody(), true, flags: JSON_THROW_ON_ERROR)['archiveDispatchEnabled']);
        $local = ['pending' => true, 'confirmedPublic' => true];
        $dispatch = ['pending' => true, 'confirmedSend' => true];
        self::assertSame(200, $send('archive', $local, $token)->getStatusCode());
        self::assertSame(401, $send('archive-dispatch', $dispatch, 'invalid')->getStatusCode());
        self::assertSame(400, $send('archive-dispatch', $local, $token)->getStatusCode());
        self::assertSame(400, $send('archive-dispatch', ['pending' => true, 'confirmedSend' => 'true'], $token)->getStatusCode());
        $search = $container->get(\App\Infrastructure\Persistence\Sqlite\Query\SearchUris::class);
        $context = new \App\Domain\Model\CollectionContext($id);
        self::assertArrayNotHasKey('dispatch', $search->pageForCollection($context, '', 1, true)[0]['archive']);
        $queued = $send('archive-dispatch', $dispatch, $token);
        self::assertSame(200, $queued->getStatusCode());
        self::assertSame('no-store', $queued->getHeaderLine('Cache-Control'));
        self::assertJsonStringEqualsJsonString('{"queued":true}', (string) $queued->getBody());
        self::assertSame(409, $send('archive-dispatch', $dispatch, $token)->getStatusCode());
        self::assertSame('queued', $search->pageForCollection($context, '', 1, true)[0]['archive']['dispatch']['state']);
        $cancelled = $send('archive-dispatch', ['pending' => false], $token);
        self::assertSame(200, $cancelled->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"queued":false}', (string) $cancelled->getBody());
        self::assertSame(['pending' => true, 'eligible' => true], $search->pageForCollection($context, '', 1, true)[0]['archive']);
    }

    public function testWaybackWorkerOptInAndEmptyQueue(): void
    {
        $root = dirname(__DIR__);
        mkdir($this->projectDir . '/bin', 0700);
        mkdir($this->projectDir . '/vendor', 0700);
        self::assertTrue(copy($root . '/bin/wayback-worker.php', $this->projectDir . '/bin/wayback-worker.php'));
        self::assertTrue(copy($root . '/config/config.php', $this->projectDir . '/config/config.php'));
        file_put_contents($this->projectDir . '/vendor/autoload.php', '<?php require ' . var_export($root . '/vendor/autoload.php', true) . ';');
        $private = $this->projectDir . '/storage/credentials';
        mkdir($private, 0700);
        $admin = new \App\Infrastructure\Persistence\FileCollectionCredentialAdmin($private . '/registry.json');
        $admin->initialize();
        $issued = $admin->issue(new \App\Domain\Model\Username('alice'));
        $id = $issued['collectionId'];
        $config = (new Bootstrap($this->projectDir))->buildContainer()->get(AppConfig::class);
        mkdir($config->collectionDir($id), 0700);
        $process = proc_open([PHP_BINARY, $this->projectDir . '/bin/wayback-worker.php', '--once', $id->value],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->projectDir);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(1, proc_close($process));
        self::assertSame('', $stdout);
        self::assertStringContainsString('Wayback worker could not run.', $stderr);
        self::assertFileDoesNotExist($config->storageDir() . '/.wayback.lock');
        self::assertFileDoesNotExist($config->storageDir() . '/wayback-throttle.sqlite');

        // Enable dispatch but leave the collection empty: the real CLI must not make a request.
        $fixture = $this->projectDir . '/config/config.php';
        file_put_contents($fixture, str_replace('return [', "return [\n    'archive_dispatch_enabled' => true,", file_get_contents($fixture)));
        $store = new SqliteUrlStore($config->storageDir(), config: $config, requireAccount: true);
        self::assertTrue($store->storeForCollection($id, new \App\Domain\Model\Url('https://example.org/not-queued')));
        // Disable HTTPS streams in the child as an additional guard against outbound requests.
        $process = proc_open([PHP_BINARY, '-d', 'allow_url_fopen=0', $this->projectDir . '/bin/wayback-worker.php', '--once', $id->value],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->projectDir, [
                'HAZURI_WAYBACK_ACCESS_KEY' => bin2hex(random_bytes(8)),
                'HAZURI_WAYBACK_SECRET_KEY' => bin2hex(random_bytes(8)),
            ]);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stderr);
        self::assertSame("No Wayback job processed.\n", $stdout);
        self::assertSame('', $stderr);
        self::assertFileExists($config->storageDir() . '/wayback-throttle.sqlite');
        // A collection with no active binding must not claim a pending job.
        $url = new \App\Domain\Model\Url('https://example.org/not-queued');
        $jobs = $store->archiveJobs($id);
        self::assertNotNull($jobs);
        self::assertTrue($jobs->enqueue($url));

        $runLockedWorker = function () use ($id): array {
            $process = proc_open([PHP_BINARY, '-d', 'allow_url_fopen=0', $this->projectDir . '/bin/wayback-worker.php', '--once', $id->value],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->projectDir, [
                    'HAZURI_WAYBACK_ACCESS_KEY' => bin2hex(random_bytes(8)),
                    'HAZURI_WAYBACK_SECRET_KEY' => bin2hex(random_bytes(8)),
                ]);
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            return [proc_close($process), $stdout, $stderr];
        };
        $lockPath = $config->storageDir() . '/.wayback.lock';
        self::assertTrue(chmod($lockPath, 0644));
        [$exit, $stdout, $stderr] = $runLockedWorker();
        self::assertSame(1, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Wayback worker could not run.', $stderr);
        self::assertTrue(chmod($lockPath, 0600));

        $lock = fopen($lockPath, 'r+');
        self::assertIsResource($lock);
        try {
            self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            self::assertSame([75, '', ''], $runLockedWorker());
        } finally {
            fclose($lock);
        }

        $admin->revoke(new \App\Domain\Model\Username('alice'), $id, $issued['tokenId']);
        $process = proc_open([PHP_BINARY, '-d', 'allow_url_fopen=0', $this->projectDir . '/bin/wayback-worker.php', '--once', $id->value],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->projectDir, [
                'HAZURI_WAYBACK_ACCESS_KEY' => bin2hex(random_bytes(8)),
                'HAZURI_WAYBACK_SECRET_KEY' => bin2hex(random_bytes(8)),
            ]);
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(1, proc_close($process));
        self::assertSame('', $stdout);
        self::assertStringContainsString('Wayback worker could not run.', $stderr);
        $job = $jobs->claim();
        self::assertNotNull($job, 'A refused worker must leave the job in the queue');
        self::assertSame($url->value(), $job['url']);
    }

    public function testCollectionAcceptanceFromIntakeToPaginatedSearch(): void
    {
        self::assertTrue(copy(dirname(__DIR__) . '/config/config.php', $this->projectDir . '/config/config.php'));
        $private = $this->projectDir . '/storage/credentials';
        mkdir($private, 0700);
        $admin = new \App\Infrastructure\Persistence\FileCollectionCredentialAdmin($private . '/registry.json');
        $admin->initialize();
        $container = (new Bootstrap($this->projectDir))->buildContainer();
        $config = $container->get(AppConfig::class);
        $router = $container->get(Router::class);
        $tokens = [];
        foreach (['alice', 'bob'] as $user) {
            $issued = $admin->issue(new \App\Domain\Model\Username($user));
            mkdir($config->collectionDir($issued['collectionId']), 0700);
            $tokens[$user] = $issued['token']->value();
        }
        $request = static function (string $user, string $action, array $headers = [], string $body = '') use ($router, $tokens): \Psr\Http\Message\ResponseInterface {
            return $router->dispatch(new \Nyholm\Psr7\ServerRequest(
                'POST', '/users/' . $user . '/' . $action,
                $headers + ['Authorization' => 'Bearer ' . $tokens[$user]], $body,
            ));
        };
        $read = static function (\Psr\Http\Message\ResponseInterface $response): array {
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
            return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        };

        $submitted = [];
        for ($i = 1; $i <= 26; ++$i) {
            $uri = 'https://example.org/item/' . $i . '?q=%2B';
            self::assertSame(201, $request('alice', 'urls', ['Content-Type' => 'application/json'], json_encode(['url' => $uri], JSON_THROW_ON_ERROR))->getStatusCode());
            $submitted[] = $uri;
        }
        self::assertSame(['items' => [], 'more' => false], $read($request('alice', 'search')));
        self::assertSame(26, $container->get(ImportUrlsService::class)->import()->imported());

        $filter = ['X-Search' => rawurlencode('%2B')];
        $first = $read($request('alice', 'search', $filter));
        $second = $read($request('alice', 'search', $filter + ['X-Page' => '2']));
        self::assertCount(25, $first['items']);
        self::assertTrue($first['more']);
        self::assertCount(1, $second['items']);
        self::assertFalse($second['more']);
        self::assertEqualsCanonicalizing($submitted, array_merge($first['items'], $second['items']));
        self::assertSame($first, $read($request('alice', 'search', $filter + ['X-Page' => '1'])));
        self::assertSame(['items' => [], 'more' => false], $read($request('bob', 'search', $filter)));
        self::assertSame(401, $request('bob', 'search', ['Authorization' => 'Bearer ' . $tokens['alice']])->getStatusCode());
    }

    public function testLocalHttpRouterServesCollectionAssetsAndAuthenticatedApi(): void
    {
        if (getenv('HAZURI_HTTP_SMOKE') !== '1') {
            self::markTestSkipped('Requires a local loopback server; set HAZURI_HTTP_SMOKE=1 to run.');
        }
        $root = dirname(__DIR__);
        foreach (['public', 'bin', 'vendor'] as $dir) {
            mkdir($this->projectDir . '/' . $dir, 0700);
        }
        foreach (['bin/dev-router.php', 'public/index.php', 'public/collection.php', 'public/collection.js', 'public/collection.css'] as $file) {
            self::assertTrue(copy($root . '/' . $file, $this->projectDir . '/' . $file));
        }
        file_put_contents($this->projectDir . '/vendor/autoload.php', '<?php require ' . var_export($root . '/vendor/autoload.php', true) . ';');
        // Exercise the shipped V1 configuration rather than the legacy PHPUnit fixture.
        self::assertTrue(copy($root . '/config/config.php', $this->projectDir . '/config/config.php'));
        $private = $this->projectDir . '/storage/credentials';
        mkdir($private, 0700);
        $admin = new \App\Infrastructure\Persistence\FileCollectionCredentialAdmin($private . '/registry.json');
        $admin->initialize();
        $issued = $admin->issue(new \App\Domain\Model\Username('alice'));
        $token = $issued['token']->value();
        mkdir($this->projectDir . '/storage/collection-' . $issued['collectionId']->value, 0700);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::assertIsString($address);
        $log = $this->projectDir . '/server.log';
        $server = proc_open([PHP_BINARY, '-S', $address, '-t', 'public', 'bin/dev-router.php'], [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $this->projectDir);
        self::assertIsResource($server);
        try {
            $ready = false;
            for ($i = 0; $i < 100; ++$i) {
                if (!proc_get_status($server)['running']) {
                    break;
                }
                $probe = @stream_socket_client('tcp://' . $address, timeout: 0.1);
                if ($probe !== false) {
                    fclose($probe);
                    $ready = true;
                    break;
                }
                usleep(20000);
            }
            self::assertTrue($ready, 'Local server did not start or is not reachable: ' . trim((string) file_get_contents($log)));
            $send = static function (string $path, string $method = 'GET', array $headers = []) use ($address): array {
                $context = stream_context_create(['http' => [
                    'method' => $method, 'header' => $headers, 'ignore_errors' => true,
                    'follow_location' => 0, 'timeout' => 2,
                ]]);
                $body = file_get_contents('http://' . $address . $path, false, $context);
                return [http_get_last_response_headers() ?? [], $body];
            };
            [$headers, $html] = $send('/');
            self::assertStringContainsString(' 200 ', $headers[0]);
            self::assertStringContainsString('id="search"', $html);
            self::assertStringContainsString('Content-Security-Policy:', implode("\n", $headers));
            foreach (['/collection.js', '/collection.css'] as $asset) {
                [$headers, $body] = $send($asset);
                self::assertStringContainsString(' 200 ', $headers[0]);
                self::assertSame(file_get_contents($root . '/public' . $asset), $body);
            }
            [$headers] = $send('/users/alice/search', 'POST');
            self::assertStringContainsString(' 401 ', $headers[0]);
            [$headers, $body] = $send('/users/alice/search', 'POST', ['Authorization: Bearer ' . $token]);
            self::assertStringContainsString(' 200 ', $headers[0]);
            self::assertJsonStringEqualsJsonString('{"items":[],"more":false}', $body);

            // The real SAPI must send stored bookmark text as JSON, not HTML.
            $url = new \App\Domain\Model\Url('https://example.org/notes');
            $title = new \App\Domain\Model\BookmarkTitle('Notizen <Entwurf> & Grüße');
            $store = (new Bootstrap($this->projectDir))->buildContainer()->get(UrlStore::class);
            self::assertTrue($store->storeForCollection($issued['collectionId'], $url, $title));
            [$headers, $body] = $send('/users/alice/search', 'POST', [
                'Authorization: Bearer ' . $token,
                'X-Bookmark-Details: 1',
            ]);
            self::assertStringContainsString(' 200 ', $headers[0]);
            $headers = array_map('strtolower', $headers);
            self::assertSame(['content-type: application/json'], array_values(array_filter(
                $headers, static fn (string $header): bool => str_starts_with($header, 'content-type:'),
            )));
            self::assertContains('x-content-type-options: nosniff', $headers);
            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            self::assertCount(1, $data['items']);
            self::assertSame($url->value(), $data['items'][0]['url']);
            self::assertSame($title->value, $data['items'][0]['title']);
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    public function testCliImportUsesExclusiveLockAndCanResume(): void
    {
        $root = dirname(__DIR__);
        mkdir($this->projectDir . '/bin');
        mkdir($this->projectDir . '/vendor');
        copy($root . '/bin/import.php', $this->projectDir . '/bin/import.php');
        file_put_contents($this->projectDir . '/vendor/autoload.php', '<?php require ' . var_export($root . '/vendor/autoload.php', true) . ';');
        self::assertTrue(copy($root . '/config/config.php', $this->projectDir . '/config/config.php'));
        $private = $this->projectDir . '/storage/credentials';
        mkdir($private, 0700);
        $admin = new \App\Infrastructure\Persistence\FileCollectionCredentialAdmin($private . '/registry.json');
        $admin->initialize();
        $issued = $admin->issue(new \App\Domain\Model\Username('alice'));
        mkdir($this->projectDir . '/storage/collection-' . $issued['collectionId']->value, 0700);
        $container = (new Bootstrap($this->projectDir))->buildContainer();
        $response = $container->get(Router::class)->dispatch(new \Nyholm\Psr7\ServerRequest(
            'POST', '/users/alice/urls', ['Authorization' => 'Bearer ' . $issued['token']->value()],
            '{"url":"https://example.org/"}',
        ));
        self::assertSame(201, $response->getStatusCode());
        $run = function (): array {
            $process = proc_open([PHP_BINARY, $this->projectDir . '/bin/import.php'], [1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            return [proc_close($process), $output, $errors];
        };
        $lock = fopen($this->projectDir . '/storage/.import.lock', 'c');
        try {
            self::assertTrue(flock($lock, LOCK_EX));
            self::assertSame(75, $run()[0]);
        } finally {
            fclose($lock);
        }
        [$exit, $output, $errors] = $run();
        self::assertSame(0, $exit, $errors);
        self::assertSame(1, json_decode($output, true, flags: JSON_THROW_ON_ERROR)['imported']);
        self::assertSame(0, json_decode($run()[1], true, flags: JSON_THROW_ON_ERROR)['imported']);
    }

    public function testBookmarkHtmlCliQueuesNewUrlsAndOnlyFillsMissingTitles(): void
    {
        $root = dirname(__DIR__);
        foreach (['bin', 'vendor'] as $dir) {
            mkdir($this->projectDir . '/' . $dir, 0700);
        }
        foreach (['bin/bookmark-import.php', 'bin/import.php', 'config/config.php'] as $file) {
            self::assertTrue(copy($root . '/' . $file, $this->projectDir . '/' . $file));
        }
        file_put_contents($this->projectDir . '/vendor/autoload.php', '<?php require ' . var_export($root . '/vendor/autoload.php', true) . ';');
        $container = (new Bootstrap($this->projectDir))->buildContainer();
        $config = $container->get(AppConfig::class);
        mkdir(dirname($config->collectionRegistryPath), 0700);
        $admin = new \App\Infrastructure\Persistence\FileCollectionCredentialAdmin($config->collectionRegistryPath);
        $admin->initialize();
        $issued = $admin->issue(new \App\Domain\Model\Username('alice'));
        $id = $issued['collectionId'];
        mkdir($config->collectionDir($id), 0700);
        $ctx = new \App\Domain\Model\CollectionContext($id);
        $inbox = $container->get(UrlRepository::class);
        $inbox->saveForCollection($ctx, new \App\Domain\Model\Url('https://example.org/old'));
        $inbox->saveForCollection($ctx, new \App\Domain\Model\Url('https://example.org/keep'), new \App\Domain\Model\BookmarkTitle('Original'));
        self::assertSame(2, $container->get(ImportUrlsService::class)->import()->imported());

        $input = $this->projectDir . '/reviewed.html';
        file_put_contents($input, <<<'HTML'
<!DOCTYPE NETSCAPE-Bookmark-file-1>
<DL><DT><A HREF="https://example.org/new">Neuer Titel</A>
<DT><A HREF="https://example.org/old">Ergänzt</A>
<DT><A HREF="https://example.org/keep">Nicht überschreiben</A>
<DT><A HREF="https://example.org/old">Duplikat</A>
<DT><A HREF="file:///private.txt">Ignoriert</A></DL>
HTML);
        $run = function (string $command, string ...$args): array {
            $process = proc_open([PHP_BINARY, $this->projectDir . '/bin/' . $command, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            [$output, $errors] = array_map('stream_get_contents', array_values($pipes));
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            return [proc_close($process), $output, $errors];
        };
        self::assertSame(2, $run('bookmark-import.php', $id->value, $input)[0]);
        $lock = fopen($config->storageDir() . '/.import.lock', 'c');
        try {
            self::assertTrue(flock($lock, LOCK_EX));
            self::assertSame(75, $run('bookmark-import.php', '--apply', $id->value, $input)[0]);
        } finally {
            fclose($lock);
        }
        [$exit, $output, $errors] = $run('bookmark-import.php', '--apply', $id->value, $input);
        self::assertSame(0, $exit, $errors);
        self::assertSame(['queued' => 1, 'titlesAdded' => 1, 'alreadyKnownUnchanged' => 1,
            'duplicatesInFile' => 1, 'ignoredInFile' => 1, 'failed' => 0], json_decode($output, true, flags: JSON_THROW_ON_ERROR));
        [$exit, $output, $errors] = $run('import.php');
        self::assertSame(0, $exit, $errors);
        self::assertSame(1, json_decode($output, true, flags: JSON_THROW_ON_ERROR)['imported']);
        [$exit, $output, $errors] = $run('bookmark-import.php', '--apply', $id->value, $input);
        self::assertSame(0, $exit, $errors);
        self::assertSame(3, json_decode($output, true, flags: JSON_THROW_ON_ERROR)['alreadyKnownUnchanged']);
        $rows = $container->get(\App\Infrastructure\Persistence\Sqlite\Query\SearchUris::class)->pageForCollection($ctx, '', 1, true);
        $titles = array_column($rows, 'title', 'url');
        ksort($titles);
        self::assertSame([
            'https://example.org/keep' => 'Original',
            'https://example.org/new' => 'Neuer Titel',
            'https://example.org/old' => 'Ergänzt',
        ], $titles);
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
