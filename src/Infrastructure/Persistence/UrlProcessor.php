<?php
declare(strict_types=1);
namespace App\Infrastructure\Persistence;

final class UrlProcessor
{
    public function parse(string $url): UriParts
    {
        $parts = parse_url($url);
        if (!$parts || !isset($parts['scheme'])) {
            throw new \InvalidArgumentException('Malformed URI');
        }
        return new UriParts(strtolower($parts['scheme']),
            isset($parts['host']) ? strtolower($parts['host']) : null,
            $parts['port'] ?? null, $parts['path'] ?? null,
            $parts['query'] ?? null, $parts['fragment'] ?? null);
    }
}
