<?php
declare(strict_types=1);

namespace App\Application;

/** Inbox entries are regular files published by rename inside private storage. */
final readonly class InboxEntryFile
{
    private string $processing;

    public function __construct(private string $path)
    {
        $this->processing = $path . UrlFileCollector::EXT_PROCESSING;
    }

    public function claim(): void
    {
        foreach ([$this->processing, $this->path . UrlFileCollector::EXT_DONE, $this->path . UrlFileCollector::EXT_INVALID] as $target) {
            if (is_link($target) || file_exists($target)) {
                throw new \RuntimeException('Conflicting inbox states');
            }
        }
        if (self::modificationTime($this->path) === null || !@rename($this->path, $this->processing)) {
            throw new \RuntimeException('Cannot claim inbox entry');
        }
    }

    public function read(int $limit): string
    {
        // Retry age starts at claim time, not when the URI was submitted.
        if (self::modificationTime($this->processing) === null
            || !@touch($this->processing)
            || ($raw = @file_get_contents($this->processing, false, null, 0, $limit + 1)) === false
        ) {
            throw new \RuntimeException('Cannot read inbox entry');
        }
        return $raw;
    }

    public function quarantine(): bool
    {
        return @rename($this->processing, $this->path . UrlFileCollector::EXT_INVALID);
    }

    public function complete(): bool
    {
        return @rename($this->processing, $this->path . UrlFileCollector::EXT_DONE);
    }

    public static function modificationTime(string $path): ?int
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
            return null;
        }
        return $stat['mtime'];
    }
}
