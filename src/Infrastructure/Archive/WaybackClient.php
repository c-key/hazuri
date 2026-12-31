<?php
declare(strict_types=1);

namespace App\Infrastructure\Archive;

use App\Domain\Model\ArchiveCandidate;
use App\Domain\Port\{ArchiveRateLimited, BookmarkArchiveClient};

/** Save Page Now transport. Never follows redirects or fetches a bookmark directly. */
final readonly class WaybackClient implements BookmarkArchiveClient
{
    /** @param \Closure(string, ?string, ?string): array{int,?string,string} $request */
    public function __construct(
        #[\SensitiveParameter] private string $authorization,
        private \Closure $request,
        private int $pollLimit = 5,
        private ?\Closure $wait = null,
    ) {
        if (!preg_match('/\ALOW [A-Za-z0-9_-]+:[A-Za-z0-9_-]+\z/', $authorization) || $pollLimit < 1 || $pollLimit > 20) {
            throw new \InvalidArgumentException('Invalid Wayback configuration');
        }
    }

    #[\Override]
    public function latestCapture(string $url): ?string
    {
        self::requireCandidate($url);
        $data = $this->json('https://archive.org/wayback/available?url=' . rawurlencode($url));
        $snapshots = $data->archived_snapshots ?? null;
        if (($data->url ?? null) !== $url || !$snapshots instanceof \stdClass) {
            throw new \UnexpectedValueException('Invalid Wayback lookup response');
        }
        if (get_object_vars($snapshots) === []) {
            return null;
        }
        $closest = $snapshots->closest ?? null;
        $timestamp = $closest->timestamp ?? null;
        if (($closest->available ?? null) !== true || ($closest->status ?? null) !== '200'
            || !self::timestamp($timestamp)
            || !in_array($closest->url ?? null, [
                "https://web.archive.org/web/$timestamp/$url", "http://web.archive.org/web/$timestamp/$url",
            ], true)) {
            throw new \UnexpectedValueException('Wayback lookup did not confirm the exact bookmark');
        }
        return $timestamp;
    }

    #[\Override]
    public function capture(string $url): ?string
    {
        self::requireCandidate($url);
        $submission = $this->json('https://web.archive.org/save', http_build_query(['url' => $url]), $this->authorization);
        $job = $submission->job_id ?? null;
        if (!is_string($job) || preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $job) !== 1) {
            return null;
        }
        for ($i = 0; $i < $this->pollLimit; ++$i) {
            if ($this->wait === null) {
                sleep(5);
            } else {
                ($this->wait)();
            }
            $status = $this->json('https://web.archive.org/save/status/' . $job, authorization: $this->authorization);
            if (isset($status->job_id) && $status->job_id !== $job) {
                return null;
            }
            if (($status->status ?? null) === 'success') {
                $timestamp = $status->timestamp ?? null;
                return ($status->original_url ?? null) === $url && self::timestamp($timestamp) ? $timestamp : null;
            }
            if (($status->status ?? null) !== 'pending') {
                return null;
            }
        }
        return null;
    }

    private static function timestamp(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9]{14}\z/', $value) === 1;
    }

    private static function requireCandidate(string $url): void
    {
        if (!ArchiveCandidate::allows($url)) {
            throw new \InvalidArgumentException('Ineligible Wayback URL');
        }
    }

    private function json(string $endpoint, ?string $body = null, ?string $authorization = null): \stdClass
    {
        [$status, $retryAfter, $response] = ($this->request)($endpoint, $body, $authorization);
        if ($status === 429) {
            throw new ArchiveRateLimited($retryAfter);
        }
        if ($status < 200 || $status >= 300 || strlen($response) > 65536) {
            throw new \RuntimeException('Wayback request did not return a usable response');
        }
        $data = json_decode($response, false, 16, JSON_THROW_ON_ERROR);
        if (!$data instanceof \stdClass) {
            throw new \UnexpectedValueException('Invalid Wayback response');
        }
        return $data;
    }
}
