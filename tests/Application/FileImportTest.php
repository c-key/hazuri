<?php
declare(strict_types=1);

namespace Tests\Application;

use App\Application\ImportUrlsService;
use App\Application\SaveUrlService;
use App\Domain\Model\ApiToken;
use App\Domain\Model\Url;
use App\Domain\Model\Username;
use App\Infrastructure\Persistence\FileSystemUrlRepository;
use App\Infrastructure\Persistence\SqliteUrlStore;
use PDO;
use PHPUnit\Framework\TestCase;

final class FileImportTest extends TestCase
{
    private string $base;
    private string $dir;
    private string $file;
    private SaveUrlService $save;
    private Username $user;
    private ApiToken $token;
    private Url $url;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/hazuri_' . bin2hex(random_bytes(10));
        $this->save = new SaveUrlService(new FileSystemUrlRepository($this->base));
        $this->user = new Username('alice');
        $this->token = new ApiToken('test');
        $this->url = new Url('https://example.org:8443/path?q=1#anchor');
        $this->dir = $this->base . '/' . $this->user->hash() . '_' . $this->token->hash();
        $this->file = $this->dir . '/urls/' . $this->url->hash();
    }

    protected function tearDown(): void
    {
        $tree = new \RecursiveDirectoryIterator($this->base, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($tree, \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->base);
    }

    private function submit(): bool
    {
        return $this->save->save($this->user, $this->token, $this->url)->isSuccess();
    }

    public function testFileFirstAndDuplicateAcrossStates(): void
    {
        self::assertTrue($this->submit());
        self::assertFileDoesNotExist($this->dir . '/db.sqlite');
        self::assertFalse($this->submit());
        rename($this->file, $this->file . '.processing');
        self::assertFalse($this->submit());
        rename($this->file . '.processing', $this->file);
        $import = new ImportUrlsService($this->base, new SqliteUrlStore($this->base));
        self::assertSame(1, $import->import()->imported());
        self::assertSame($this->url->value(), file_get_contents($this->file . '.done'));
        self::assertFalse($this->submit());
        self::assertSame(0, $import->import()->imported());
        rename($this->file . '.done', $this->file);
        self::assertSame(1, $import->import()->skipped());
        $db = new PDO('sqlite:' . $this->dir . '/db.sqlite');
        self::assertSame(1, (int) $db->query('SELECT COUNT(*) FROM user_urls')->fetchColumn());
    }

    public function testSecondWriterCannotOverwritePublishedEntry(): void
    {
        $writer = new FileSystemUrlRepository($this->base);
        self::assertFalse($writer->exists($this->user, $this->token, $this->url));
        self::assertTrue($this->submit());
        self::assertSame([], glob($this->dir . '/.pending-*'));
        $result = $writer->save($this->user, $this->token, $this->url);
        self::assertFalse($result->isSuccess());
        self::assertSame($this->url->value(), file_get_contents($this->file));
    }

    public function testPartialWriteIsOutsideImportScan(): void
    {
        mkdir($this->dir . '/urls', 0700, true);
        file_put_contents($this->dir . '/.pending-test', 'https://unfinished.example');
        $import = new ImportUrlsService($this->base, new SqliteUrlStore($this->base));
        self::assertSame(0, $import->import()->imported());
        self::assertFileExists($this->dir . '/.pending-test');
    }

    public function testInvalidInputNeverReachesStore(): void
    {
        self::assertTrue($this->submit());
        file_put_contents($this->file, 'file:///tmp/example');
        $store = $this->createMock(\App\Domain\Port\UrlStore::class);
        $store->expects(self::never())->method('store');
        $store->expects(self::never())->method('storeByHash');

        $stats = (new ImportUrlsService($this->base, $store))->import();
        self::assertSame(1, $stats->failed());
        self::assertFileExists($this->file . '.invalid');
        self::assertFileDoesNotExist($this->file . '.done');
        self::assertSame(0, (new ImportUrlsService($this->base, $store))->import()->failed());
    }

    public function testOversizedInboxEntryIsQuarantinedWithoutStoring(): void
    {
        self::assertTrue($this->submit());
        $oversized = str_pad($this->url->value(), 2049, 'a');
        self::assertSame(2049, file_put_contents($this->file, $oversized));
        $store = $this->createMock(\App\Domain\Port\UrlStore::class);
        $store->expects(self::never())->method('store');
        $store->expects(self::never())->method('storeByHash');

        $stats = (new ImportUrlsService($this->base, $store))->import();
        self::assertSame(1, $stats->failed());
        self::assertSame(0, $stats->imported());
        self::assertFileDoesNotExist($this->file . '.processing');
        self::assertFileDoesNotExist($this->file . '.done');
        self::assertSame($oversized, file_get_contents($this->file . '.invalid'));
    }

    public function testConflictingDoneStatePreservesBothFilesWithoutStoring(): void
    {
        self::assertTrue($this->submit());
        $done = $this->file . '.done';
        self::assertSame(8, file_put_contents($done, 'previous'));
        $store = $this->createMock(\App\Domain\Port\UrlStore::class);
        $store->expects(self::never())->method('storeByHash');

        $stats = (new ImportUrlsService($this->base, $store))->import();

        self::assertSame(1, $stats->failed());
        self::assertSame(0, $stats->imported());
        self::assertSame($this->url->value(), file_get_contents($this->file));
        self::assertSame('previous', file_get_contents($done));
        self::assertFileDoesNotExist($this->file . '.processing');
    }

    public function testRetryAfterTemporaryFailure(): void
    {
        self::assertTrue($this->submit());
        $store = $this->createMock(\App\Domain\Port\UrlStore::class);
        $store->expects(self::once())->method('storeByHash')->willThrowException(new \RuntimeException('private'));
        self::assertSame(1, (new ImportUrlsService($this->base, $store))->import()->failed());
        touch($this->file . '.processing', time() - 65);
        $service = new ImportUrlsService($this->base, new SqliteUrlStore($this->base));
        $count = $service->import()->imported() + $service->import()->imported();
        self::assertSame(1, $count);
        self::assertFileExists($this->file . '.done');
    }

    public function testDuplicateIsSubmittedOnlyOnceAcrossTwoImports(): void
    {
        self::assertTrue($this->submit());
        $store = $this->createMock(\App\Domain\Port\UrlStore::class);
        $store->expects(self::once())->method('storeByHash')
            ->with($this->user->hash(), $this->token->hash(), $this->url)
            ->willReturn(false);
        $import = new ImportUrlsService($this->base, $store);
        self::assertSame(1, $import->import()->skipped());
        self::assertFileExists($this->file . '.done');
        self::assertSame(0, $import->import()->skipped());
    }

    public function testUnavailableDatabasePreservesFile(): void
    {
        mkdir($this->dir . '/db.sqlite', 0700, true);
        self::assertTrue($this->submit());
        $import = new ImportUrlsService($this->base, new SqliteUrlStore($this->base));
        self::assertSame(1, $import->import()->failed());
        self::assertSame($this->url->value(), file_get_contents($this->file . '.processing'));
        self::assertFileDoesNotExist($this->file . '.done');
    }

    public function testSearchIsScopedPaginatedAndLiteral(): void
    {
        $config = new \App\Config\AppConfig($this->base);
        $search = new \App\Infrastructure\Persistence\Sqlite\Query\SearchUris($config);
        $store = new SqliteUrlStore($this->base);
        self::assertSame([], $search->page($this->user, $this->token, '', 1));
        self::assertFileDoesNotExist($this->dir . '/db.sqlite');
        for ($i = 1; $i <= 27; ++$i) {
            $store->store($this->user, $this->token, new Url('https://example.org/' . $i));
        }
        self::assertCount(26, $search->page($this->user, $this->token, 'EXAMPLE', 1));
        self::assertSame(['https://example.org/2', 'https://example.org/1'], $search->page($this->user, $this->token, '', 2));
        self::assertSame([], $search->page($this->user, $this->token, '%', 1));
        $other = new ApiToken('other');
        $path = $config->dbPath($this->user->hash(), $other->hash());
        mkdir(dirname($path), 0700);
        // Include committed pages still in the WAL when building the isolation fixture.
        $db = new PDO('sqlite:' . $this->dir . '/db.sqlite');
        $db->exec('VACUUM INTO ' . $db->quote($path));
        self::assertSame([], $search->page($this->user, $other, '', 1));
    }

    public function testRevocationBeforeWriteCannotRecreateAccount(): void
    {
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects(self::never())->method('info');
        $repository = new FileSystemUrlRepository($this->base, $logger, requireAccount: true);
        try {
            $repository->save($this->user, $this->token, $this->url);
            self::fail('Revoked account must not accept writes');
        } catch (\RuntimeException) {
            self::assertDirectoryDoesNotExist($this->dir);
        }
    }

    public function testImportDoesNotRestoreRevokedAccount(): void
    {
        $store = new SqliteUrlStore($this->base, requireAccount: true);
        mkdir($this->dir, 0700);
        self::assertTrue($store->store($this->user, $this->token, $this->url));
        rename($this->dir, $this->base . '/revoked');
        try {
            $store->store($this->user, $this->token, new Url('https://example.org/next'));
            self::fail('Cached connection accepted a revoked account');
        } catch (\RuntimeException) {
            self::assertDirectoryDoesNotExist($this->dir);
        }
    }

    public function testRestorePreservesIndexedUrisDuplicateDetectionAndPendingImports(): void
    {
        self::assertTrue($this->submit());
        $store = new SqliteUrlStore($this->base);
        self::assertSame(1, (new ImportUrlsService($this->base, $store))->import()->imported());
        $pending = new Url('https://example.org/pending');
        self::assertTrue($this->save->save($this->user, $this->token, $pending)->isSuccess());

        $restored = $this->base . '/restored';
        $config = new \App\Config\AppConfig($restored);
        $userHash = $this->user->hash();
        $tokenHash = $this->token->hash();
        $inbox = $config->urlsDir($userHash, $tokenHash);
        mkdir($inbox, 0700, true);
        self::assertTrue(copy($this->file . '.done', $inbox . '/' . basename($this->file) . '.done'));
        self::assertTrue(copy(dirname($this->file) . '/' . $pending->hash(), $inbox . '/' . $pending->hash()));
        $source = new PDO('sqlite:' . $this->dir . '/db.sqlite');
        $target = $config->dbPath($userHash, $tokenHash);
        $source->exec('VACUUM INTO ' . $source->quote($target));
        $probe = new PDO('sqlite:' . $target);
        self::assertSame('ok', $probe->query('PRAGMA integrity_check')->fetchColumn());
        unset($probe);

        $search = new \App\Infrastructure\Persistence\Sqlite\Query\SearchUris($config);
        self::assertSame([$this->url->value()], $search->page($this->user, $this->token, '', 1));
        $save = new SaveUrlService(new FileSystemUrlRepository($restored, requireAccount: true));
        self::assertFalse($save->save($this->user, $this->token, $this->url)->isSuccess());
        self::assertFalse($save->save($this->user, $this->token, $pending)->isSuccess());
        $import = new ImportUrlsService($restored, new SqliteUrlStore($restored, requireAccount: true));
        self::assertSame(1, $import->import()->imported());
        self::assertSame(0, $import->import()->imported());
        self::assertSame([$pending->value(), $this->url->value()], $search->page($this->user, $this->token, '', 1));
        self::assertSame(1, $source->query('SELECT COUNT(*) FROM uris')->fetchColumn());
    }

    public function testLinkFailureRollsBackUrl(): void
    {
        $this->submit();
        $db = new PDO('sqlite:' . $this->dir . '/db.sqlite');
        (new \App\Infrastructure\Persistence\SqliteSchemaInitializer())->initialize($db);
        $db->exec("CREATE TRIGGER reject_link BEFORE INSERT ON user_urls BEGIN SELECT RAISE(ABORT, 'test'); END");
        $import = new ImportUrlsService($this->base, new SqliteUrlStore($this->base));
        self::assertSame(1, $import->import()->failed());
        self::assertSame(0, (int) $db->query('SELECT COUNT(*) FROM urls')->fetchColumn());
        self::assertFileExists($this->file . '.processing');
    }
}
