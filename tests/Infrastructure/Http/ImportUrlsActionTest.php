<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Http;

use App\Infrastructure\Http\Action\ImportUrlsAction;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class ImportUrlsActionTest extends TestCase
{
    public function testLegacyHandlerRemainsDisabled(): void
    {
        $request = new ServerRequest('POST', '/import', ['Content-Type' => 'application/json'], '{"urls":["https://example.test/"]}');

        $response = (new ImportUrlsAction())->handle($request);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
    }
}
