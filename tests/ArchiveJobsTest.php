<?php
declare(strict_types=1);

namespace Tests;

use App\Application\ProcessArchiveJob;
use App\Domain\Model\{CollectionId, Url};
use App\Domain\Port\BookmarkArchiveClient;
use App\Infrastructure\Persistence\Sqlite\ArchiveJobs;
use App\Infrastructure\Persistence\SqliteSchemaInitializer;
use PDO;
use PHPUnit\Framework\TestCase;

final class ArchiveJobsTest extends TestCase
{
    public function testOnlyFreshConsentQueuesJobsAndCancellationWinsBeforeClaim(): void
    {
        [$db, $id, $url] = $this->fixture();
        $schema = new SqliteSchemaInitializer();
        $schema->initializeArchiveRequests($db);
        $db->prepare('INSERT INTO collection_archive_requests VALUES (?, 1)')->execute([$id->value]);
        $jobs = new ArchiveJobs($db, $id);
        $other = new ArchiveJobs($db, new CollectionId(str_repeat('b', 32)));
        $client = new class implements BookmarkArchiveClient {
            public array $calls = [];
            public function capture(string $url): ?string
            {
                $this->calls[] = $url;
                return '20261225000000';
            }
        };
        $worker = new ProcessArchiveJob($jobs, $client);
        self::assertFalse($worker->runOne());
        self::assertFalse($other->enqueue($url));
        self::assertFalse($jobs->enqueue(new Url('https://example.org/private?key=fake')));
        self::assertTrue($jobs->enqueue($url));
        self::assertFalse($jobs->enqueue($url));
        self::assertNull($other->claim());
        self::assertFalse($other->cancel($url));
        self::assertTrue($jobs->cancel($url));
        self::assertFalse($worker->runOne());
        self::assertSame([], $client->calls);
        self::assertTrue($jobs->enqueue($url));
        self::assertTrue($worker->runOne());
        self::assertFalse($worker->runOne());
        self::assertFalse($jobs->enqueue($url));
        self::assertSame([$url->value()], $client->calls);
        self::assertSame(['state' => 'captured', 'captured_at' => '20261225000000'], $db->query('SELECT state,captured_at FROM collection_archive_jobs')->fetch(PDO::FETCH_ASSOC));
        self::assertSame(1, $db->query('SELECT count(*) FROM collection_archive_requests')->fetchColumn());
    }

    public function testWorkersDoNotReclaimAnInterruptedSubmission(): void
    {
        [$db, $id, $url] = $this->fixture();
        $first = new ArchiveJobs($db, $id);
        $second = new ArchiveJobs($db, $id);
        self::assertTrue($first->enqueue($url));
        self::assertSame(['id' => 1, 'url' => $url->value(), 'matches' => true], $first->claim());
        self::assertNull($second->claim());
        self::assertFalse($second->cancel($url));
        self::assertFalse($second->enqueue($url));
    }

    public function testChangedUrlIsBlockedAndUncertainCaptureIsNotRetried(): void
    {
        [$db, $id, $url] = $this->fixture();
        $jobs = new ArchiveJobs($db, $id);
        $client = new class implements BookmarkArchiveClient {
            public int $calls = 0;
            public function capture(string $url): ?string
            {
                ++$this->calls;
                throw new \RuntimeException('Request timed out');
            }
        };
        $worker = new ProcessArchiveJob($jobs, $client);
        self::assertTrue($jobs->enqueue($url));
        $db->exec("UPDATE uris SET original_uri = 'https://example.org/changed' WHERE url_id = 1");
        self::assertTrue($worker->runOne());
        self::assertSame(0, $client->calls);
        self::assertSame('blocked', $db->query('SELECT state FROM collection_archive_jobs')->fetchColumn());

        [$db, $id, $url] = $this->fixture();
        $jobs = new ArchiveJobs($db, $id);
        $worker = new ProcessArchiveJob($jobs, $client);
        self::assertTrue($jobs->enqueue($url));
        self::assertTrue($worker->runOne());
        self::assertFalse($worker->runOne());
        self::assertSame(1, $client->calls);
        self::assertSame('unconfirmed', $db->query('SELECT state FROM collection_archive_jobs')->fetchColumn());
    }

    public function testDispatchStatusIsReadSeparatelyFromLocalNomination(): void
    {
        $dir = sys_get_temp_dir() . '/hazuri-archive-' . bin2hex(random_bytes(12));
        mkdir($dir, 0700);
        $id = new CollectionId(str_repeat('a', 32));
        $config = new \App\Config\AppConfig($dir);
        $collection = $config->collectionDir($id);
        $url = new Url('https://example.org/document');
        try {
            $store = new \App\Infrastructure\Persistence\SqliteUrlStore($dir, config: $config);
            self::assertTrue($store->storeForCollection($id, $url));
            $search = new \App\Infrastructure\Persistence\Sqlite\Query\SearchUris($config);
            $context = new \App\Domain\Model\CollectionContext($id);
            self::assertSame(['pending' => false, 'eligible' => true], $search->pageForCollection($context, '', 1, true)[0]['archive']);
            $jobs = $store->archiveJobs($id);
            self::assertNotNull($jobs);
            self::assertTrue($jobs->enqueue($url));
            self::assertSame(['pending' => false, 'eligible' => true, 'dispatch' => ['state' => 'queued', 'capturedAt' => null]], $search->pageForCollection($context, '', 1, true)[0]['archive']);
            self::assertSame([$url->value()], $search->pageForCollection($context, '', 1));
            $job = $jobs->claim();
            self::assertNotNull($job);
            $jobs->finish($job['id'], '20261225000000');
            self::assertSame(['state' => 'captured', 'capturedAt' => '20261225000000'], $search->pageForCollection($context, '', 1, true)[0]['archive']['dispatch']);
        } finally {
            unset($jobs, $store);
            foreach (glob($collection . '/*') ?: [] as $file) {
                unlink($file);
            }
            if (is_dir($collection)) {
                rmdir($collection);
            }
            rmdir($dir);
        }
    }

    private function fixture(): array
    {
        $db = new PDO('sqlite::memory:');
        (new SqliteSchemaInitializer())->initializeCollection($db);
        $id = new CollectionId(str_repeat('a', 32));
        $url = new Url('https://example.org/document');
        $parts = (new \App\Infrastructure\Persistence\UrlProcessor())->parse($url->value());
        (new \App\Infrastructure\Persistence\Sqlite\Command\InsertUri($db))->executeForCollection($id->value, $url, $parts);
        return [$db, $id, $url];
    }
}
