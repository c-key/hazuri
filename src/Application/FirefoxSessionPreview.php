<?php
declare(strict_types=1);

namespace App\Application;

use InvalidArgumentException;

/** Extracts current tab URLs from an explicitly selected Firefox session snapshot. */
final class FirefoxSessionPreview
{
    public const MAX_BYTES = 8 * 1024 * 1024;
    private const MAX_TABS = 10000;
    private const MAGIC = "mozLz40\0";

    /** @return array{items:list<array{url:string,title:?string}>,duplicates:int,ignored:int} */
    public static function parse(string $input): array
    {
        if (strlen($input) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Session input exceeds 8 MiB.');
        }
        if (str_starts_with($input, self::MAGIC)) {
            $input = self::decompress($input);
        }
        try {
            $session = json_decode($input, false, 128, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidArgumentException('Invalid Firefox session JSON.');
        }
        if (!$session instanceof \stdClass || !is_array($session->windows ?? null)) {
            throw new InvalidArgumentException('Expected a Firefox session with a windows array.');
        }
        $items = [];
        $seen = $ignored = $duplicates = 0;
        foreach ($session->windows as $window) {
            if (!$window instanceof \stdClass || !is_array($window->tabs ?? null)) {
                throw new InvalidArgumentException('Invalid Firefox window.');
            }
            foreach ($window->tabs as $tab) {
                if (++$seen > self::MAX_TABS) {
                    throw new InvalidArgumentException('Session exceeds 10000 open tabs.');
                }
                $index = $tab->index ?? null;
                $entries = $tab->entries ?? null;
                if (!empty($window->isPrivate) || !empty($tab->isPrivate) || !is_int($index) || $index < 1 || !is_array($entries)) {
                    ++$ignored;
                    continue;
                }
                $entry = $entries[$index - 1] ?? null;
                $url = $entry->url ?? null;
                if (!is_string($url) || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url)
                    || filter_var($url, FILTER_VALIDATE_URL) === false
                    || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)
                    || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
                    ++$ignored;
                    continue;
                }
                $title = is_string($entry->title ?? null) ? trim($entry->title) : null;
                if ($title === '' || ($title !== null && (strlen($title) > 1024 || preg_match('/\p{Cc}/u', $title)))) {
                    $title = null;
                }
                if (isset($items[$url])) {
                    ++$duplicates;
                    $items[$url]['title'] ??= $title;
                    continue;
                }
                $items[$url] = ['url' => $url, 'title' => $title];
            }
        }
        return ['items' => array_values($items), 'duplicates' => $duplicates, 'ignored' => $ignored];
    }

    /** @param list<array{url:string,title:?string}> $items */
    public static function bookmarkHtml(array $items): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = "<!DOCTYPE NETSCAPE-Bookmark-file-1>\n<meta charset=\"UTF-8\">\n<title>Firefox tabs</title>\n<dl><p>\n";
        foreach ($items as $item) {
            $html .= '<dt><a href="' . $escape($item['url']) . '">' . $escape($item['title'] ?? '') . "</a>\n";
            if (strlen($html) + 6 > self::MAX_BYTES) {
                throw new InvalidArgumentException('Bookmark export would exceed 8 MiB.');
            }
        }
        return $html . "</dl>\n";
    }

    /** Firefox stores an uncompressed size followed by a raw LZ4 block. */
    private static function decompress(string $input): string
    {
        $end = strlen($input);
        $pos = 12;
        $invalid = static fn (): InvalidArgumentException => new InvalidArgumentException('Invalid or oversized Firefox JSONLZ4 session.');
        if ($end <= $pos) {
            throw $invalid();
        }
        $size = unpack('V', $input, 8)[1];
        if ($size < 1 || $size > self::MAX_BYTES) {
            throw $invalid();
        }
        $readLength = static function (int $length) use ($input, &$pos, $end, $size, $invalid): int {
            if ($length === 15) {
                do {
                    if ($pos >= $end || $length > $size) {
                        throw $invalid();
                    }
                    $extra = ord($input[$pos++]);
                    $length += $extra;
                } while ($extra === 255);
            }
            return $length;
        };
        $output = '';
        while ($pos < $end) {
            $token = ord($input[$pos++]);
            $literals = $readLength($token >> 4);
            if ($literals > $end - $pos || $literals > $size - strlen($output)) {
                throw $invalid();
            }
            $output .= substr($input, $pos, $literals);
            $pos += $literals;
            if ($pos === $end && strlen($output) === $size) {
                return $output;
            }
            if ($end - $pos < 2) {
                throw $invalid();
            }
            $offset = ord($input[$pos]) | (ord($input[$pos + 1]) << 8);
            $pos += 2;
            $length = $readLength($token & 15) + 4;
            if ($offset === 0 || $offset > strlen($output) || $length > $size - strlen($output)) {
                throw $invalid();
            }
            $pattern = substr($output, -$offset, min($offset, $length));
            $output .= substr(str_repeat($pattern, intdiv($length + strlen($pattern) - 1, strlen($pattern))), 0, $length);
        }
        throw $invalid();
    }
}
