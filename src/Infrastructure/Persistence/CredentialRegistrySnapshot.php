<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Domain\Model\CollectionId;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use SensitiveParameter;
use stdClass;

/** Internal schema shared by the reader and administrative writer. */
final class CredentialRegistrySnapshot
{
    public const MAX_BYTES = 1_048_576;

    /** @phpstan-assert-if-true =string $value */
    public static function isHash(#[SensitiveParameter] mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }

    /** @return list<array{usernameHash: string, tokenHash: string, collectionId: string, active: bool}> */
    public static function decode(#[SensitiveParameter] string $json): array
    {
        try {
            $snapshot = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid credential registry');
        }
        if (!$snapshot instanceof stdClass || count(get_object_vars($snapshot)) !== 2
            || ($snapshot->version ?? null) !== 1 || !is_array($snapshot->bindings ?? null)) {
            throw new RuntimeException('Invalid credential registry');
        }

        $bindings = [];
        $seen = [];
        $owners = [];
        foreach ($snapshot->bindings as $entry) {
            $binding = self::decodeBinding($entry);
            $key = $binding['usernameHash'] . ':' . $binding['tokenHash'];
            $id = $binding['collectionId'];
            if (isset($seen[$key]) || (isset($owners[$id]) && $owners[$id] !== $binding['usernameHash'])) {
                throw new RuntimeException('Conflicting credential registry bindings');
            }
            $seen[$key] = true;
            $owners[$id] = $binding['usernameHash'];
            $bindings[] = $binding;
        }
        return $bindings;
    }

    /** @return array{usernameHash: string, tokenHash: string, collectionId: string, active: bool} */
    private static function decodeBinding(#[SensitiveParameter] mixed $entry): array
    {
        if (!$entry instanceof stdClass || count(get_object_vars($entry)) !== 4) {
            throw new RuntimeException('Invalid credential registry');
        }

        $usernameHash = $entry->usernameHash ?? null;
        $tokenHash = $entry->tokenHash ?? null;
        $collectionId = $entry->collectionId ?? null;
        $active = $entry->active ?? null;
        if (!self::isHash($usernameHash) || !self::isHash($tokenHash)
            || !is_string($collectionId) || !is_bool($active)) {
            throw new RuntimeException('Invalid credential registry');
        }

        try {
            $id = new CollectionId($collectionId);
        } catch (InvalidArgumentException) {
            throw new RuntimeException('Invalid credential registry');
        }

        return [
            'usernameHash' => $usernameHash,
            'tokenHash' => $tokenHash,
            'collectionId' => $id->value,
            'active' => $active,
        ];
    }

    public static function encode(#[SensitiveParameter] array $bindings): string
    {
        $json = json_encode(['version' => 1, 'bindings' => $bindings]);
        if ($json === false || strlen($json) > self::MAX_BYTES) {
            throw new RuntimeException('Credential registry unencodable or too large');
        }
        self::decode($json);
        return $json;
    }
}
