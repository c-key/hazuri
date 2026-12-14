<?php
declare(strict_types=1);

namespace App\Application;

use App\Config\AppConfig;
use Psr\Log\LoggerInterface;
use Traversable;

/** Lazy inbox scan. Recovery requires the exclusive CLI import lock.
 * @implements \IteratorAggregate<int, UrlFile>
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

    public function getIterator(): Traversable
    {
        return $this->scan(INF);
    }

    /** @return \Generator<int, UrlFile> */
    public function scan(float $deadline): \Generator
    {
        $this->users = 0;
        $this->expired = false;
        $base = $this->config->storageDir();
        if (is_link($base) || !is_dir($base)) {
            return;
        }
        foreach ($this->names($base, $deadline) as $entry) {
            if (!preg_match('/^([a-f0-9]{64})_([a-f0-9]{64})$/D', $entry, $matches) || !is_dir($base . '/' . $entry)) {
                continue;
            }
            ++$this->users;
            $dir = $this->config->urlsDir($matches[1], $matches[2]);
            if (is_link($dir) || !is_dir($dir)) {
                continue;
            }
            foreach ($this->names($dir, $deadline) as $file) {
                if (str_starts_with($file, '.') || str_ends_with($file, self::EXT_DONE) || str_ends_with($file, self::EXT_INVALID)) {
                    continue;
                }
                $path = $dir . '/' . $file;
                if (!is_file($path)) {
                    continue;
                }
                if (str_ends_with($file, self::EXT_PROCESSING)) {
                    $original = substr($path, 0, -strlen(self::EXT_PROCESSING));
                    $mtime = filemtime($path);
                    if ($mtime !== false && time() - $mtime >= self::RETRY_SECONDS && !file_exists($original) && !is_link($original)) {
                        if (!@rename($path, $original)) {
                            $this->logger?->warning('Cannot recover processing file');
                        }
                    }
                    continue;
                }
                yield new UrlFile($matches[1], $matches[2], $path);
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
