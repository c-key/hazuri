<?php
declare(strict_types=1);

namespace App\Infrastructure\Http\Action;

use App\Application\SaveUrlService;
use App\Domain\Model\ApiToken;
use App\Domain\Model\Url;
use App\Domain\Model\Username;
use App\Infrastructure\Http\Response;
use InvalidArgumentException;
use Throwable;

/**
 * Primärer Adapter: HTTP-Endpoint zum Speichern einer URL.
 * Route: POST /users/{username}/urls
 * Body:  {"url": "https://example.com"}
 */
final class SaveUrlAction
{
    public function __construct(private SaveUrlService $service) {}

    public function handle(string $rawUsername, ApiToken $token, array $body): void
    {
        try {
            $username = new Username($rawUsername);
            $url      = new Url((string)($body['url'] ?? ''));
        } catch (InvalidArgumentException $e) {
            Response::json(400, ['error' => $e->getMessage()]);
            return;
        }

        try {
            $created = $this->service->save($username, $token, $url);
        } catch (Throwable $e) {
            Response::json(500, ['error' => 'Internal error']);
            return;
        }

        if (!$created) {
            Response::json(409, [
                'status'  => 'Already exists',
                'hash'    => $url->hash(),
            ]);
            return;
        }

        Response::json(201, [
            'status' => 'Created',
            'hash'   => $url->hash(),
        ]);
    }
}
