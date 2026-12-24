<?php
declare(strict_types=1);

namespace App\Application;

use App\Domain\Model\{BookmarkTitle, Url};
use InvalidArgumentException;

final class CollectionInboxPayload
{
    public const MAX_BYTES = 8192;

    public static function encode(Url $url, ?BookmarkTitle $title): string
    {
        return $title === null ? $url->value() : json_encode(
            ['v' => 1, 'url' => $url->value(), 'title' => $title->value],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /** @return array{Url, ?BookmarkTitle} */
    public static function decode(string $raw): array
    {
        if (strlen($raw) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Inbox entry too large');
        }
        if (!str_starts_with($raw, '{')) {
            if (strlen($raw) > 2048) {
                throw new InvalidArgumentException('Plain URI inbox entry too large');
            }
            return [new Url($raw), null];
        }
        $data = json_decode($raw, true, 4);
        if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_string($data['url'] ?? null) || !is_string($data['title'] ?? null)) {
            throw new InvalidArgumentException('Invalid collection inbox entry');
        }
        return [new Url($data['url']), new BookmarkTitle($data['title'])];
    }
}
