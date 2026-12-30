<?php
declare(strict_types=1);

namespace Tests\Application;

use App\Application\SafariSessionPreview;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SafariSessionPreviewTest extends TestCase
{
    public function testReadsOnlyCurrentPublicWebTabsAndFillsMissingTitleFromDuplicate(): void
    {
        $input = <<<'XML'
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
            <plist version="1.0"><dict><key>SessionWindows</key><array>
                <dict><key>TabStates</key><array>
                    <dict><key>TabURL</key><string>https://example.test/current</string>
                        <key>History</key><array><dict><key>TabURL</key><string>https://example.test/history</string></dict></array>
                    </dict>
                    <dict><key>TabURL</key><string>https://example.test/current</string>
                        <key>TabTitle</key><string> A &amp; B </string><key>IsPrivate</key><false/>
                    </dict>
                    <dict><key>TabURL</key><string>https://example.test/private-tab</string><key>PrivateBrowsing</key><true/></dict>
                    <dict><key>TabURL</key><string>file:///local</string></dict>
                    <dict><key>TabURL</key><string>https://user@example.test/</string></dict>
                    <dict><key>TabURL</key><string>https://example.test/malformed-private-flag</string><key>IsPrivate</key></dict>
                </array></dict>
                <dict><key>IsPrivateBrowsing</key><true/><key>TabStates</key><array>
                    <dict><key>TabURL</key><string>https://example.test/private-window</string></dict>
                </array></dict>
            </array></dict></plist>
            XML;

        self::assertSame([
            'items' => [['url' => 'https://example.test/current', 'title' => 'A & B']],
            'duplicates' => 1,
            'ignored' => 5,
        ], SafariSessionPreview::parse($input));
    }

    public function testStandaloneCliConvertsLegacyXmlToBookmarkHtml(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is unavailable');
        }
        $fixture = tmpfile();
        self::assertIsResource($fixture);
        try {
            fwrite($fixture, '<plist><dict><key>SessionWindows</key><array><dict><key>TabStates</key><array>'
                . '<dict><key>TabURL</key><string>https://example.test/</string><key>TabTitle</key><string>A &amp; B</string></dict>'
                . '</array></dict></array></dict></plist>');
            fflush($fixture);
            $process = proc_open(
                [PHP_BINARY, dirname(__DIR__, 2) . '/bin/firefox-session-preview.php', '--safari', '--bookmark-html', stream_get_meta_data($fixture)['uri']],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            $html = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $error);
            self::assertSame('', $error);
            self::assertSame([['url' => 'https://example.test/', 'title' => 'A & B']], \App\Application\BookmarkHtmlPreview::parse($html)['items']);
        } finally {
            fclose($fixture);
        }
    }

    #[DataProvider('invalidSnapshots')]
    public function testRejectsUnsupportedSnapshots(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        SafariSessionPreview::parse($input);
    }

    public static function invalidSnapshots(): iterable
    {
        yield 'binary' => ["bplist00\0"];
        yield 'invalid XML' => ['<plist>'];
        yield 'wrong structure' => ['<plist><dict/></plist>'];
        yield 'nonstandard document type' => ['<!DOCTYPE plist SYSTEM "about:blank"><plist><dict/></plist>'];
        yield 'internal subset' => ['<!DOCTYPE plist [<!ELEMENT plist ANY>]><plist><dict/></plist>'];
    }
}
