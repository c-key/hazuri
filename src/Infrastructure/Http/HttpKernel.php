<?php
declare(strict_types=1);

namespace App\Infrastructure\Http;

use League\Route\Http\Exception\MethodNotAllowedException;
use League\Route\Http\Exception\NotFoundException;
use League\Route\Router;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7Server\ServerRequestCreator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Primärer HTTP-Dispatcher (Composition Root für den Request-Lifecycle).
 *
 * Kapselt das Zusammenspiel von PSR-7 ServerRequest-Erzeugung,
 * PSR-15 Routing (league/route) und dem SAPI-Emitter.
 * Alle Abhängigkeiten werden per Konstruktor-DI hereingereicht.
 */
final class HttpKernel
{
    public function __construct(
        private readonly Psr17Factory         $psr17,
        private readonly ServerRequestCreator $requestCreator,
        private readonly Router               $router,
        private readonly SapiEmitter          $responseSender,
    ) {
    }

    /**
     * Erzeugt den Request aus den Globals, dispatcht ihn und emittiert die Response.
     */
    public function run(): void
    {
        $request  = $this->requestCreator->fromGlobals();
        $response = $this->dispatch($request);
        $this->responseSender->send($response);
    }

    private function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        try {
            return $this->router->dispatch($request);
        } catch (NotFoundException) {
            return $this->jsonError(404, 'Not found');
        } catch (MethodNotAllowedException) {
            return $this->jsonError(405, 'Method not allowed');
        }
    }

    private function jsonError(int $status, string $message): ResponseInterface
    {
        return $this->psr17->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->psr17->createStream(json_encode(['error' => $message])));
    }
}
