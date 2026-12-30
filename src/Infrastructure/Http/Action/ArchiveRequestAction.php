<?php
declare(strict_types=1);

namespace App\Infrastructure\Http\Action;

use App\Domain\Model\{ArchiveCandidate, CollectionContext, Url};
use App\Infrastructure\Http\Middleware\CollectionAuthMiddleware;
use App\Infrastructure\Persistence\SqliteUrlStore;
use Nyholm\Psr7\Response;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;

final readonly class ArchiveRequestAction implements RequestHandlerInterface
{
    public function __construct(private SqliteUrlStore $store, private bool $dispatch = false) {}

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $headers = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'];
        $context = $request->getAttribute(CollectionAuthMiddleware::class);
        if (!$context instanceof CollectionContext) {
            return new Response(401, $headers, '{}');
        }
        if (strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'), 2)[0])) !== 'application/json') {
            return new Response(415, $headers, '{}');
        }
        $raw = \App\Infrastructure\Http\RequestBodyReader::read($request->getBody());
        if (is_int($raw)) {
            return new Response($raw, $headers, '{}');
        }
        $input = $this->parseRequest($raw);
        if ($input === null) {
            return new Response(400, $headers, '{}');
        }
        [$url, $pending] = $input;
        try {
            if ($this->dispatch) {
                return $this->updateDispatch($context, $url, $pending, $headers);
            }
            $state = $this->store->setArchiveRequest($context->collectionId, $url, $pending);
        } catch (\Throwable) {
            return new Response(503, $headers, '{}');
        }
        return $state === null ? new Response(404, $headers, '{}')
            : new Response(200, $headers, $state ? '{"pending":true}' : '{"pending":false}');
    }

    /** @return array{Url, bool}|null */
    private function parseRequest(string $raw): ?array
    {
        $body = json_decode($raw, false, 4);
        if (!$body instanceof \stdClass) {
            return null;
        }
        $value = $body->url ?? null;
        $pending = $body->pending ?? null;
        $confirmation = $this->dispatch ? 'confirmedSend' : 'confirmedPublic';
        if (!is_string($value) || !is_bool($pending) || ($pending && ($body->{$confirmation} ?? null) !== true)) {
            return null;
        }
        try {
            $url = new Url($value);
        } catch (\InvalidArgumentException) {
            return null;
        }
        return $pending && !ArchiveCandidate::allows($url->value()) ? null : [$url, $pending];
    }

    /** @param array<string, string> $headers */
    private function updateDispatch(CollectionContext $context, Url $url, bool $pending, array $headers): ResponseInterface
    {
        $jobs = $this->store->archiveJobs($context->collectionId);
        if ($jobs === null) {
            return new Response(404, $headers, '{}');
        }
        $changed = $pending ? $jobs->enqueue($url) : $jobs->cancel($url);
        if (!$changed) {
            return new Response(409, $headers, '{}');
        }
        return new Response(200, $headers, $pending ? '{"queued":true}' : '{"queued":false}');
    }
}
