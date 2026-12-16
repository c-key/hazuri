<?php
declare(strict_types=1);

namespace App\Infrastructure\Http\Action;

use App\Domain\Model\{Username, ApiToken};
use App\Infrastructure\Persistence\Sqlite\Query\SearchUris;
use Nyholm\Psr7\Response;
use Psr\Http\Message\{ServerRequestInterface, ResponseInterface};
use Psr\Http\Server\RequestHandlerInterface;

final readonly class SearchAction implements RequestHandlerInterface
{
    public function __construct(private SearchUris $search) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $headers = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'];
        $token = $request->getAttribute('apiToken');
        if (!$token instanceof ApiToken) {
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
        try {
            $user = new Username((string) $request->getAttribute('username'));
            $rows = $this->search->page($user, $token, $text, (int) $page);
            return new Response(200, $headers, json_encode([
                'items' => array_slice($rows, 0, 25), 'more' => count($rows) > 25,
            ], JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            return new Response(503, $headers, '{"error":"Search unavailable"}');
        }
    }
}
