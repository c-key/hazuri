<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Persistence;

use App\Infrastructure\Persistence\FileUserRepository;
use PHPUnit\Framework\TestCase;

final class FileUserRepositoryTest extends TestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'fur_' . bin2hex(random_bytes(6));
        mkdir($this->baseDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeRecursively($this->baseDir);
    }

    private function removeRecursively(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $this->removeRecursively($path . DIRECTORY_SEPARATOR . $entry);
            }
            @rmdir($path);
            return;
        }
        @unlink($path);
    }

    private function makeUserDir(string $user, string $token): string
    {
        $name = hash('sha256', $user) . '_' . hash('sha256', $token);
        $dir  = $this->baseDir . DIRECTORY_SEPARATOR . $name;
        mkdir($dir, 0775, true);
        return $dir;
    }

    public function testVerifyReturnsTrueWhenDirectoryExists(): void
    {
        $this->makeUserDir('alice', 'secret-token-123');
        $repo = new FileUserRepository($this->baseDir);

        self::assertTrue($repo->verify('alice', 'secret-token-123'));
    }

    public function testVerifyReturnsFalseForUnknownUser(): void
    {
        $this->makeUserDir('alice', 'secret-token-123');
        $repo = new FileUserRepository($this->baseDir);

        self::assertFalse($repo->verify('bob', 'secret-token-123'));
    }

    public function testVerifyReturnsFalseForWrongToken(): void
    {
        $this->makeUserDir('alice', 'secret-token-123');
        $repo = new FileUserRepository($this->baseDir);

        self::assertFalse($repo->verify('alice', 'wrong-token'));
    }

    public function testVerifyReturnsFalseForEmptyInputs(): void
    {
        $repo = new FileUserRepository($this->baseDir);

        self::assertFalse($repo->verify('', 'token'));
        self::assertFalse($repo->verify('alice', ''));
        self::assertFalse($repo->verify('', ''));
    }

    public function testVerifyReturnsFalseWhenBaseDirMissing(): void
    {
        $repo = new FileUserRepository($this->baseDir . DIRECTORY_SEPARATOR . 'does-not-exist');

        self::assertFalse($repo->verify('alice', 'token'));
    }

    public function testVerifyIsCaseSensitive(): void
    {
        $this->makeUserDir('Alice', 'TokenABC');
        $repo = new FileUserRepository($this->baseDir);

        self::assertTrue($repo->verify('Alice', 'TokenABC'));
        self::assertFalse($repo->verify('alice', 'TokenABC'));
        self::assertFalse($repo->verify('Alice', 'tokenabc'));
    }

    public function testVerifyHandlesUnicodeUsername(): void
    {
        $this->makeUserDir('björn', 'sehr-geheim');
        $repo = new FileUserRepository($this->baseDir);

        self::assertTrue($repo->verify('björn', 'sehr-geheim'));
    }

    public function testVerifyIgnoresFilesThatLookLikeUserDirs(): void
    {
        // Eine Datei mit korrekt aussehendem Namen ist kein gültiger User-Eintrag.
        $name = hash('sha256', 'alice') . '_' . hash('sha256', 'token');
        file_put_contents($this->baseDir . DIRECTORY_SEPARATOR . $name, '');
        $repo = new FileUserRepository($this->baseDir);

        self::assertFalse($repo->verify('alice', 'token'));
    }

    public function testHasUserDetectsAnyTokenForUser(): void
    {
        $this->makeUserDir('alice', 'token-a');
        $repo = new FileUserRepository($this->baseDir);

        self::assertTrue($repo->hasUser('alice'));
        self::assertFalse($repo->hasUser('bob'));
    }

    public function testHasUserReturnsFalseForEmptyOrMissingBaseDir(): void
    {
        $repo = new FileUserRepository($this->baseDir);
        self::assertFalse($repo->hasUser(''));
        self::assertFalse($repo->hasUser('ghost'));

        $missing = new FileUserRepository($this->baseDir . DIRECTORY_SEPARATOR . 'nope');
        self::assertFalse($missing->hasUser('alice'));
    }

    public function testBaseDirWithTrailingSlashIsNormalized(): void
    {
        $this->makeUserDir('alice', 'tok');
        $repo = new FileUserRepository($this->baseDir . DIRECTORY_SEPARATOR);

        self::assertTrue($repo->verify('alice', 'tok'));
    }
}
