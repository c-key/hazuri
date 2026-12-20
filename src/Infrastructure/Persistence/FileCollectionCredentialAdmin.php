<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Model\ApiToken;
use App\Domain\Model\CollectionId;
use App\Domain\Model\Username;
use RuntimeException;
use SensitiveParameter;

/** Offline administration only. All writers must use the same persistent sidecar lock. */
final readonly class FileCollectionCredentialAdmin
{
    private CredentialRegistryFile $file;

    public function __construct(string $path)
    {
        $this->file = new CredentialRegistryFile($path);
    }

    public function initialize(): void
    {
        $this->withLock(function (): void {
            clearstatcache(true, $this->file->path);
            if (@lstat($this->file->path) !== false) {
                throw new RuntimeException('Credential registry already exists');
            }
            $this->publish([]);
        });
    }

    /** @return array{collectionId: CollectionId, tokenId: string, token: ApiToken} */
    public function issue(Username $user, ?CollectionId $collection = null): array
    {
        return $this->withLock(function () use ($user, $collection): array {
            $bindings = $this->file->read();
            $usernameHash = $user->hash();
            if ($collection === null) {
                $ids = array_column($bindings, 'collectionId');
                do {
                    $collection = CollectionId::generate();
                } while (in_array($collection->value, $ids, true));
            } else {
                $owned = false;
                foreach ($bindings as $entry) {
                    if ($entry['collectionId'] === $collection->value && $entry['usernameHash'] === $usernameHash) {
                        $owned = true;
                        break;
                    }
                }
                if (!$owned) {
                    throw new RuntimeException('Collection not found for username');
                }
            }

            $token = new ApiToken(bin2hex(random_bytes(32)));
            $tokenHash = $token->hash();
            $bindings[] = [
                'usernameHash' => $usernameHash,
                'tokenHash' => $tokenHash,
                'collectionId' => $collection->value,
                'active' => true,
            ];
            $this->publish($bindings);
            return ['collectionId' => $collection, 'tokenId' => self::tokenId($tokenHash), 'token' => $token];
        });
    }

    /** @return list<array{tokenId: string, active: bool}> */
    public function listTokens(Username $user, CollectionId $collection): array
    {
        $usernameHash = $user->hash();
        $tokens = [];
        foreach ($this->file->read() as $entry) {
            if ($entry['usernameHash'] === $usernameHash && $entry['collectionId'] === $collection->value) {
                $tokens[] = ['tokenId' => self::tokenId($entry['tokenHash']), 'active' => $entry['active']];
            }
        }
        return $tokens;
    }

    public function revoke(Username $user, CollectionId $collection, string $tokenId): void
    {
        if (!CredentialRegistrySnapshot::isHash($tokenId)) {
            throw new \InvalidArgumentException('Invalid token ID');
        }
        $this->withLock(function () use ($user, $collection, $tokenId): void {
            $bindings = $this->file->read();
            $usernameHash = $user->hash();
            foreach ($bindings as $i => $entry) {
                if ($entry['usernameHash'] === $usernameHash && $entry['collectionId'] === $collection->value
                    && self::tokenId($entry['tokenHash']) === $tokenId) {
                    if ($entry['active']) {
                        $bindings[$i]['active'] = false;
                        $this->publish($bindings);
                    }
                    return;
                }
            }
            throw new RuntimeException('Token not found for collection and username');
        });
    }

    private static function tokenId(#[SensitiveParameter] string $tokenHash): string
    {
        return hash('sha256', 'hazuri:registry-token-id:v1:' . $tokenHash);
    }

    private function withLock(callable $action): mixed
    {
        $dir = dirname($this->file->path);
        clearstatcache(true);
        $parent = @lstat($dir);
        if ($parent === false || ($parent['mode'] & 0170077) !== 0040000 || !is_readable($dir) || !is_writable($dir) || !is_executable($dir)) {
            throw new RuntimeException('Credential registry needs a private writable directory');
        }
        $path = $this->file->path . '.lock';
        $before = @lstat($path);
        if ($before !== false && !CredentialRegistryFile::isPrivateRegularFile($before)) {
            throw new RuntimeException('Credential registry lock unavailable');
        }
        $mask = umask(0077);
        try {
            $lock = @fopen($path, 'c+b');
            if ($lock === false) {
                throw new RuntimeException('Credential registry lock unavailable');
            }
            try {
                if (!CredentialRegistryFile::isPrivateRegularFile(fstat($lock)) || !@flock($lock, LOCK_EX)) {
                    throw new RuntimeException('Credential registry lock unavailable');
                }
                clearstatcache(true, $path);
                if (!CredentialRegistryFile::isSamePrivateFile(@lstat($path), fstat($lock))) {
                    throw new RuntimeException('Credential registry lock unavailable');
                }
                return $action();
            } finally {
                fclose($lock);
            }
        } finally {
            umask($mask);
        }
    }

    /** Called under the stable sidecar lock, with umask 0077. */
    private function publish(#[SensitiveParameter] array $bindings): void
    {
        $json = CredentialRegistrySnapshot::encode($bindings);
        $path = $this->file->path;
        $tmp = dirname($path) . '/.registry-' . bin2hex(random_bytes(16)) . '.tmp';
        $output = @fopen($tmp, 'xb');
        if ($output === false) {
            throw new RuntimeException('Cannot create credential registry snapshot');
        }
        $published = false;
        try {
            try {
                if (!CredentialRegistryFile::isPrivateRegularFile(fstat($output))
                    || @fwrite($output, $json) !== strlen($json) || !@fflush($output) || !@fsync($output)) {
                    throw new RuntimeException('Cannot write credential registry snapshot');
                }
            } finally {
                fclose($output);
            }
            $published = @rename($tmp, $path);
            if (!$published) {
                throw new RuntimeException('Cannot publish credential registry snapshot');
            }
        } finally {
            if (!$published) {
                @unlink($tmp);
            }
        }
    }
}
