<?php
declare(strict_types=1);

namespace App\Infrastructure\Http;

use Psr\Http\Message\StreamInterface;

final class RequestBodyReader
{
    private const MAX_BYTES = 16384;

    /** @return string|400|413 Body on success, HTTP status on rejection. */
    public static function read(StreamInterface $stream): string|int
    {
        $body = '';
        $emptyRead = false;
        while (!$stream->eof()) {
            // Check EOF after an empty read, before deciding the stream stalled.
            if ($emptyRead) {
                return 400;
            }
            $chunk = $stream->read(self::MAX_BYTES + 1 - strlen($body));
            $emptyRead = $chunk === '';
            $body .= $chunk;
            if (strlen($body) > self::MAX_BYTES) {
                return 413;
            }
        }
        return $body;
    }
}
