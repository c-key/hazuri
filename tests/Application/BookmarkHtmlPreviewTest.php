<?php
declare(strict_types=1);

namespace Tests\Application;

use App\Application\BookmarkHtmlPreview;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BookmarkHtmlPreviewTest extends TestCase
{
    private const HEADER = "<!DOCTYPE NETSCAPE-Bookmark-file-1>\n<META HTTP-EQUIV=\"Content-Type\" CONTENT=\"text/html; charset=UTF-8\">\n";

    public function testReadsBrowserTitlesAndDeduplicatesExactLinks(): void
    {
        $result = BookmarkHtmlPreview::parse(self::HEADER . <<<'HTML'
<DL><p>
<DT><H3>Ordner</H3>
<DL><p>
<DT><A HREF="https://example.org/a?q=1&amp;b=2"></A>
<DT><A HREF="https://example.org/a?q=1&amp;b=2">Grüße &amp; &lt;Notizen&gt;</A>
<DT><A HREF="https://example.org/a?q=1&amp;b=2">Alternativer Titel</A>
<DT><A HREF="http://example.org/a"> </A>
</DL><p>
</DL><p>
HTML);
        self::assertSame([
            'items' => [
                ['url' => 'https://example.org/a?q=1&b=2', 'title' => 'Grüße & <Notizen>'],
                ['url' => 'http://example.org/a', 'title' => null],
            ],
            'duplicates' => 2,
            'ignored' => 0,
        ], $result);
    }

    public function testSkipsNonWebRelativeAndCredentialBearingLinks(): void
    {
        $result = BookmarkHtmlPreview::parse(self::HEADER . <<<'HTML'
<DL>
<DT><A HREF="javascript:void(0)">Bookmarklet</A>
<DT><A HREF="file:///private.txt">Local</A>
<DT><A HREF="https://user:example@example.org/">Credentials</A>
<DT><A HREF="/relative">Relative</A>
</DL>
HTML);
        self::assertSame(['items' => [], 'duplicates' => 0, 'ignored' => 4], $result);
    }

    public function testRejectsOrdinaryHtml(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BookmarkHtmlPreview::parse('<!doctype html><p>Not a bookmark export');
    }

    public function testRejectsInvalidUtf8(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BookmarkHtmlPreview::parse(self::HEADER . "\xFF");
    }

    public function testRejectsOversizeInput(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BookmarkHtmlPreview::parse(self::HEADER . str_repeat(' ', BookmarkHtmlPreview::MAX_BYTES));
    }

    public function testStandaloneCliOutputsJsonForLocalFile(): void
    {
        $input = tempnam(sys_get_temp_dir(), 'hazuri-bookmarks-');
        self::assertNotFalse($input);
        try {
            file_put_contents($input, self::HEADER . '<DL><DT><A HREF="https://example.org/">Example</A></DL>');
            $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/bookmark-preview.php', $input], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $stderr);
            self::assertSame(['items' => [['url' => 'https://example.org/', 'title' => 'Example']], 'duplicates' => 0, 'ignored' => 0], json_decode($stdout, true, flags: JSON_THROW_ON_ERROR));
        } finally {
            unlink($input);
        }
    }
}
