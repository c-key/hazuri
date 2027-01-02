<?php
declare(strict_types=1);

namespace Tests\Application;

use App\Application\UrlFile;
use App\Application\UrlFileCollector;
use PHPUnit\Framework\TestCase;

final class UrlFileCollectorTest extends TestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'ufc_' . bin2hex(random_bytes(6));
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

    private function makeUrlsDir(string $user, string $token): string
    {
        $name = hash('sha256', $user) . '_' . hash('sha256', $token);
        $dir  = $this->baseDir . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR . 'urls';
        mkdir($dir, 0775, true);
        return $dir;
    }

    public function testYieldsUrlFilesWithUserAndTokenHash(): void
    {
        $urlsDir = $this->makeUrlsDir('alice', 'tok');
        file_put_contents($urlsDir . DIRECTORY_SEPARATOR . hash('sha256', 'a'), 'https://a.example');

        $collector = new UrlFileCollector($this->baseDir);
        $items = iterator_to_array($collector, false);

        self::assertCount(1, $items);
        self::assertInstanceOf(UrlFile::class, $items[0]);
        self::assertSame(hash('sha256', 'alice'), $items[0]->userHash());
        self::assertSame(hash('sha256', 'tok'), $items[0]->tokenHash());
        self::assertStringEndsWith(hash('sha256', 'a'), $items[0]->path());
    }

    public function testSkipsDoneAndProcessingFiles(): void
    {
        $urlsDir = $this->makeUrlsDir('bob', 'tok');
        file_put_contents($urlsDir . '/notes.txt', 'untouched');
        file_put_contents($urlsDir . '/' . hash('sha256','plain'), 'https://a.example');
        file_put_contents($urlsDir . DIRECTORY_SEPARATOR . 'already.done', 'https://b.example');
        file_put_contents($urlsDir . DIRECTORY_SEPARATOR . 'inwork.processing', 'https://c.example');

        $collector = new UrlFileCollector($this->baseDir);
        $paths = array_map(static fn (UrlFile $f): string => basename($f->path()), iterator_to_array($collector, false));

        self::assertSame([hash('sha256','plain')], $paths);
    }

    public function testCollectsFromMultipleUsersAndCountsThem(): void
    {
        $a = $this->makeUrlsDir('alice', 'tok');
        $b = $this->makeUrlsDir('bob', 'tok');
        file_put_contents($a . '/' . hash('sha256','f1'), 'https://a.example');
        file_put_contents($b . '/' . hash('sha256','f2'), 'https://b.example');
        $first = (new UrlFileCollector($this->baseDir))->scan(microtime(true) + 10)->current();
        $next = (new UrlFileCollector($this->baseDir))->scan(microtime(true) + 10)->current();
        self::assertNotSame($first->userHash(), $next->userHash());

        $collector = new UrlFileCollector($this->baseDir);
        $items = iterator_to_array($collector, false);

        self::assertCount(2, $items);
        self::assertSame(2, $collector->users());
    }

    public function testIgnoresInvalidDirectoryNames(): void
    {
        // Ungültiger Verzeichnisname (nicht <64hex>_<64hex>).
        mkdir($this->baseDir . DIRECTORY_SEPARATOR . 'not-a-user' . DIRECTORY_SEPARATOR . 'urls', 0775, true);
        file_put_contents(
            $this->baseDir . DIRECTORY_SEPARATOR . 'not-a-user' . DIRECTORY_SEPARATOR . 'urls' . DIRECTORY_SEPARATOR . 'f',
            'https://a.example'
        );

        $collector = new UrlFileCollector($this->baseDir);

        self::assertCount(0, iterator_to_array($collector, false));
        self::assertSame(0, $collector->users());
    }

    public function testUnlimitedScanDoesNotAdvanceImportCursor(): void
    {
        $dir = $this->makeUrlsDir('alice', 'tok');
        file_put_contents($dir . '/' . str_repeat('a', 64), 'https://example.org');
        $cursor = $this->baseDir . '/.import-cursor';
        $collector = new UrlFileCollector($this->baseDir);

        self::assertCount(1, iterator_to_array($collector, false));
        self::assertFileDoesNotExist($cursor);
        self::assertCount(1, iterator_to_array($collector->scan(microtime(true) + 10), false));
        self::assertSame(basename(dirname($dir)), file_get_contents($cursor));
    }

    public function testMalformedCursorRestartsAtFirstInbox(): void
    {
        $inboxes = [$this->makeUrlsDir('alice', 'tok'), $this->makeUrlsDir('bob', 'tok')];
        sort($inboxes, SORT_STRING);
        foreach ($inboxes as $inbox) {
            file_put_contents($inbox . '/' . str_repeat('a', 64), 'https://example.org');
        }
        $first = basename(dirname($inboxes[0]));
        $cursor = $this->baseDir . '/.import-cursor';
        file_put_contents($cursor, $first . "\n");

        $files = iterator_to_array((new UrlFileCollector($this->baseDir))->scan(microtime(true) + 10), false);

        self::assertCount(2, $files);
        self::assertSame($inboxes[0], dirname($files[0]->path()));
        self::assertSame($first, file_get_contents($cursor));
    }

    public function testScanBudgetIncludesSkippedEntries(): void
    {
        $dir = $this->makeUrlsDir('alice', 'test');
        file_put_contents($dir . '/old.done', 'https://example.org');
        $collector = new UrlFileCollector($this->baseDir);
        self::assertSame([], iterator_to_array($collector->scan(0)));
        self::assertTrue($collector->expired());
    }

    public function testRecoveryLeavesBothFilesIntactWhenOriginalExists(): void
    {
        $dir = $this->makeUrlsDir('carol', 'tok');
        $original = $dir . '/' . hash('sha256', 'bookmark');
        $processing = $original . UrlFileCollector::EXT_PROCESSING;
        file_put_contents($original, 'new');
        file_put_contents($processing, 'old');
        touch($processing, time() - 3600);

        $items = iterator_to_array(new UrlFileCollector($this->baseDir), false);

        self::assertCount(1, $items);
        self::assertSame($original, $items[0]->path());
        self::assertSame('new', file_get_contents($original));
        self::assertSame('old', file_get_contents($processing));
    }

    public function testScanAndRecoveryRequireStandaloneRegularFiles(): void
    {
        $dir = $this->makeUrlsDir('alice', 'tok');
        $regular = $dir . '/' . str_repeat('a', 64);
        $linked = $dir . '/' . str_repeat('b', 64);
        $processing = $dir . '/' . str_repeat('c', 64) . UrlFileCollector::EXT_PROCESSING;
        $directory = $dir . '/' . str_repeat('d', 64);
        $source = $dir . '/notes.txt';
        file_put_contents($regular, 'https://example.org');
        file_put_contents($source, 'notes');
        touch($source, time() - 3600);
        self::assertTrue(link($source, $linked));
        self::assertTrue(link($source, $processing));
        self::assertTrue(mkdir($directory));

        $items = iterator_to_array(new UrlFileCollector($this->baseDir), false);

        self::assertCount(1, $items);
        self::assertSame($regular, $items[0]->path());
        self::assertFileExists($linked);
        self::assertFileExists($processing);
        self::assertFileDoesNotExist($dir . '/' . str_repeat('c', 64));
        self::assertSame('notes', file_get_contents($source));
    }

    public function testRecoversStaleProcessingFile(): void
    {
        $urlsDir = $this->makeUrlsDir('carol', 'tok');
        $stale = $urlsDir . '/' . hash('sha256','old') . UrlFileCollector::EXT_PROCESSING;
        file_put_contents($stale, 'https://a.example');
        // Modifikationszeit weit in die Vergangenheit setzen (> 3 Tage).
        touch($stale, time() - (4 * 24 * 60 * 60));

        $collector = new UrlFileCollector($this->baseDir);
        // Der aktuelle Lauf liefert die Datei noch nicht (wird erst wiederhergestellt).
        self::assertCount(0, iterator_to_array($collector, false));

        // Nach Recovery existiert die Datei wieder ohne `.processing`-Endung.
        self::assertFileDoesNotExist($stale);
        self::assertFileExists($urlsDir . '/' . hash('sha256','old'));
    }
}
