<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use InvalidArgumentException;
use RuntimeException;

/** The registry and its parent directories must be under trusted local control. */
final readonly class CredentialRegistryFile
{
    public function __construct(public string $path)
    {
        if (!str_starts_with($path, '/') || str_contains($path, "\0")) {
            throw new InvalidArgumentException('Credential registry requires an absolute file path');
        }
    }

    public function read(): array
    {
        clearstatcache(true, $this->path);
        $before = @lstat($this->path);
        if (!self::isPrivateRegularFile($before)) {
            throw new RuntimeException('Credential registry unavailable');
        }
        $file = @fopen($this->path, 'rb');
        if ($file === false) {
            throw new RuntimeException('Credential registry unavailable');
        }
        try {
            if (!self::isSamePrivateFile($before, fstat($file))) {
                throw new RuntimeException('Credential registry unavailable');
            }
            $contents = @stream_get_contents($file, CredentialRegistrySnapshot::MAX_BYTES + 1);
            if ($contents === false || strlen($contents) > CredentialRegistrySnapshot::MAX_BYTES) {
                throw new RuntimeException('Credential registry unreadable or too large');
            }
            return CredentialRegistrySnapshot::decode($contents);
        } finally {
            fclose($file);
        }
    }

    public static function isPrivateRegularFile(array|false $stat): bool
    {
        return $stat !== false && ($stat['mode'] & 0170077) === 0100000;
    }

    public static function isSamePrivateFile(array|false $before, array|false $opened): bool
    {
        return self::isPrivateRegularFile($before) && self::isPrivateRegularFile($opened)
            && $before['dev'] === $opened['dev'] && $before['ino'] === $opened['ino'];
    }
}
