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
        $headers = $response->getHeaders();
        self::validateHeaders($headers);

        http_response_code($response->getStatusCode());
        if (!$response->hasHeader('Content-Type')) {
            header('Content-Type: text/plain; charset=utf-8');
        }
        foreach ($headers as $name => $values) {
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

    /** @param array<array-key, string[]> $headers */
    private static function validateHeaders(array $headers): void
    {
        foreach ($headers as $name => $values) {
            if (preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', (string) $name) !== 1) {
                throw new \UnexpectedValueException('Invalid response header name');
            }
            foreach ($values as $value) {
                if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) !== 0) {
                    throw new \UnexpectedValueException('Invalid response header value');
                }
            }
        }
    }
}
