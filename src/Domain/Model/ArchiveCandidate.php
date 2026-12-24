<?php
declare(strict_types=1);

namespace App\Domain\Model;

/** A conservative first check, not a proof of public reachability. */
final class ArchiveCandidate
{
    public static function allows(string $url): bool
    {
        $parts = parse_url($url);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['port'])) {
            return false;
        }
        $host = strtolower($parts['host'] ?? '');
        return preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/D', $host) === 1
            && !preg_match('/\.(?:localhost|local|internal|intranet|lan|home|corp|test|invalid|example|onion|arpa)\z/D', $host);
    }
}
