<?php
declare(strict_types=1);

namespace App\Infrastructure\Http\Action;

use App\Application\ImportUrlsService;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Primärer Adapter: PSR-15 RequestHandler zum Importieren aller lokal
 * gespeicherten URL-Dateien **aller** User in die pro-User SQLite-DBs.
 *
 * Route: POST /import
 */
final class ImportUrlsAction implements RequestHandlerInterface
{
    public function __construct(private ImportUrlsService $service) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $stats = $this->service->import();
        } catch (Throwable) {
            return $this->json(500, ['error' => 'Internal error']);
        }

        return $this->json(200, ['status' => 'Imported'] + $stats);
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function json(int $status, array $payload): ResponseInterface
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }
}
