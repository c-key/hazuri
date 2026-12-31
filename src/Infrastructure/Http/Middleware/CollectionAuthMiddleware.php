<?php
declare(strict_types=1);

namespace App\Infrastructure\Http\Middleware;

use App\Application\ResolveCollectionContext;
use App\Domain\Model\{ApiToken, Username};
use InvalidArgumentException;
use Nyholm\Psr7\Response;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\{MiddlewareInterface, RequestHandlerInterface};
use RuntimeException;

final readonly class CollectionAuthMiddleware implements MiddlewareInterface
{
    public function __construct(private ResolveCollectionContext $resolver) {}

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $headers = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'];
        $authorization = $request->getHeader('Authorization');
        $context = null;
        if (count($authorization) === 1 && strncasecmp($authorization[0], 'Bearer ', 7) === 0) {
            $bearer = substr($authorization[0], 7);
            // Generated tokens are hex; also accept historical bearer syntax for future migration.
            if (strlen($bearer) <= 512 && preg_match('/\A[A-Za-z0-9._~+\/-]+=*\z/', $bearer) === 1) {
                try {
                    $context = $this->resolver->resolve(new Username((string) $request->getAttribute('username')), new ApiToken($bearer));
                } catch (InvalidArgumentException) {
                    // Invalid credentials.
                } catch (RuntimeException) {
                    return new Response(503, $headers, '{"error":"Authentication unavailable"}');
                }
            }
        }
        if ($context === null) {
            return new Response(401, $headers, '{"error":"Unauthorized"}');
        }
        return $handler->handle($request->withoutHeader('Authorization')->withoutAttribute('apiToken')->withAttribute(CollectionAuthMiddleware::class, $context));
    }
}
