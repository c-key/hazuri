<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Http\Middleware;

use App\Domain\Model\ApiToken;
use App\Infrastructure\Http\Middleware\ApiTokenAuthMiddleware;
use App\Infrastructure\Persistence\FileUserRepository;
use App\Infrastructure\Security\ApiTokenAuthenticator;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Integrationstest für die PSR-15 Middleware {@see ApiTokenAuthMiddleware}.
 *
 * Da {@see ApiTokenAuthenticator} `final` ist (Sicherheits-/Design-
 * Entscheidung), wird hier eine echte Instanz mit einem temporären
 * `FileUserRepository` verwendet anstatt zu mocken.
 */
final class ApiTokenAuthMiddlewareTest extends TestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'mw_' . bin2hex(random_bytes(6));
        mkdir($this->baseDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->baseDir)) {
            return;
        }
        foreach (scandir($this->baseDir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            @rmdir($this->baseDir . DIRECTORY_SEPARATOR . $e);
        }
        @rmdir($this->baseDir);
    }

    private function createUser(string $user, string $token): void
    {
        $dir = $this->baseDir . DIRECTORY_SEPARATOR
            . hash('sha256', $user) . '_' . hash('sha256', $token);
        mkdir($dir, 0775, true);
    }

    private function middleware(): ApiTokenAuthMiddleware
    {
        return new ApiTokenAuthMiddleware(
            new ApiTokenAuthenticator(new FileUserRepository($this->baseDir))
        );
    }

    public function testPassesThroughAndSetsApiTokenAttributeOnSuccess(): void
    {
        $this->createUser('alice', 'tok');

        $req = (new ServerRequest('POST', '/users/alice/urls'))
            ->withHeader('Authorization', 'Bearer tok')
            ->withAttribute('username', 'alice');

        $captured = null;
        $next = new class($captured) implements RequestHandlerInterface {
            public function __construct(private ?ServerRequestInterface &$captured) {}
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->captured = $request;
                return new Response(204);
            }
        };

        $response = $this->middleware()->process($req, $next);

        self::assertSame(204, $response->getStatusCode());
        self::assertInstanceOf(ApiToken::class, $captured->getAttribute('apiToken'));
        self::assertSame('tok', $captured->getAttribute('apiToken')->value());
    }

    public function testReturns401AndDoesNotInvokeHandlerOnMissingHeader(): void
    {
        $this->createUser('alice', 'tok');

        $next = $this->createMock(RequestHandlerInterface::class);
        $next->expects(self::never())->method('handle');

        $req = (new ServerRequest('POST', '/users/alice/urls'))
            ->withAttribute('username', 'alice');

        $response = $this->middleware()->process($req, $next);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['error' => 'Unauthorized'], json_decode((string)$response->getBody(), true));
    }

    public function testReturns401OnWrongToken(): void
    {
        $this->createUser('alice', 'right');

        $next = $this->createMock(RequestHandlerInterface::class);
        $next->expects(self::never())->method('handle');

        $req = (new ServerRequest('POST', '/users/alice/urls'))
            ->withHeader('Authorization', 'Bearer wrong')
            ->withAttribute('username', 'alice');

        $response = $this->middleware()->process($req, $next);

        self::assertSame(401, $response->getStatusCode());
    }
}
