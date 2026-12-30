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
                $entry = self::currentEntry($window, $tab);
                SessionPreviewItems::add($items, $ignored, $duplicates, $entry->url ?? null, $entry->title ?? null);
            }
        }
        return ['items' => array_values($items), 'duplicates' => $duplicates, 'ignored' => $ignored];
    }

    private static function currentEntry(\stdClass $window, mixed $tab): ?\stdClass
    {
        if (!$tab instanceof \stdClass || !empty($window->isPrivate) || !empty($tab->isPrivate)) {
            return null;
        }
        $entries = $tab->entries ?? null;
        $index = $tab->index ?? null;
        if (!is_array($entries)) {
            return null;
        }
        // Older plain-JSON snapshots can omit the index when there is only one entry.
        if (!property_exists($tab, 'index') && count($entries) === 1) {
            $index = 1;
        }
        $entry = is_int($index) && $index >= 1 ? ($entries[$index - 1] ?? null) : null;
        return $entry instanceof \stdClass ? $entry : null;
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
