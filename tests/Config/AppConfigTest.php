<?php
declare(strict_types=1);

namespace Tests\Config;

use App\Config\AppConfig;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AppConfigTest extends TestCase
{
    private const SEP = DIRECTORY_SEPARATOR;

    public function testProvidesDefaultUrlsSubdirAndDbFilename(): void
    {
        $config = new AppConfig('/data/storage');

        self::assertSame('urls', $config->urlsSubdir());
        self::assertSame('db.sqlite', $config->dbFilename());
    }

    public function testBuildsPerUserPaths(): void
    {
        $config = new AppConfig('/data/storage');
        $user   = str_repeat('a', 64);
        $token  = str_repeat('b', 64);

        $expectedUserDir = '/data/storage' . self::SEP . $user . '_' . $token;

        self::assertSame($user . '_' . $token, $config->userDirName($user, $token));
        self::assertSame($expectedUserDir, $config->userDir($user, $token));
        self::assertSame($expectedUserDir . self::SEP . 'urls', $config->urlsDir($user, $token));
        self::assertSame($expectedUserDir . self::SEP . 'db.sqlite', $config->dbPath($user, $token));
    }

    public function testHonoursCustomSubdirAndFilename(): void
    {
        $config = new AppConfig('/data/storage', null, 'links', 'store.db');

        self::assertSame('links', $config->urlsSubdir());
        self::assertSame('store.db', $config->dbFilename());
        self::assertStringEndsWith(self::SEP . 'links', $config->urlsDir('u', 't'));
        self::assertStringEndsWith(self::SEP . 'store.db', $config->dbPath('u', 't'));
    }

    public function testFromArrayReadsOptionalPathKeys(): void
    {
        $config = AppConfig::fromArray([
            'storage_dir' => '/data/storage',
            'urls_subdir' => 'links',
            'db_filename' => 'store.db',
        ]);

        self::assertSame('links', $config->urlsSubdir());
        self::assertSame('store.db', $config->dbFilename());
    }

    public function testFromArrayFallsBackToDefaults(): void
    {
        $config = AppConfig::fromArray(['storage_dir' => '/data/storage']);

        self::assertSame('urls', $config->urlsSubdir());
        self::assertSame('db.sqlite', $config->dbFilename());
    }

    public function testRejectsEmptyUrlsSubdir(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppConfig('/data/storage', null, '', 'db.sqlite');
    }

    public function testRejectsEmptyDbFilename(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new AppConfig('/data/storage', null, 'urls', '');
    }
}
