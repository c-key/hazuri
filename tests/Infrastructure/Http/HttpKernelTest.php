<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Http;

use App\Infrastructure\Http\HttpKernel;
use App\Infrastructure\Http\SapiEmitter;
use League\Route\Router;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class HttpKernelTest extends TestCase
{
    #[RunInSeparateProcess]
    #[DataProvider('routingErrors')]
    public function testEmitsJsonForRoutingErrors(string $path, int $status, string $message): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'HTTP_HOST' => 'localhost'];
        $_GET = $_POST = $_COOKIE = $_FILES = [];

        $factory = new Psr17Factory();
        $router = new Router();
        $router->map('POST', '/known', static fn (): ResponseInterface => $factory->createResponse(204));
        $emitter = $this->createMock(SapiEmitter::class);
        $emitter->expects(self::once())->method('send')->with(self::callback(
            static function (ResponseInterface $response) use ($status, $message): bool {
                self::assertSame($status, $response->getStatusCode());
                self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
                self::assertSame(['error' => $message], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
                return true;
            },
        ));

        (new HttpKernel($factory, new ServerRequestCreator($factory, $factory, $factory, $factory), $router, $emitter))->run();
    }

    public static function routingErrors(): iterable
    {
        yield 'unknown route' => ['/unknown', 404, 'Not found'];
        yield 'wrong method' => ['/known', 405, 'Method not allowed'];
    }
}
