<?php
declare(strict_types=1);

namespace App\Domain\Port;

/** A verified HTTP 429 from the archive service, not a transport failure. */
final class ArchiveRateLimited extends \RuntimeException
{
    public function __construct(public readonly ?string $retryAfter = null)
    {
        parent::__construct('Archive service rate limited the request');
    }

    public function retryAt(int $now): int
    {
        $fallback = $now + 300;
        $value = trim($this->retryAfter ?? '');
        if (preg_match('/\A[0-9]+\z/', $value) === 1) {
            $seconds = (int) $value;
            return max($fallback, $now + min($seconds, PHP_INT_MAX - $now));
        }
        if (strlen($value) !== 29 || str_contains($value, "\0")) {
            return $fallback;
        }
        $date = \DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));
        return $date !== false && $date->format('D, d M Y H:i:s \G\M\T') === $value
            ? max($fallback, $date->getTimestamp()) : $fallback;
    }
}
