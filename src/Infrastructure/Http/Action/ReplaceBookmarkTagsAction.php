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

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $headers = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'];
        $context = $request->getAttribute(CollectionAuthMiddleware::class);
        if (!$context instanceof CollectionContext) {
            return new Response(401, $headers, '{}');
        }
        $raw = \App\Infrastructure\Http\RequestBodyReader::read($request->getBody());
        if (is_int($raw)) {
            return new Response($raw, $headers, '{}');
        }
        $body = json_decode($raw, false, 4);
        if (!$body instanceof \stdClass) {
            return new Response(400, $headers, '{}');
        }
        $value = $body->url ?? null;
        $tagValues = $body->tags ?? null;
        if (!is_string($value) || !is_array($tagValues)) {
            return new Response(400, $headers, '{}');
        }
        try {
            $url = new Url($value);
            $tags = new BookmarkTags($tagValues);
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
