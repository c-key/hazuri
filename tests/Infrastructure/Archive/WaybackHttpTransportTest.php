<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Archive;

use App\Infrastructure\Archive\WaybackHttpTransport;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class WaybackHttpTransportTest extends TestCase
{
    public function testRetryAfterBelongsToTheFinalResponse(): void
    {
        $parse = new ReflectionMethod(WaybackHttpTransport::class, 'responseHeaders');
        self::assertSame([200, null], $parse->invoke(null, [
            'HTTP/1.1 103 Early Hints', 'Retry-After: 30', 'HTTP/1.1 200 OK',
        ]));
        self::assertSame([429, '120'], $parse->invoke(null, [
            'HTTP/1.1 100 Continue', 'HTTP/1.1 429 Too Many Requests', 'retry-after:  120',
        ]));
    }

    public function testBodyOfExactly64KiBIsAccepted(): void
    {
        $body = str_repeat('a', 65536);
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        try {
            fwrite($stream, $body);
            rewind($stream);
            self::assertSame($body, (new ReflectionMethod(WaybackHttpTransport::class, 'readBody'))->invoke(null, $stream));
        } finally {
            fclose($stream);
        }
    }

    public function testBodyOneByteOverLimitIsRejected(): void
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertIsResource($stream);
        try {
            fwrite($stream, str_repeat('a', 65537));
            rewind($stream);
            $this->expectException(RuntimeException::class);
            (new ReflectionMethod(WaybackHttpTransport::class, 'readBody'))->invoke(null, $stream);
        } finally {
            fclose($stream);
        }
    }
}
