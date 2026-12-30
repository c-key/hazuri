<?php
declare(strict_types=1);

namespace App\Application;

/** Common policy for tab URLs and titles from local browser snapshots. */
final class SessionPreviewItems
{
    /** @param array<string,array{url:string,title:?string}> $items */
    public static function add(array &$items, int &$ignored, int &$duplicates, mixed $url, mixed $title): void
    {
        if (!self::isWebUrl($url)) {
            ++$ignored;
            return;
        }
        $title = self::cleanTitle($title);
        if (isset($items[$url])) {
            ++$duplicates;
            $items[$url]['title'] ??= $title;
            return;
        }
        $items[$url] = ['url' => $url, 'title' => $title];
    }

    /** @phpstan-assert-if-true string $url
     *  @psalm-assert-if-true string $url */
    private static function isWebUrl(mixed $url): bool
    {
        return is_string($url) && strlen($url) <= 2048 && !preg_match('/[\x00-\x20\x7f]/', $url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
            && parse_url($url, PHP_URL_USER) === null && parse_url($url, PHP_URL_PASS) === null;
    }

    private static function cleanTitle(mixed $title): ?string
    {
        if (!is_string($title)) {
            return null;
        }
        $title = trim($title);
        return $title === '' || strlen($title) > 1024 || preg_match('/\p{Cc}/u', $title) !== 0 ? null : $title;
    }
}
