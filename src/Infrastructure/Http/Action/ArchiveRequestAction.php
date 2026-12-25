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
        $stream = $request->getBody();
        $raw = '';
        while (!$stream->eof()) {
            $chunk = $stream->read(16385 - strlen($raw));
            if ($chunk === '' && !$stream->eof()) {
                return new Response(400, $headers, '{}');
            }
            $raw .= $chunk;
            if (strlen($raw) > 16384) {
                return new Response(413, $headers, '{}');
            }
        }
        $body = json_decode($raw, false, 4);
        $pending = $body->pending ?? null;
        $confirmation = $this->dispatch ? 'confirmedSend' : 'confirmedPublic';
        if (!$body instanceof \stdClass || !is_string($body->url ?? null) || !is_bool($pending)
            || ($pending && ($body->{$confirmation} ?? null) !== true)) {
            return new Response(400, $headers, '{}');
        }
        try {
            $url = new Url($body->url);
        } catch (\InvalidArgumentException) {
            return new Response(400, $headers, '{}');
        }
        if ($pending && !ArchiveCandidate::allows($url->value())) {
            return new Response(400, $headers, '{}');
        }
        try {
            if ($this->dispatch) {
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
            $state = $this->store->setArchiveRequest($context->collectionId, $url, $pending);
        } catch (\Throwable) {
            return new Response(503, $headers, '{}');
        }
        return $state === null ? new Response(404, $headers, '{}')
            : new Response(200, $headers, $state ? '{"pending":true}' : '{"pending":false}');
    }
}
