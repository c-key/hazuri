<?php
declare(strict_types=1);

namespace App\Infrastructure\Http\Action;

use App\Domain\Model\{Username, ApiToken, CollectionContext};
use App\Infrastructure\Http\Middleware\CollectionAuthMiddleware;
use App\Infrastructure\Persistence\Sqlite\Query\SearchUris;
use Nyholm\Psr7\Response;
use Psr\Http\Message\{ServerRequestInterface, ResponseInterface};
use Psr\Http\Server\RequestHandlerInterface;

final readonly class SearchAction implements RequestHandlerInterface
{
    public function __construct(
        private SearchUris $search,
        private bool $collectionMode = false,
        private bool $archiveDispatchEnabled = false,
    ) {}

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $headers = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'];
        $token = $this->collectionMode ? null : $request->getAttribute('apiToken');
        $context = $this->collectionMode ? $request->getAttribute(CollectionAuthMiddleware::class) : null;
        if ($this->collectionMode ? !($context instanceof CollectionContext) : !($token instanceof ApiToken)) {
            return new Response(401, $headers, '{}');
        }
        $query = $request->getHeaderLine('X-Search');
        $page = $request->getHeaderLine('X-Page');
        if ($page === '') {
            $page = '1';
        }
        $text = rawurldecode($query);
        if (!preg_match('/^[1-9][0-9]{0,5}$/D', $page) || strlen($query) > 1024
            || !mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $text)) {
            return new Response(400, $headers, '{}');
        }
        $details = $request->getHeaderLine('X-Bookmark-Details') === '1';
        try {
            $rows = $this->collectionMode
                ? $this->search->pageForCollection($context, $text, (int) $page, $details)
                : $this->search->page(new Username((string) $request->getAttribute('username')), $token, $text, (int) $page, $details);
            return new Response(200, $headers, json_encode([
                ...($this->collectionMode && $details && $this->archiveDispatchEnabled ? ['archiveDispatchEnabled' => true] : []),
                'items' => array_slice($rows, 0, 25), 'more' => count($rows) > 25,
            ], JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            return new Response(503, $headers, '{"error":"Search unavailable"}');
        }
    }
}
