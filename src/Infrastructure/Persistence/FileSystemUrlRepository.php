<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\CollectionInboxPayload;
use App\Config\AppConfig;
use App\Domain\Model\{ApiToken, BookmarkTitle, CollectionContext, Url, Username};
use App\Domain\Port\{CollectionInbox, DuplicateUrl, UrlRepository};
use Psr\Log\LoggerInterface;
use RuntimeException;

final class FileSystemUrlRepository implements UrlRepository, CollectionInbox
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
        return $this->inbox($this->config->userDir($user->hash(), $token->hash()));
    }

    private function inbox(string $dir): string
    {
        $name = $this->config->urlsSubdir();
        $inbox = $dir . DIRECTORY_SEPARATOR . $name;
        if ($name === '.' || $name === '..' || strpbrk($name, '/\\') !== false || is_link($dir) || is_link($inbox)) {
            throw new RuntimeException('Invalid inbox path');
        }
        return $inbox;
    }

    #[\Override]
    public function exists(Username $user, ApiToken $token, Url $url): bool
    {
        return $this->existsIn($this->directory($user, $token), $url);
    }

    private function existsIn(string $dir, Url $url): bool
    {
        $path = $dir . DIRECTORY_SEPARATOR . $url->hash();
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
        return $this->saveIn($this->directory($user, $token), $url, $this->requireAccount);
    }

    #[\Override]
    public function saveForCollection(CollectionContext $context, Url $url, ?BookmarkTitle $title = null): \App\Shared\Result\Result
    {
        return $this->saveIn($this->inbox($this->config->collectionDir($context->collectionId)), $url, true, $title);
    }

    private function saveIn(string $dir, Url $url, bool $requireAccount, ?BookmarkTitle $title = null): \App\Shared\Result\Result
    {
        if ($requireAccount) {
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
            if ($this->existsIn($dir, $url)) {
                return \App\Shared\Result\Result::failure(DuplicateUrl::AlreadyExists);
            }
            $this->publish($root, $dir . DIRECTORY_SEPARATOR . $url->hash(), CollectionInboxPayload::encode($url, $title));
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
