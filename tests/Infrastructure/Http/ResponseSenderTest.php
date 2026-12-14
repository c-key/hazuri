<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Http;

use App\Infrastructure\Http\ResponseSender;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

final class ResponseSenderTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testSendsStatusAndEntireBodyAfterPartialRead(): void
    {
        $response = new Response(201, [], 'created');
        $response->getBody()->rewind();
        self::assertSame('cre', $response->getBody()->read(3));

        $this->expectOutputString('created');
        (new ResponseSender())->send($response);
        self::assertSame(201, http_response_code());
    }

    #[RunInSeparateProcess]
    public function testReadsNonSeekableStreamOnceWithoutRewinding(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('isSeekable')->willReturn(false);
        $body->expects(self::never())->method('rewind');
        $body->expects(self::once())->method('getContents')->willReturn('streamed');

        $this->expectOutputString('streamed');
        (new ResponseSender())->send(new Response(200, [], $body));
    }
}
