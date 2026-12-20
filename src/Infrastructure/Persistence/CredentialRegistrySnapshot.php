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
            if (!$entry instanceof stdClass || count(get_object_vars($entry)) !== 4
                || !self::isHash($entry->usernameHash ?? null) || !self::isHash($entry->tokenHash ?? null)
                || !is_string($entry->collectionId ?? null) || !is_bool($entry->active ?? null)) {
                throw new RuntimeException('Invalid credential registry');
            }
            try {
                $id = new CollectionId($entry->collectionId);
            } catch (InvalidArgumentException) {
                throw new RuntimeException('Invalid credential registry');
            }
            $key = $entry->usernameHash . ':' . $entry->tokenHash;
            if (isset($seen[$key]) || (isset($owners[$id->value]) && $owners[$id->value] !== $entry->usernameHash)) {
                throw new RuntimeException('Conflicting credential registry bindings');
            }
            $seen[$key] = true;
            $owners[$id->value] = $entry->usernameHash;
            $bindings[] = [
                'usernameHash' => $entry->usernameHash,
                'tokenHash' => $entry->tokenHash,
                'collectionId' => $id->value,
                'active' => $entry->active,
            ];
        }
        return $bindings;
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
