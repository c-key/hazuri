<?php
declare(strict_types=1);

namespace App\Infrastructure\Http;

use Psr\Http\Message\ResponseInterface;

/**
 * Sekundärer Adapter: sendet eine PSR-7 {@see ResponseInterface} über die
 * PHP-SAPI an den Client (Status-Code, Header, Body).
 *
 * Bewusst schlank gehalten (KISS) – keine zusätzliche Emitter-Library.
 */
final class ResponseSender implements SapiEmitter
{
    #[\Override]
    public function send(ResponseInterface $response): void
    {
        http_response_code($response->getStatusCode());
        foreach ($response->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                header(sprintf('%s: %s', $name, $value), false);
            }
        }
        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        echo $body->getContents();
    }
}
