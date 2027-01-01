<?php
declare(strict_types=1);

namespace App\Application;

use App\Domain\Model\Url;
use App\Domain\Port\CollectionUrlStore;
use App\Domain\Port\UrlStore;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** Single writer: the CLI holds .import.lock throughout the scan. */
final readonly class ImportUrlsService
{
    private LoggerInterface $logger;
    private UrlFileCollector $collector;

    public function __construct(
        string $baseDir,
        private UrlStore $store,
        ?LoggerInterface $logger = null,
        ?UrlFileCollector $collector = null,
        private ?CollectionUrlStore $collectionStore = null,
    )
    {
        $this->logger = $logger ?? new NullLogger();
        $this->collector = $collector ?? new UrlFileCollector($baseDir, $this->logger);
    }

    public function import(int $budgetSeconds = 20): ImportStats
    {
        if ($budgetSeconds < 1) {
            throw new InvalidArgumentException('Positive import budget required');
        }
        $stats = new ImportStats();
        $max = (int) ini_get('max_execution_time');
        $started = microtime(true);
        $deadline = $started + (float) min($budgetSeconds, $max > 0 ? max($max / 2, $max - 2) : INF);
        foreach ($this->collector->scan($deadline) as $file) {
            if (microtime(true) >= $deadline) {
                $stats->markMaxExecutionTime();
                break;
            }
            $this->importFile($file, $stats);
        }
        if ($this->collector->expired()) {
            $stats->markMaxExecutionTime();
        }
        for ($i = 0; $i < $this->collector->users(); ++$i) {
            $stats->incUsers();
        }
        $this->logger->info('Import finished', ['stats' => $stats->toArray(), 'duration' => round(microtime(true) - $started, 3)]);
        return $stats;
    }

    private function importFile(UrlFile|CollectionUrlFile $file, ImportStats $stats): void
    {
        $entry = new InboxEntryFile($file->path());
        $limit = $file instanceof CollectionUrlFile ? CollectionInboxPayload::MAX_BYTES : 2048;
        try {
            $entry->claim();
            $raw = $entry->read($limit);
        } catch (\RuntimeException $error) {
            $stats->incFailed();
            $this->logger->warning($error->getMessage());
            return;
        }
        try {
            [$url, $title] = $this->decodeEntry($file, $raw, $limit);
        } catch (InvalidArgumentException) {
            $stats->incFailed();
            $this->logger->warning($entry->quarantine() ? 'Quarantined invalid entry' : 'Cannot quarantine entry');
            return;
        }
        try {
            $inserted = $file instanceof CollectionUrlFile
                ? ($this->collectionStore ?? throw new \LogicException('Collection store not configured'))->storeForCollection($file->collectionId, $url, $title)
                : $this->store->storeByHash($file->userHash(), $file->tokenHash(), $url);
        } catch (\Throwable) {
            $stats->incFailed();
            $this->logger->error('Cannot store URI; pending retry');
            return;
        }
        $inserted ? $stats->incImported() : $stats->incSkipped();
        if (!$entry->complete()) {
            $stats->incFailed();
            $this->logger->warning('Cannot mark imported entry as done');
        }
    }

    /** @return array{Url, ?\App\Domain\Model\BookmarkTitle} */
    private function decodeEntry(UrlFile|CollectionUrlFile $file, string $raw, int $limit): array
    {
        if (strlen($raw) > $limit) {
            throw new InvalidArgumentException('Inbox entry exceeds size limit');
        }
        [$url, $title] = $file instanceof CollectionUrlFile ? CollectionInboxPayload::decode($raw) : [new Url($raw), null];
        if (!hash_equals(basename($file->path()), $url->hash())) {
            throw new InvalidArgumentException('Invalid inbox entry');
        }
        return [$url, $title];
    }
}
