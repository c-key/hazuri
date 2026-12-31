<?php
declare(strict_types=1);

namespace Tests;

use App\Application\ProcessArchiveJob;
use App\Domain\Model\{CollectionId, Url};
use App\Domain\Port\BookmarkArchiveClient;
use App\Infrastructure\Persistence\Sqlite\{ArchiveJobs, ArchiveThrottle};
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
            public function latestCapture(string $url): ?string { return null; }
            public function capture(string $url): ?string
            {
                $this->calls[] = $url;
                return '20261225000000';
            }
        };
        $worker = new ProcessArchiveJob($jobs, $client, new ArchiveThrottle($db));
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
            public function latestCapture(string $url): ?string { return null; }
            public function capture(string $url): ?string
            {
                ++$this->calls;
                throw new \RuntimeException('Request timed out');
            }
        };
        $worker = new ProcessArchiveJob($jobs, $client, new ArchiveThrottle($db));
        self::assertTrue($jobs->enqueue($url));
        $db->exec("UPDATE uris SET original_uri = 'https://example.org/changed' WHERE url_id = 1");
        self::assertTrue($worker->runOne());
        self::assertSame(0, $client->calls);
        self::assertSame('blocked', $db->query('SELECT state FROM collection_archive_jobs')->fetchColumn());

        [$db, $id, $url] = $this->fixture();
        $jobs = new ArchiveJobs($db, $id);
        $worker = new ProcessArchiveJob($jobs, $client, new ArchiveThrottle($db));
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

    #[\PHPUnit\Framework\Attributes\DataProvider('snapshotLookupResults')]
    public function testReusesFreshSnapshotOrStoresOnlyTheSubmissionResult(
        ?string $latest, bool $lookupFails, ?string $submission, int $captures, ?string $stored,
    ): void {
        [$db, $id, $url] = $this->fixture();
        $jobs = new ArchiveJobs($db, $id);
        $client = new class($latest, $lookupFails, $submission) implements BookmarkArchiveClient {
            public array $lookups = [];
            public array $captures = [];
            public function __construct(private ?string $latest, private bool $lookupFails, private ?string $submission) {}
            public function latestCapture(string $url): ?string
            {
                $this->lookups[] = $url;
                if ($this->lookupFails) {
                    throw new \RuntimeException('Lookup not available');
                }
                return $this->latest;
            }
            public function capture(string $url): ?string
            {
                $this->captures[] = $url;
                return $this->submission;
            }
        };
        self::assertTrue($jobs->enqueue($url));
        $worker = new ProcessArchiveJob($jobs, $client, new ArchiveThrottle($db));
        $now = new \DateTimeImmutable('2026-12-25T01:00:00+01:00');
        self::assertTrue($worker->runOne($now));
        self::assertFalse($worker->runOne($now));
        self::assertSame([$url->value()], $client->lookups);
        self::assertSame(array_fill(0, $captures, $url->value()), $client->captures);
        self::assertSame(
            ['state' => $stored === null ? 'unconfirmed' : 'captured', 'captured_at' => $stored],
            $db->query('SELECT state,captured_at FROM collection_archive_jobs')->fetch(PDO::FETCH_ASSOC),
        );
    }

    public static function snapshotLookupResults(): iterable
    {
        $new = '20261225000005';
        yield 'fresh' => ['20261224000000', false, null, 0, '20261224000000'];
        yield 'exactly 30 days' => ['20261125000000', false, null, 0, '20261125000000'];
        yield 'one second too old' => ['20261124235959', false, $new, 1, $new];
        yield 'no snapshot' => [null, false, $new, 1, $new];
        yield 'old snapshot is not submission confirmation' => ['20261001000000', false, null, 1, null];
        yield 'lookup unavailable' => [null, true, $new, 0, null];
        yield 'lookup impossible date' => ['20261131000000', false, $new, 0, null];
        yield 'lookup future date' => ['20261225000001', false, $new, 0, null];
        yield 'invalid submission date' => [null, false, '20260230000000', 1, null];
    }

    public function testRateLimitPausesAllWorkersWithoutReplayingCapture(): void
    {
        [$db, $id, $url] = $this->fixture();
        $jobs = new ArchiveJobs($db, $id);
        $secondUrl = new Url('https://example.org/second');
        $parts = (new \App\Infrastructure\Persistence\UrlProcessor())->parse($secondUrl->value());
        (new \App\Infrastructure\Persistence\Sqlite\Command\InsertUri($db))->executeForCollection($id->value, $secondUrl, $parts);
        $client = new class implements BookmarkArchiveClient {
            public int $lookups = 0;
            public array $captures = [];
            public function latestCapture(string $url): ?string
            {
                if (++$this->lookups === 1) {
                    throw new \App\Domain\Port\ArchiveRateLimited('600');
                }
                return null;
            }
            public function capture(string $url): ?string
            {
                $this->captures[] = $url;
                throw new \App\Domain\Port\ArchiveRateLimited('Fri, 25 Dec 2026 00:25:00 GMT');
            }
        };
        $first = new ProcessArchiveJob($jobs, $client, new ArchiveThrottle($db));
        $second = new ProcessArchiveJob($jobs, $client, new ArchiveThrottle($db));
        self::assertTrue($jobs->enqueue($url));
        self::assertTrue($jobs->enqueue($secondUrl));
        $now = new \DateTimeImmutable('2026-12-25T00:00:00Z');
        self::assertFalse($first->runOne($now));
        self::assertFalse($second->runOne($now->modify('+599 seconds')));
        self::assertSame(1, $client->lookups);
        self::assertSame([], $client->captures);
        self::assertTrue($second->runOne($now->modify('+600 seconds')));
        self::assertSame([$url->value()], $client->captures);
        self::assertFalse($first->runOne($now->modify('+1499 seconds')));
        self::assertSame(['unconfirmed', 'queued'], $db->query('SELECT state FROM collection_archive_jobs ORDER BY url_id')->fetchAll(PDO::FETCH_COLUMN));
        self::assertTrue($first->runOne($now->modify('+1500 seconds')));
        self::assertSame([$url->value(), $secondUrl->value()], $client->captures);
    }

    public function testJobIsDeferredIfAnotherWorkerReservesCaptureDuringLookup(): void
    {
        [$db, $id, $url] = $this->fixture();
        $jobs = new ArchiveJobs($db, $id);
        $otherThrottle = new ArchiveThrottle($db);
        $now = new \DateTimeImmutable('2026-12-25T00:00:00Z');
        $client = $this->createMock(BookmarkArchiveClient::class);
        $client->expects(self::once())->method('latestCapture')->with($url->value())
            ->willReturnCallback(static function () use ($otherThrottle, $now): ?string {
                self::assertTrue($otherThrottle->reserveCapture($now->getTimestamp()));
                return null;
            });
        $client->expects(self::never())->method('capture');

        self::assertTrue($jobs->enqueue($url));
        $worker = new ProcessArchiveJob($jobs, $client, new ArchiveThrottle($db));
        self::assertFalse($worker->runOne($now));
        self::assertSame('queued', $db->query('SELECT state FROM collection_archive_jobs')->fetchColumn());
    }

    public function testSharedCaptureReservationsAreSpacedAndPauseCannotBeShortened(): void
    {
        $db = new PDO('sqlite::memory:');
        $first = new ArchiveThrottle($db);
        $second = new ArchiveThrottle($db);
        self::assertTrue($first->reserveCapture(1000));
        self::assertFalse($second->reserveCapture(1059));
        self::assertTrue($second->reserveCapture(1060));
        $first->pauseUntil(1800);
        $second->pauseUntil(1600);
        self::assertFalse($second->reserveCapture(1799));
        self::assertTrue($second->reserveCapture(1800));
        self::assertSame(1300, (new \App\Domain\Port\ArchiveRateLimited('invalid'))->retryAt(1000));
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
