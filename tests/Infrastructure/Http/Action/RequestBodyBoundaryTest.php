<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Http\Action;

use App\Application\SaveUrlService;
use App\Domain\Model\{ApiToken, CollectionContext, CollectionId};
use App\Domain\Port\UrlRepository;
use App\Infrastructure\Http\Action\{ArchiveRequestAction, ReplaceBookmarkTagsAction, SaveUrlAction};
use App\Infrastructure\Http\Middleware\CollectionAuthMiddleware;
use App\Infrastructure\Persistence\SqliteUrlStore;
use Nyholm\Psr7\{ServerRequest, Stream};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class RequestBodyBoundaryTest extends TestCase
{
    private const LIMIT = 16384;

    public static function actions(): iterable
    {
        yield 'save URL' => ['save'];
        yield 'replace tags' => ['tags'];
        yield 'nominate for archive' => ['archive'];
    }

    #[DataProvider('actions')]
    public function testRejectsOversizeEvenWhenJsonIsValid(string $action): void
    {
        $body = $this->paddedJson(self::LIMIT + 1);
        $response = $this->handler($action)->handle($this->request(Stream::create($body)));

        self::assertSame(413, $response->getStatusCode());
    }

    #[DataProvider('actions')]
    public function testDoesNotTreatAStalledReadAsEof(string $action): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('isSeekable')->willReturn(false);
        $stream->expects(self::exactly(2))->method('read')->willReturn(self::validJson(), '');
        $stream->expects(self::exactly(3))->method('eof')->willReturn(false);

        $response = $this->handler($action)->handle($this->request($stream));

        self::assertSame(400, $response->getStatusCode());
        if ($action === 'save') {
            self::assertSame('{"error":"Incomplete body"}', (string) $response->getBody());
        }
    }

    #[DataProvider('actions')]
    public function testAcceptsAnEmptyReadThatReachesEof(string $action): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('isSeekable')->willReturn(false);
        $stream->expects(self::exactly(2))->method('read')->willReturn(self::validJson(), '');
        $stream->method('eof')->willReturn(false, false, true, true);

        $response = $this->handler($action, expectSaveLookup: true)->handle($this->request($stream));

        self::assertSame($action === 'save' ? 409 : 404, $response->getStatusCode());
    }

    #[DataProvider('actions')]
    public function testAcceptsExactlyTheByteLimit(string $action): void
    {
        // A missing bookmark gives 404 after parsing; a duplicate save gives 409.
        $response = $this->handler($action, expectSaveLookup: true)->handle(
            $this->request(Stream::create($this->paddedJson(self::LIMIT))),
        );

        self::assertSame($action === 'save' ? 409 : 404, $response->getStatusCode());
    }

    #[DataProvider('archiveConfirmations')]
    public function testArchiveRequiresTheExactConfirmationForItsMode(bool $dispatch, string $json, int $status): void
    {
        $store = new SqliteUrlStore(sys_get_temp_dir() . '/hazuri-body-' . bin2hex(random_bytes(12)));
        $response = (new ArchiveRequestAction($store, $dispatch))->handle($this->request(Stream::create($json)));

        self::assertSame($status, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    public static function archiveConfirmations(): iterable
    {
        yield 'local accepts local confirmation' => [false, '{"url":"https://example.com/bookmark","pending":true,"confirmedPublic":true}', 404];
        yield 'dispatch accepts dispatch confirmation' => [true, '{"url":"https://example.com/bookmark","pending":true,"confirmedSend":true}', 404];
        yield 'local confirmation does not authorize dispatch' => [true, '{"url":"https://example.com/bookmark","pending":true,"confirmedPublic":true}', 400];
        yield 'dispatch confirmation does not authorize local nomination' => [false, '{"url":"https://example.com/bookmark","pending":true,"confirmedSend":true}', 400];
        yield 'string true is not consent' => [true, '{"url":"https://example.com/bookmark","pending":true,"confirmedSend":"true"}', 400];
        yield 'cancel does not require consent' => [true, '{"url":"https://example.com/bookmark","pending":false}', 404];
        yield 'missing URL is rejected' => [true, '{"pending":true,"confirmedSend":true}', 400];
    }

    private function handler(string $action, bool $expectSaveLookup = false): RequestHandlerInterface
    {
        if ($action === 'save') {
            $repository = $this->createMock(UrlRepository::class);
            $repository->expects($expectSaveLookup ? self::once() : self::never())->method('exists')->willReturn(true);
            $repository->expects(self::never())->method('save');
            return new SaveUrlAction(new SaveUrlService($repository));
        }
        $store = new SqliteUrlStore(sys_get_temp_dir() . '/hazuri-body-' . bin2hex(random_bytes(12)));
        return match ($action) {
            'tags' => new ReplaceBookmarkTagsAction($store),
            'archive' => new ArchiveRequestAction($store),
        };
    }

    private function request(StreamInterface $stream): ServerRequest
    {
        return (new ServerRequest('POST', '/users/alice/urls', ['Content-Type' => 'application/json']))
            ->withBody($stream)
            ->withAttribute('username', 'alice')
            ->withAttribute('apiToken', new ApiToken('test-token'))
            ->withAttribute(CollectionAuthMiddleware::class, new CollectionContext(new CollectionId(str_repeat('a', 32))));
    }

    private static function validJson(): string
    {
        return '{"url":"https://example.com/bookmark","pending":false,"tags":[]}';
    }

    private function paddedJson(int $bytes): string
    {
        $json = self::validJson();
        return $json . str_repeat(' ', $bytes - strlen($json));
    }
}
