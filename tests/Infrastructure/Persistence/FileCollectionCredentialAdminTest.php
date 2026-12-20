<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Persistence;

use App\Domain\Model\Username;
use App\Infrastructure\Persistence\FileCollectionCredentialAdmin;
use App\Infrastructure\Persistence\FileCollectionCredentialLookup;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FileCollectionCredentialAdminTest extends TestCase
{
    private string $dir;
    private string $path;
    private FileCollectionCredentialAdmin $admin;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/hazuri-admin-' . bin2hex(random_bytes(12));
        mkdir($this->dir, 0700);
        $this->path = $this->dir . '/registry.json';
        $this->admin = new FileCollectionCredentialAdmin($this->path);
    }

    protected function tearDown(): void
    {
        foreach (array_diff(scandir($this->dir), ['.', '..']) as $name) {
            unlink($this->dir . '/' . $name);
        }
        rmdir($this->dir);
    }

    public function testRotationKeepsCollectionAndNeverPersistsPlaintext(): void
    {
        $this->admin->initialize();
        $alice = new Username('alice');
        $old = $this->admin->issue($alice);
        $next = $this->admin->issue($alice, $old['collectionId']);
        $separate = $this->admin->issue($alice);
        $lookup = new FileCollectionCredentialLookup($this->path);
        self::assertNotSame($old['collectionId']->value, $separate['collectionId']->value);
        self::assertNotSame($old['tokenId'], $old['token']->hash());
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $next['token']->value());
        foreach ([$old, $next] as $entry) {
            self::assertSame($old['collectionId']->value, $lookup->findActiveCollection($alice->hash(), $entry['token']->hash())?->value);
            self::assertStringNotContainsString($entry['token']->value(), file_get_contents($this->path));
        }
        self::assertSame(0600, fileperms($this->path) & 0777);
        self::assertSame(0600, fileperms($this->path . '.lock') & 0777);
        self::assertSame([], glob($this->dir . '/.registry-*.tmp'));

        $this->admin->revoke($alice, $old['collectionId'], $old['tokenId']);
        $snapshot = file_get_contents($this->path);
        $this->admin->revoke($alice, $old['collectionId'], $old['tokenId']);
        self::assertSame($snapshot, file_get_contents($this->path));
        self::assertNull($lookup->findActiveCollection($alice->hash(), $old['token']->hash()));
        self::assertSame($old['collectionId']->value, $lookup->findActiveCollection($alice->hash(), $next['token']->hash())?->value);
        self::assertSame([
            ['tokenId' => $old['tokenId'], 'active' => false],
            ['tokenId' => $next['tokenId'], 'active' => true],
        ], $this->admin->listTokens($alice, $old['collectionId']));
    }

    public function testFailedOperationsLeaveExistingSnapshotUnchanged(): void
    {
        $this->admin->initialize();
        $alice = new Username('alice');
        $bob = new Username('bob');
        $issued = $this->admin->issue($alice);
        $other = $this->admin->issue($alice);
        $before = file_get_contents($this->path);
        foreach ([
            fn () => $this->admin->initialize(),
            fn () => $this->admin->issue($bob, $issued['collectionId']),
            fn () => $this->admin->revoke($bob, $issued['collectionId'], $issued['tokenId']),
            fn () => $this->admin->revoke($alice, $other['collectionId'], $issued['tokenId']),
        ] as $action) {
            try {
                $action();
                self::fail('Operation unexpectedly succeeded');
            } catch (RuntimeException) {
                self::assertSame($before, file_get_contents($this->path));
            }
        }
    }

    public function testDoesNotReplaceMalformedRegistry(): void
    {
        $this->admin->initialize();
        file_put_contents($this->path, '{');
        try {
            $this->expectExceptionMessage('Invalid credential registry');
            $this->admin->issue(new Username('alice'));
        } finally {
            self::assertSame('{', file_get_contents($this->path));
        }
    }

    public function testRejectsSymbolicLinkAsLock(): void
    {
        $target = $this->dir . '/target';
        file_put_contents($target, 'untouched');
        chmod($target, 0600);
        symlink($target, $this->path . '.lock');
        try {
            $this->expectExceptionMessage('Credential registry lock unavailable');
            $this->admin->initialize();
        } finally {
            self::assertFileDoesNotExist($this->path);
            self::assertSame('untouched', file_get_contents($target));
        }
    }
}
