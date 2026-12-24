<?php
declare(strict_types=1);

namespace App\Application;

use Dom\HTMLDocument;
use InvalidArgumentException;

/** Reads a browser export as data; never fetches or submits any URI. */
final class BookmarkHtmlPreview
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** @return array{items: list<array{url:string,title:?string}>, duplicates:int, ignored:int} */
    public static function parse(string $html): array
    {
        if (strlen($html) > self::MAX_BYTES || !preg_match('/\A(?:\xEF\xBB\xBF)?[ \t\r\n]*<!DOCTYPE NETSCAPE-Bookmark-file-1[ \t\r\n]*>/i', $html)) {
            throw new InvalidArgumentException('Expected a browser bookmark HTML export of at most 8 MiB.');
        }
        if (!mb_check_encoding($html, 'UTF-8')) {
            throw new InvalidArgumentException('Expected a UTF-8 bookmark export.');
        }
        // HTML parsing from a string does not load external resources or run scripts.
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR | LIBXML_COMPACT, 'UTF-8');
        $items = [];
        $duplicates = $ignored = 0;
        foreach ($document->querySelectorAll('dt > a[href]') as $link) {
            $url = trim($link->getAttribute('href'));
            // Preview only web links; the original export remains the complete backup.
            if (strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false
                || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
                || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
                ++$ignored;
                continue;
            }
            $title = trim($link->textContent);
            $title = $title === '' ? null : $title;
            if (isset($items[$url])) {
                ++$duplicates;
                $items[$url]['title'] ??= $title;
                continue;
            }
            $items[$url] = ['url' => $url, 'title' => $title];
        }
        return ['items' => array_values($items), 'duplicates' => $duplicates, 'ignored' => $ignored];
    }
}
