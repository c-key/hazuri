<?php
declare(strict_types=1);

namespace App\Infrastructure\Archive;

final class WaybackHttpTransport
{
    private const MAX_RESPONSE_BYTES = 65536;

    /** @return array{int,?string,string} */
    public function __invoke(string $endpoint, ?string $body, #[\SensitiveParameter] ?string $authorization): array
    {
        $method = self::method($endpoint, $body !== null, $authorization !== null);
        $stream = @fopen($endpoint, 'rb', false, self::context($method, $body, $authorization));
        if ($stream === false) {
            throw new \RuntimeException('Wayback connection failed');
        }
        try {
            $metadata = stream_get_meta_data($stream);
            [$code, $retry] = self::responseHeaders($metadata['wrapper_data'] ?? []);
            if ($code < 200 || $code >= 300) {
                return [$code, $retry, ''];
            }
            return [$code, $retry, self::readBody($stream)];
        } finally {
            fclose($stream);
        }
    }

    private static function method(string $endpoint, bool $hasBody, bool $hasAuthorization): string
    {
        if ($hasBody && $hasAuthorization && $endpoint === 'https://web.archive.org/save') {
            return 'POST';
        }
        if (!$hasBody && !$hasAuthorization && str_starts_with($endpoint, 'https://archive.org/wayback/available?url=')) {
            return 'GET';
        }
        if (!$hasBody && $hasAuthorization && preg_match('~\Ahttps://web\.archive\.org/save/status/[A-Za-z0-9_-]{1,128}\z~', $endpoint) === 1) {
            return 'GET';
        }
        throw new \InvalidArgumentException('Unsupported Wayback endpoint');
    }

    /** @return resource */
    private static function context(string $method, ?string $body, #[\SensitiveParameter] ?string $authorization)
    {
        $headers = ['Accept: application/json', 'Connection: close'];
        if ($authorization !== null) {
            if (preg_match('/\ALOW [A-Za-z0-9_-]+:[A-Za-z0-9_-]+\z/', $authorization) !== 1) {
                throw new \InvalidArgumentException('Invalid Wayback credentials');
            }
            $headers[] = 'Authorization: ' . $authorization;
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        return stream_context_create([
            'http' => ['method' => $method, 'header' => $headers, 'content' => $body ?? '',
                'timeout' => 10, 'follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
    }

    /**
     * @param list<string> $lines
     * @return array{int, ?string}
     */
    private static function responseHeaders(array $lines): array
    {
        $code = 0;
        $retry = null;
        foreach ($lines as $line) {
            if (preg_match('~\AHTTP/\S+ ([0-9]{3})(?: |\z)~', $line, $match)) {
                $code = (int) $match[1];
                $retry = null;
            } elseif (strncasecmp($line, 'Retry-After:', 12) === 0) {
                $retry = trim(substr($line, 12));
            }
        }
        return [$code, $retry];
    }

    /** @param resource $stream */
    private static function readBody($stream): string
    {
        $response = @stream_get_contents($stream, self::MAX_RESPONSE_BYTES + 1);
        // Some stream wrappers (e.g. php://temp) omit the timeout flag.
        $metadata = stream_get_meta_data($stream) + ['timed_out' => false];
        if ($response === false || strlen($response) > self::MAX_RESPONSE_BYTES
            || !feof($stream) || $metadata['timed_out']) {
            throw new \RuntimeException('Incomplete or oversized Wayback response');
        }
        return $response;
    }
}
