<?php
declare(strict_types=1);

namespace App\Infrastructure\Http\Action;

use App\Application\SaveUrlService;
use App\Domain\Model\ApiToken;
use App\Domain\Model\CollectionContext;
use App\Domain\Port\CollectionInbox;
use App\Infrastructure\Http\Middleware\CollectionAuthMiddleware;
use App\Domain\Model\Url;
use App\Domain\Model\Username;
use InvalidArgumentException;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Primärer Adapter: PSR-15 RequestHandler zum Speichern einer URL.
 * Route: POST /users/{username}/urls
 * Body:  {"url": "https://example.com"}
 *
 * Erwartet die Request-Attribute `username` (von league/route gesetzt)
 * und `apiToken` (von {@see \App\Infrastructure\Http\Middleware\ApiTokenAuthMiddleware} gesetzt).
 */
final class SaveUrlAction implements RequestHandlerInterface
{
    public function __construct(private SaveUrlService $service, private ?CollectionInbox $collectionInbox = null) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $rawUsername = (string)($request->getAttribute('username') ?? '');
        $token       = $request->getAttribute('apiToken');
        $context = $request->getAttribute(CollectionAuthMiddleware::class);
        $collectionMode = $this->collectionInbox !== null;
        if ($collectionMode ? !($context instanceof CollectionContext) : !($token instanceof ApiToken)) {
            return $this->json(401, ['error' => 'Unauthorized']);
        }

        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $raw = '';
        while (!$stream->eof()) {
            $chunk = $stream->read(16385 - strlen($raw));
            if ($chunk === '' && !$stream->eof()) {
                return $this->json(400, ['error' => 'Incomplete body']);
            }
            $raw .= $chunk;
            if (strlen($raw) > 16384) {
                return $this->json(413, ['error' => 'Body too large']);
            }
        }
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            return $this->json(400, ['error' => 'Invalid JSON body']);
        }

        $input = $body['url'] ?? null;
        if (!is_string($input)) {
            return $this->json(400, ['error' => 'Invalid URL']);
        }
        if (($error = Url::validate($input)) !== null) {
            return $this->json(400, ['error' => $error->value]);
        }
        try {
            $username = $collectionMode ? null : new Username($rawUsername);
            $url = new Url($input);
            $title = null;
            if (isset($body['title'])) {
                if (!$collectionMode || !is_string($body['title'])) {
                    return $this->json(400, ['error' => 'Invalid bookmark title']);
                }
                $title = new \App\Domain\Model\BookmarkTitle($body['title']);
            }
        } catch (InvalidArgumentException $e) {
            return $this->json(400, ['error' => $e->getMessage()]);
        }

        try {
            $created = $collectionMode
                ? $this->collectionInbox->saveForCollection($context, $url, $title)
                : $this->service->save($username, $token, $url);
        } catch (Throwable) {
            return $this->json(500, ['error' => 'Internal error']);
        }

        return $created->fold(
            fn(Url $saved): ResponseInterface => $this->json(201, ['status' => 'Created', 'hash' => $saved->hash()]),
            fn(\App\Domain\Port\DuplicateUrl $duplicate): ResponseInterface => $this->json(409, ['status' => 'Already exists', 'hash' => $url->hash()]),
        );
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function json(int $status, array $payload): ResponseInterface
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    }
}
