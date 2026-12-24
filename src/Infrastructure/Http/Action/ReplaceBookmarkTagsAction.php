<?php
declare(strict_types=1);

namespace App\Infrastructure\Http\Action;

use App\Domain\Model\{BookmarkTags, CollectionContext, Url};
use App\Infrastructure\Http\Middleware\CollectionAuthMiddleware;
use App\Infrastructure\Persistence\SqliteUrlStore;
use Nyholm\Psr7\Response;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;

final readonly class ReplaceBookmarkTagsAction implements RequestHandlerInterface
{
    public function __construct(private SqliteUrlStore $store) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $headers = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'];
        $context = $request->getAttribute(CollectionAuthMiddleware::class);
        if (!$context instanceof CollectionContext) {
            return new Response(401, $headers, '{}');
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
        if (!$body instanceof \stdClass || !is_string($body->url ?? null) || !is_array($body->tags ?? null)) {
            return new Response(400, $headers, '{}');
        }
        try {
            $url = new Url($body->url);
            $tags = new BookmarkTags($body->tags);
        } catch (\InvalidArgumentException) {
            return new Response(400, $headers, '{}');
        }
        try {
            if (!$this->store->replaceCollectionTags($context->collectionId, $url, $tags)) {
                return new Response(404, $headers, '{}');
            }
        } catch (\Throwable) {
            return new Response(503, $headers, '{}');
        }
        return new Response(200, $headers, json_encode(['tags' => $tags->values], JSON_THROW_ON_ERROR));
    }
}
