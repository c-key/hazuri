<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Persistence;

use App\Infrastructure\Persistence\FileCollectionCredentialLookup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FileCollectionCredentialLookupTest extends TestCase
{
    private string $dir;
    private string $path;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/hazuri-registry-' . bin2hex(random_bytes(12));
        mkdir($this->dir, 0700);
        $this->path = $this->dir . '/registry.json';
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private static function binding(string $user = 'alice', string $token = 'old', bool $active = true): array
    {
        return [
            'usernameHash' => hash('sha256', $user),
            'tokenHash' => hash('sha256', $token),
            'collectionId' => str_repeat('a', 32),
            'active' => $active,
        ];
    }

    private function publish(string $json): void
    {
        $tmp = $this->path . '.new';
        file_put_contents($tmp, $json);
        chmod($tmp, 0600);
        rename($tmp, $this->path);
    }

    public function testRereadsAtomicallyReplacedRegistryAndHonoursRevocation(): void
    {
        $old = self::binding();
        $next = self::binding(token: 'next');
        $lookup = new FileCollectionCredentialLookup($this->path);
        $this->publish(json_encode(['version' => 1, 'bindings' => [$old, $next]], JSON_THROW_ON_ERROR));
        self::assertSame($old['collectionId'], $lookup->findActiveCollection($old['usernameHash'], $old['tokenHash'])?->value);
        self::assertSame($old['collectionId'], $lookup->findActiveCollection($next['usernameHash'], $next['tokenHash'])?->value);
        self::assertNull($lookup->findActiveCollection(hash('sha256', 'bob'), $next['tokenHash']));

        $old['active'] = false;
        $this->publish(json_encode(['version' => 1, 'bindings' => [$old, $next]], JSON_THROW_ON_ERROR));
        self::assertNull($lookup->findActiveCollection($old['usernameHash'], $old['tokenHash']));
        self::assertSame($next['collectionId'], $lookup->findActiveCollection($next['usernameHash'], $next['tokenHash'])?->value);
    }

    public static function invalidRegistries(): iterable
    {
        $entry = self::binding();
        yield 'duplicate binding' => [json_encode(['version' => 1, 'bindings' => [$entry, $entry]])];
        yield 'conflicting owner' => [json_encode(['version' => 1, 'bindings' => [$entry, self::binding(user: 'bob')]])];
        yield 'invalid entry after match' => [json_encode(['version' => 1, 'bindings' => [$entry, ['active' => true]]])];
        $next = self::binding(token: 'next');
        foreach ([
            'non-object entry' => array_values($next),
            'non-string collection ID' => array_replace($next, ['collectionId' => 123]),
            'invalid collection ID format' => array_replace($next, ['collectionId' => str_repeat('g', 32)]),
            'non-boolean status' => array_replace($next, ['active' => 'true']),
            'unexpected field' => $next + ['unexpected' => true],
        ] as $case => $invalid) {
            yield $case . ' after match' => [json_encode(['version' => 1, 'bindings' => [$entry, $invalid]], JSON_THROW_ON_ERROR)];
        }
        yield 'unknown version' => ['{"version":2,"bindings":[]}'];
        yield 'invalid JSON' => ['{'];
        yield 'too large' => [str_repeat(' ', 1_048_577)];
    }

    #[DataProvider('invalidRegistries')]
    public function testRejectsInvalidSnapshotEvenIfItContainsAMatchingBinding(string $json): void
    {
        $this->publish($json);
        $this->expectException(RuntimeException::class);
        (new FileCollectionCredentialLookup($this->path))->findActiveCollection(hash('sha256', 'alice'), hash('sha256', 'old'));
    }

    public function testMalformedHashesAreRejectedWithoutOpeningTheRegistry(): void
    {
        $lookup = new FileCollectionCredentialLookup($this->path);
        self::assertNull($lookup->findActiveCollection('alice', hash('sha256', 'old')));
        self::assertNull($lookup->findActiveCollection(hash('sha256', 'alice'), 'old'));
    }

    public function testMissingRegistryIsAnOperationalFailure(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Credential registry unavailable');
        (new FileCollectionCredentialLookup($this->path))->findActiveCollection(hash('sha256', 'alice'), hash('sha256', 'old'));
    }

    public function testRejectsNonPrivateFile(): void
    {
        $this->publish('{"version":1,"bindings":[]}');
        chmod($this->path, 0644);
        $this->expectExceptionMessage('Credential registry unavailable');
        (new FileCollectionCredentialLookup($this->path))->findActiveCollection(hash('sha256', 'alice'), hash('sha256', 'old'));
    }

    public function testRejectsLinkedFileEvenWhenTargetIsPrivate(): void
    {
        $this->publish('{"version":1,"bindings":[]}');
        rename($this->path, $this->dir . '/target.json');
        symlink($this->dir . '/target.json', $this->path);
        $this->expectExceptionMessage('Credential registry unavailable');
        (new FileCollectionCredentialLookup($this->path))->findActiveCollection(hash('sha256', 'alice'), hash('sha256', 'old'));
    }
}
