<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Http\Action;

use App\Application\SaveUrlService;
use App\Domain\Model\ApiToken;
use App\Domain\Port\UrlRepository;
use App\Infrastructure\Http\Action\SaveUrlAction;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class SaveUrlActionLondonTest extends TestCase
{
    public function testInvalidUrlNeverReachesStorage(): void
    {
        $repo = $this->createMock(UrlRepository::class);
        $repo->expects(self::never())->method('exists');
        $repo->expects(self::never())->method('save');
        $request = (new ServerRequest('POST', '/', [], '{"url":"file:///tmp/example"}'))
            ->withAttribute('username', 'alice')->withAttribute('apiToken', new ApiToken('test'));
        $response = (new SaveUrlAction(new SaveUrlService($repo)))->handle($request);
        self::assertSame(400, $response->getStatusCode());
    }

    public function testFailedLookupNeitherWritesNorLeaksExceptionDetails(): void
    {
        $repo = $this->createMock(UrlRepository::class);
        $repo->expects(self::once())->method('exists')->willThrowException(new \RuntimeException('private path'));
        $repo->expects(self::never())->method('save');
        $request = (new ServerRequest('POST', '/', [], '{"url":"https://example.org/"}'))
            ->withAttribute('username', 'alice')->withAttribute('apiToken', new ApiToken('test'));
        $response = (new SaveUrlAction(new SaveUrlService($repo)))->handle($request);
        self::assertSame(500, $response->getStatusCode());
        self::assertJsonStringEqualsJsonString('{"error":"Internal error"}', (string) $response->getBody());
    }
}
