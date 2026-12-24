<?php
declare(strict_types=1);

namespace App\Application;

use App\Domain\Model\ArchiveCandidate;
use App\Domain\Port\BookmarkArchiveClient;
use App\Infrastructure\Persistence\Sqlite\ArchiveJobs;

final readonly class ProcessArchiveJob
{
    public function __construct(
        private ArchiveJobs $jobs,
        private BookmarkArchiveClient $client,
        private int $maxAgeDays = 30,
    ) {
        if ($maxAgeDays < 1 || $maxAgeDays > 3650) {
            throw new \InvalidArgumentException('Archive freshness must be between 1 and 3650 days');
        }
    }

    /** Process at most one explicitly queued job. Never retry an uncertain submission. */
    public function runOne(?\DateTimeImmutable $now = null): bool
    {
        $job = $this->jobs->claim();
        if ($job === null) {
            return false;
        }
        if (!$job['matches'] || !ArchiveCandidate::allows($job['url'])) {
            $this->jobs->finish($job['id'], null, blocked: true);
            return true;
        }
        $utc = new \DateTimeZone('UTC');
        $now ??= new \DateTimeImmutable('now', $utc);
        $now = $now->setTimezone($utc);
        try {
            $latest = $this->client->latestCapture($job['url']);
            $date = $latest === null ? null : self::captureDate($latest);
            if ($latest !== null && ($date === null || $date > $now)) {
                throw new \UnexpectedValueException('Invalid archive lookup timestamp');
            }
        } catch (\Exception) {
            // An unavailable or malformed lookup is not evidence that no snapshot exists.
            $this->jobs->finish($job['id'], null);
            return true;
        }
        if ($date !== null && $date >= $now->sub(new \DateInterval('P' . $this->maxAgeDays . 'D'))) {
            $this->jobs->finish($job['id'], $latest);
            return true;
        }
        try {
            $timestamp = $this->client->capture($job['url']);
        } catch (\Exception) {
            // A timeout may happen after the archive accepts the request.
            $timestamp = null;
        }
        $this->jobs->finish($job['id'], $timestamp !== null && self::captureDate($timestamp) !== null ? $timestamp : null);
        return true;
    }

    private static function captureDate(string $timestamp): ?\DateTimeImmutable
    {
        if (preg_match('/\A[0-9]{14}\z/', $timestamp) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!YmdHis', $timestamp, new \DateTimeZone('UTC'));
        return $date !== false && $date->format('YmdHis') === $timestamp ? $date : null;
    }
}
