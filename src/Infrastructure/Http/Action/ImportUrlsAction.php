<?php
declare(strict_types=1);

namespace App\Infrastructure\Http\Action;

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** @deprecated Fail closed for stale compiled containers. Import is CLI only. */
final class ImportUrlsAction implements RequestHandlerInterface
{
    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(404);
    }
}
