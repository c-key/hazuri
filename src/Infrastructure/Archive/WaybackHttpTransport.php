<?php
declare(strict_types=1);

namespace App\Infrastructure\Archive;

final class WaybackHttpTransport
{
    /** @return array{int,?string,string} */
    public function __invoke(string $endpoint, ?string $body, #[\SensitiveParameter] ?string $authorization): array
    {
        $lookup = $body === null && $authorization === null && str_starts_with($endpoint, 'https://archive.org/wayback/available?url=');
        $save = $body !== null && $authorization !== null && $endpoint === 'https://web.archive.org/save';
        $poll = $body === null && $authorization !== null && preg_match('~\Ahttps://web\.archive\.org/save/status/[A-Za-z0-9_-]{1,128}\z~', $endpoint) === 1;
        if (!$lookup && !$save && !$poll) {
            throw new \InvalidArgumentException('Unsupported Wayback endpoint');
        }
        if ($authorization !== null && !preg_match('/\ALOW [A-Za-z0-9_-]+:[A-Za-z0-9_-]+\z/', $authorization)) {
            throw new \InvalidArgumentException('Invalid Wayback credentials');
        }
        $headers = ['Accept: application/json', 'Connection: close'];
        if ($authorization !== null) {
            $headers[] = 'Authorization: ' . $authorization;
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $context = stream_context_create([
            'http' => ['method' => $save ? 'POST' : 'GET', 'header' => $headers, 'content' => $body ?? '',
                'timeout' => 10, 'follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $stream = @fopen($endpoint, 'rb', false, $context);
        if ($stream === false) {
            throw new \RuntimeException('Wayback connection failed');
        }
        try {
            $metadata = stream_get_meta_data($stream);
            $code = 0;
            $retry = null;
            foreach ($metadata['wrapper_data'] ?? [] as $line) {
                if (preg_match('~\AHTTP/\S+ ([0-9]{3})(?: |\z)~', $line, $match)) {
                    $code = (int) $match[1];
                    $retry = null;
                } elseif (strncasecmp($line, 'Retry-After:', 12) === 0) {
                    $retry = trim(substr($line, 12));
                }
            }
            if ($code === 429 || $code < 200 || $code >= 300) {
                return [$code, $retry, ''];
            }
            $response = @stream_get_contents($stream, 65537);
            if ($response === false || !feof($stream) || stream_get_meta_data($stream)['timed_out']) {
                throw new \RuntimeException('Incomplete Wayback response');
            }
            return [$code, $retry, $response];
        } finally {
            fclose($stream);
        }
    }
}
