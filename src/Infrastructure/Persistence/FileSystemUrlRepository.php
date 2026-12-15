<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Config\AppConfig;
use App\Domain\Model\{ApiToken, Url, Username};
use App\Domain\Port\{DuplicateUrl, UrlRepository};
use Psr\Log\LoggerInterface;
use RuntimeException;

final class FileSystemUrlRepository implements UrlRepository
{
    private readonly AppConfig $config;

    public function __construct(string $baseDir, private readonly ?LoggerInterface $logger = null, ?AppConfig $config = null, private readonly bool $requireAccount = false)
    {
        $this->config = $config ?? new AppConfig($baseDir);
        $this->ensureDirectory($this->config->storageDir());
    }

    private function ensureDirectory(string $dir): void
    {
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
            throw new RuntimeException('Inbox directory unavailable');
        }
    }

    private function directory(Username $user, ApiToken $token): string
    {
        $name = $this->config->urlsSubdir();
        $dir = $this->config->userDir($user->hash(), $token->hash());
        $inbox = $dir . DIRECTORY_SEPARATOR . $name;
        if ($name === '.' || $name === '..' || strpbrk($name, '/\\') !== false || is_link($dir) || is_link($inbox)) {
            throw new RuntimeException('Invalid inbox path');
        }
        return $inbox;
    }

    #[\Override]
    public function exists(Username $user, ApiToken $token, Url $url): bool
    {
        $path = $this->directory($user, $token) . DIRECTORY_SEPARATOR . $url->hash();
        if (file_exists($path . '.invalid') || is_link($path . '.invalid')) {
            throw new RuntimeException('Inbox entry needs review');
        }
        foreach (['', '.processing', '.done'] as $suffix) {
            if (is_link($path . $suffix)) {
                throw new RuntimeException('Invalid inbox entry');
            }
            if (is_file($path . $suffix)) {
                return true;
            }
        }
        return false;
    }

    /** @return \App\Shared\Result\Result<Url, DuplicateUrl> */
    #[\Override]
    public function save(Username $user, ApiToken $token, Url $url): \App\Shared\Result\Result
    {
        $dir = $this->directory($user, $token);
        if ($this->requireAccount) {
            // Never recreate a revoked account through recursive mkdir.
            if (!is_dir(dirname($dir)) || (!is_dir($dir) && !@mkdir($dir, 0700, false) && !is_dir($dir))) {
                throw new RuntimeException('Account unavailable');
            }
        } else {
            $this->ensureDirectory($dir);
        }
        // Sibling of the inbox: a partial write can never reach the collector.
        $root = dirname($dir) . DIRECTORY_SEPARATOR;
        $lockPath = $root . '.inbox.lock';
        if (is_link($lockPath) || !($lock = @fopen($lockPath, 'c'))) {
            throw new RuntimeException('Cannot open inbox lock');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock inbox');
            }
            clearstatcache();
            if ($this->exists($user, $token, $url)) {
                return \App\Shared\Result\Result::failure(DuplicateUrl::AlreadyExists);
            }
            $this->publish($root, $dir . DIRECTORY_SEPARATOR . $url->hash(), $url->value());
        } finally {
            fclose($lock);
        }
        // Publishing has already succeeded. Logging must not turn a 201 into a 500.
        try {
            $this->logger?->info('URI stored');
        } catch (\Throwable) {
            // No retry: the file is already visible to the importer.
        }
        return \App\Shared\Result\Result::success($url);
    }

    private function publish(string $root, string $target, string $value): void
    {
        $temp = $root . '.pending-' . bin2hex(random_bytes(16));
        $file = @fopen($temp, 'xb');
        if (!$file) {
            throw new RuntimeException('Cannot create pending entry');
        }
        try {
            try {
                if (fwrite($file, $value) !== strlen($value) || !fflush($file) || !fsync($file)) {
                    throw new RuntimeException('Incomplete inbox write');
                }
            } finally {
                fclose($file);
            }
            if (stat($temp)['dev'] !== stat(dirname($target))['dev'] || !rename($temp, $target)) {
                throw new RuntimeException('Cannot publish inbox entry');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }
}
