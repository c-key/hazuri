<?php
declare(strict_types=1);

namespace App\Infrastructure\Http;

use Psr\Http\Message\ResponseInterface;

/**
 * Sekundärer Adapter: gibt eine PSR-7 {@see ResponseInterface} an die
 * PHP-SAPI aus (Status-Code, Header, Body).
 *
 * Bewusst schlank gehalten (KISS) – keine zusätzliche Emitter-Library.
 *
 * todo: responseSender besser bennenen
 */
final class ResponseSender
{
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
