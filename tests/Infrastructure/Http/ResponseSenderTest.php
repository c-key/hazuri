<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Http;

use App\Infrastructure\Http\ResponseSender;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

final class ResponseSenderTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testSendsStatusAndEntireBodyAfterPartialRead(): void
    {
        $response = new Response(201, ['Content-Type' => 'text/plain; charset=utf-8', 'X-Example' => ['first', 'second']], 'created');
        $response->getBody()->rewind();
        self::assertSame('cre', $response->getBody()->read(3));

        $this->expectOutputString('created');
        (new ResponseSender())->send($response);
        self::assertSame(201, http_response_code());
    }

    #[RunInSeparateProcess]
    #[DataProvider('invalidHeaders')]
    public function testRejectsMalformedHeadersBeforeSendingResponse(array $headers): void
    {
        $response = $this->createMock(\Psr\Http\Message\ResponseInterface::class);
        $response->method('getHeaders')->willReturn($headers);
        $response->expects(self::never())->method('getStatusCode');
        $response->expects(self::never())->method('getBody');

        $this->expectException(\UnexpectedValueException::class);
        (new ResponseSender())->send($response);
    }

    public static function invalidHeaders(): iterable
    {
        yield 'space in field name' => [['Invalid Name' => ['value']]];
        yield 'invalid field value' => [['X-Valid' => ['value'], 'X-Invalid' => ["invalid\nvalue"]]];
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
