<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Http\Action;

use App\Config\AppConfig;
use App\Domain\Model\ApiToken;
use App\Infrastructure\Http\Action\SearchAction;
use App\Infrastructure\Persistence\Sqlite\Query\SearchUris;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

final class SearchActionTest extends TestCase
{
    private function action(): SearchAction
    {
        $config = new AppConfig(sys_get_temp_dir() . '/hazuri_' . bin2hex(random_bytes(12)));
        return new SearchAction(new SearchUris($config));
    }

    public function testMissingTokenStopsBeforeReadingSearchHeaders(): void
    {
        $request = $this->createMock(ServerRequestInterface::class);
        $request->expects(self::once())->method('getAttribute')->with('apiToken')->willReturn(null);
        $request->expects(self::never())->method('getHeaderLine');
        $response = $this->action()->handle($request);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
    }

    public static function invalidHeaders(): iterable
    {
        yield ['X-Page', '0'];
        yield ['X-Page', '1.5'];
        yield ['X-Page', '1000000'];
        yield ['X-Search', 'prefix%00suffix'];
        yield ['X-Search', '%FF'];
        yield ['X-Search', str_repeat('a', 1025)];
    }

    #[DataProvider('invalidHeaders')]
    public function testRejectsMalformedSearch(string $name, string $value): void
    {
        $request = (new ServerRequest('POST', '/', [$name => $value]))
            ->withAttribute('username', 'alice')->withAttribute('apiToken', new ApiToken('test'));
        self::assertSame(400, $this->action()->handle($request)->getStatusCode());
    }
}
