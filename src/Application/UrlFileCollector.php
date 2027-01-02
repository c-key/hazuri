<?php
declare(strict_types=1);

namespace App\Application;

use App\Config\AppConfig;
use App\Domain\Model\CollectionId;
use Psr\Log\LoggerInterface;
use Traversable;

/** Lazy inbox scan. Recovery requires the exclusive CLI import lock.
 * @implements \IteratorAggregate<int, UrlFile|CollectionUrlFile>
 */
final class UrlFileCollector implements \IteratorAggregate
{
    public const EXT_PROCESSING = '.processing';
    public const EXT_DONE = '.done';
    public const EXT_INVALID = '.invalid';
    private const RETRY_SECONDS = 60;
    private AppConfig $config;
    private int $users = 0;
    private bool $expired = false;

    public function __construct(string $baseDir, private readonly ?LoggerInterface $logger = null, ?AppConfig $config = null)
    {
        $this->config = $config ?? new AppConfig($baseDir);
    }

    public function users(): int { return $this->users; }
    public function expired(): bool { return $this->expired; }

    #[\Override]
    public function getIterator(): Traversable
    {
        return $this->scan(INF);
    }

    /** @return \Generator<int, UrlFile|CollectionUrlFile> */
    public function scan(float $deadline): \Generator
    {
        $this->users = 0;
        $this->expired = false;
        $base = $this->config->storageDir();
        if (!self::isLocalDirectory($base)) {
            return;
        }
        // Rotate the starting collection between locked CLI runs, even if a
        // single large inbox consumes the entire time budget. No open handles
        // per user and no list of URI files in memory.
        $collectionMode = $this->config->collectionRegistryPath !== null;
        $cursor = $base . ($collectionMode ? '/.collection-import-cursor' : '/.import-cursor');
        $pattern = $collectionMode ? '/\Acollection-([a-f0-9]{32})\z/' : '/\A([a-f0-9]{64})_([a-f0-9]{64})\z/';
        $last = $this->readCursor($cursor, $pattern);
        $saveCursor = is_finite($deadline);
        foreach ($this->rotatedNames($base, $deadline, $last, $pattern) as $entry) {
            if (!preg_match($pattern, $entry, $matches) || !self::isLocalDirectory($base . '/' . $entry)) {
                continue;
            }
            if ($saveCursor) {
                $saveCursor = false;
                $this->persistCursor($cursor, $entry);
            }
            ++$this->users;
            foreach ($this->inboxFiles($matches, $collectionMode, $deadline) as $file) {
                yield $file;
            }
        }
    }

    private static function isLocalDirectory(string $path): bool
    {
        return !is_link($path) && is_dir($path);
    }

    private function readCursor(string $cursor, string $pattern): string
    {
        if (is_link($cursor) || !is_file($cursor)) {
            return '';
        }
        // Read one byte beyond the longest valid name to reject trailing data.
        $last = @file_get_contents($cursor, false, null, 0, 130);
        return $last !== false && preg_match($pattern, $last) === 1 ? $last : '';
    }

    /**
     * @param array<array-key, string> $matches
     * @return \Generator<int, UrlFile|CollectionUrlFile>
     */
    private function inboxFiles(array $matches, bool $collectionMode, float $deadline): \Generator
    {
        $id = $collectionMode ? new CollectionId($matches[1]) : null;
        $dir = $id === null
            ? $this->config->urlsDir($matches[1], $matches[2])
            : $this->config->collectionDir($id) . '/' . $this->config->urlsSubdir();
        if (!self::isLocalDirectory($dir)) {
            return;
        }
        foreach ($this->pendingPaths($dir, $deadline) as $path) {
            yield $id === null ? new UrlFile($matches[1], $matches[2], $path) : new CollectionUrlFile($id, $path);
        }
    }

    private function persistCursor(string $cursor, string $entry): void
    {
        $tmp = $cursor . '.' . bin2hex(random_bytes(8));
        if (@file_put_contents($tmp, $entry) !== strlen($entry) || !@rename($tmp, $cursor)) {
            @unlink($tmp);
            $this->logger?->warning('Cannot persist import rotation');
        }
    }

    /** @return \Generator<int, string> */
    private function pendingPaths(string $dir, float $deadline): \Generator
    {
        foreach ($this->names($dir, $deadline) as $file) {
            if (!preg_match('/^[a-f0-9]{64}(?:\.processing)?$/D', $file)) {
                continue;
            }
            $path = $dir . '/' . $file;
            $mtime = InboxEntryFile::modificationTime($path);
            if ($mtime === null) {
                continue;
            }
            if (str_ends_with($file, self::EXT_PROCESSING)) {
                $this->recoverStalePath($path, $mtime);
                continue;
            }
            yield $path;
        }
    }

    private function recoverStalePath(string $path, int $mtime): void
    {
        $original = substr($path, 0, -strlen(self::EXT_PROCESSING));
        if (time() - $mtime < self::RETRY_SECONDS || file_exists($original) || is_link($original)) {
            return;
        }
        if (!@rename($path, $original)) {
            $this->logger?->warning('Cannot recover processing file');
        }
    }

    private function rotatedNames(string $base, float $deadline, string $last, string $pattern): Traversable
    {
        // Stable key order independent of the filesystem's directory order.
        $entries = [];
        foreach ($this->names($base, $deadline) as $entry) {
            if (preg_match($pattern, $entry)) {
                $entries[] = $entry;
            }
        }
        sort($entries, SORT_STRING);
        foreach ([true, false] as $after) {
            foreach ($entries as $entry) {
                if (microtime(true) >= $deadline) {
                    $this->expired = true;
                    return;
                }
                if (($entry > $last) === $after) {
                    yield $entry;
                }
            }
        }
    }

    private function names(string $dir, float $deadline): Traversable
    {
        $handle = opendir($dir);
        if (!$handle) {
            throw new \RuntimeException('Cannot read storage directory');
        }
        try {
            while (($name = readdir($handle)) !== false) {
                if (microtime(true) >= $deadline) {
                    $this->expired = true;
                    break;
                }
                if ($name !== '.' && $name !== '..' && !is_link($dir . '/' . $name)) {
                    yield $name;
                }
            }
        } finally {
            closedir($handle);
        }
    }
}
