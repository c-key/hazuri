<?php
declare(strict_types=1);

namespace App\Infrastructure\Http\Middleware;

use App\Infrastructure\Security\ApiTokenAuthenticator;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 Middleware: prüft den `Authorization: Bearer <token>`-Header
 * gegen den {@see ApiTokenAuthenticator} und legt bei Erfolg das
 * authentifizierte `ApiToken` als Request-Attribut `apiToken` ab.
 *
 * Der zu prüfende Username wird aus dem Request-Attribut `username`
 * gelesen (von league/route per Routen-Platzhalter `{username}`
 * bereitgestellt).
 */
final class ApiTokenAuthMiddleware implements MiddlewareInterface
{
    public function __construct(private ApiTokenAuthenticator $auth) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $username = (string)($request->getAttribute('username') ?? '');

        // PSR-7 Header sind arrays; ApiTokenAuthenticator erwartet string-Map.
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }

        $token = $this->auth->authenticate($headers, $username);
        if ($token === null) {
            $body = json_encode(['error' => 'Unauthorized'], JSON_THROW_ON_ERROR);
            return (new Response(401, ['Content-Type' => 'application/json'], $body));
        }

        return $handler->handle($request->withAttribute('apiToken', $token));
    }
}
