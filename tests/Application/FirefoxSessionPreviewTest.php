<?php
declare(strict_types=1);

namespace Tests\Application;

use App\Application\{BookmarkHtmlPreview, FirefoxSessionPreview};
use PHPUnit\Framework\TestCase;

final class FirefoxSessionPreviewTest extends TestCase
{
    public function testOnlyCurrentPagesInOpenNonPrivateTabsAreExported(): void
    {
        $input = <<<'JSON'
        {"windows":[{"tabs":[
          {"index":2,"entries":[{"url":"https://example.org/back"},{"url":"https://example.org/current?a=1&b=2"},{"url":"https://example.org/forward"}],"formdata":{"text":"not exported"}},
          {"index":1,"entries":[{"url":"https://example.org/current?a=1&b=2","title":"<current> & \"title\""}]},
          {"index":1,"entries":[{"url":"about:config"}]},
          {"index":1,"entries":[{"url":"https://user@example.org/"}]},
          {"index":2,"entries":[{"url":"https://example.org/outside-index"}]},
          {"isPrivate":true,"index":1,"entries":[{"url":"https://example.org/private-tab"}]}
        ],"_closedTabs":[{"state":{"index":1,"entries":[{"url":"https://example.org/closed-tab"}]}}]},
        {"isPrivate":true,"tabs":[{"index":1,"entries":[{"url":"https://example.org/private-window"}]}]}],"_closedWindows":[{"tabs":[{"index":1,"entries":[{"url":"https://example.org/closed-window"}]}]}]}
        JSON;
        $result = FirefoxSessionPreview::parse($input);
        self::assertSame([
            'items' => [['url' => 'https://example.org/current?a=1&b=2', 'title' => '<current> & "title"']],
            'duplicates' => 1, 'ignored' => 5,
        ], $result);
        $html = FirefoxSessionPreview::bookmarkHtml($result['items']);
        self::assertStringContainsString('&lt;current&gt; &amp; &quot;title&quot;', $html);
        self::assertSame($result['items'], BookmarkHtmlPreview::parse($html)['items']);
    }

    public function testAcceptsAnOmittedIndexOnlyForAnUnambiguousEntry(): void
    {
        $input = <<<'JSON'
            {"windows":[{"tabs":[
                {"entries":[{"url":"https://example.test/only"}]},
                {"entries":[{"url":"https://example.test/first"},{"url":"https://example.test/second"}]},
                {"index":null,"entries":[{"url":"https://example.test/invalid"}]}
            ]}]}
            JSON;
        self::assertSame([
            'items' => [['url' => 'https://example.test/only', 'title' => null]],
            'duplicates' => 0,
            'ignored' => 2,
        ], FirefoxSessionPreview::parse($input));
    }

    public function testReadsJsonLz4WithAnOverlappingMatch(): void
    {
        $head = '{"windows":[';
        $tail = '  ]} ';
        $input = $head . str_repeat(' ', 8) . $tail;
        // First sequence: 13 literal bytes, then seven copies of the previous space.
        $compressed = "mozLz40\0" . pack('V', strlen($input)) . "\xD3" . $head . " \x01\x00\x50" . $tail;
        self::assertSame(['items' => [], 'duplicates' => 0, 'ignored' => 0], FirefoxSessionPreview::parse($compressed));
    }

    public function testRejectsBrokenAndOversizedJsonLz4(): void
    {
        foreach (["mozLz40\0", "mozLz40\0" . pack('V', FirefoxSessionPreview::MAX_BYTES + 1) . "\0",
            "mozLz40\0" . pack('V', 16) . "\x10{\0\0", '{"windows":{}}'] as $input) {
            try {
                FirefoxSessionPreview::parse($input);
                self::fail('Invalid session accepted');
            } catch (\InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }
}
