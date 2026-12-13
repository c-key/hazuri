<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Http\Action;

use App\Application\SaveUrlService;
use App\Domain\Model\ApiToken;
use App\Infrastructure\Http\Action\SaveUrlAction;
use App\Infrastructure\Persistence\FileSystemUrlRepository;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\TestCase;

/**
 * PSR-15 RequestHandler-Tests für {@see SaveUrlAction}.
 */
final class SaveUrlActionTest extends TestCase
{
    private string $baseDir;

    protected function setUp(): void
    {
        $this->baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'act_' . bin2hex(random_bytes(6));
        mkdir($this->baseDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->baseDir);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $e;
            is_dir($p) ? $this->rrmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    private function action(): SaveUrlAction
    {
        return new SaveUrlAction(new SaveUrlService(new FileSystemUrlRepository($this->baseDir)));
    }

    private function request(array $body, ?ApiToken $token, string $username = 'alice'): ServerRequest
    {
        $req = (new ServerRequest('POST', '/users/' . $username . '/urls'))
            ->withBody(Stream::create(json_encode($body)))
            ->withAttribute('username', $username);
        if ($token !== null) {
            $req = $req->withAttribute('apiToken', $token);
        }
        return $req;
    }

    public function testReturns201OnNewUrl(): void
    {
        $response = $this->action()->handle(
            $this->request(['url' => 'https://example.com/foo'], new ApiToken('tok'))
        );

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $payload = json_decode((string)$response->getBody(), true);
        self::assertSame('Created', $payload['status']);
        self::assertSame(hash('sha256', 'https://example.com/foo'), $payload['hash']);
    }

    public function testReturns409OnDuplicate(): void
    {
        $action = $this->action();
        $action->handle($this->request(['url' => 'https://example.com/x'], new ApiToken('tok')));
        $response = $action->handle($this->request(['url' => 'https://example.com/x'], new ApiToken('tok')));

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('Already exists', json_decode((string)$response->getBody(), true)['status']);
    }

    public function testRejectsFileSchemeWithoutWriting(): void
    {
        $response = $this->action()->handle(
            $this->request(['url' => ' FiLe:///tmp/example '], new ApiToken('tok'))
        );
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Unsupported URI scheme', json_decode((string) $response->getBody(), true)['error']);
        self::assertSame([], glob($this->baseDir . '/*'));
    }

    public function testReturns400OnInvalidUrl(): void
    {
        $response = $this->action()->handle(
            $this->request(['url' => 'not a url'], new ApiToken('tok'))
        );
        self::assertSame(400, $response->getStatusCode());
    }

    public function testReturns400OnInvalidUsername(): void
    {
        // Username verbietet Pfad-/Steuerzeichen; Slash ist ungültig.
        $response = $this->action()->handle(
            $this->request(['url' => 'https://example.com'], new ApiToken('tok'), 'bad/user')
        );
        self::assertSame(400, $response->getStatusCode());
    }

    public function testReturns400OnInvalidJsonBody(): void
    {
        $req = (new ServerRequest('POST', '/users/alice/urls'))
            ->withBody(Stream::create('not-json'))
            ->withAttribute('username', 'alice')
            ->withAttribute('apiToken', new ApiToken('tok'));

        $response = $this->action()->handle($req);
        self::assertSame(400, $response->getStatusCode());
    }

    public function testReturns401WhenApiTokenAttributeMissing(): void
    {
        $response = $this->action()->handle(
            $this->request(['url' => 'https://example.com'], null)
        );
        self::assertSame(401, $response->getStatusCode());
    }
}
