<?php
declare(strict_types=1);

namespace App\Application;

use App\Domain\Model\ArchiveCandidate;
use App\Domain\Port\{ArchiveRateLimited, BookmarkArchiveClient};
use App\Infrastructure\Persistence\Sqlite\{ArchiveJobs, ArchiveThrottle};

final readonly class ProcessArchiveJob
{
    public function __construct(
        private ArchiveJobs $jobs,
        private BookmarkArchiveClient $client,
        private ArchiveThrottle $throttle,
        private int $maxAgeDays = 30,
    ) {
        if ($maxAgeDays < 1 || $maxAgeDays > 3650) {
            throw new \InvalidArgumentException('Archive freshness must be between 1 and 3650 days');
        }
    }

    /** Process at most one explicitly queued job. Never retry an uncertain submission. */
    public function runOne(?\DateTimeImmutable $now = null): bool
    {
        $utc = new \DateTimeZone('UTC');
        $clock = static fn (): \DateTimeImmutable => ($now ?? new \DateTimeImmutable('now', $utc))->setTimezone($utc);
        if (!$this->throttle->ready($clock()->getTimestamp())) {
            return false;
        }
        $job = $this->jobs->claim();
        if ($job === null) {
            return false;
        }
        if (!$job['matches'] || !ArchiveCandidate::allows($job['url'])) {
            $this->jobs->finish($job['id'], null, blocked: true);
            return true;
        }
        return $this->processClaim($job['id'], $job['url'], $clock);
    }

    /** @param \Closure(): \DateTimeImmutable $clock */
    private function processClaim(int $id, string $url, \Closure $clock): bool
    {
        try {
            $freshCapture = $this->findFreshCapture($url, $clock);
        } catch (ArchiveRateLimited $limited) {
            $this->throttle->pauseUntil($limited->retryAt($clock()->getTimestamp()));
            $this->jobs->defer($id);
            return false;
        } catch (\Exception) {
            // An unavailable or malformed lookup is not evidence that no snapshot exists.
            $this->jobs->finish($id, null);
            return true;
        }
        if ($freshCapture !== null) {
            $this->jobs->finish($id, $freshCapture);
            return true;
        }
        if (!$this->throttle->reserveCapture($clock()->getTimestamp())) {
            $this->jobs->defer($id);
            return false;
        }
        $this->jobs->finish($id, $this->submitCapture($url, $clock));
        return true;
    }

    /** @param \Closure(): \DateTimeImmutable $clock */
    private function findFreshCapture(string $url, \Closure $clock): ?string
    {
        $latest = $this->client->latestCapture($url);
        $checkedAt = $clock();
        if ($latest === null) {
            return null;
        }
        $date = self::captureDate($latest);
        if ($date === null || $date > $checkedAt) {
            throw new \UnexpectedValueException('Invalid archive lookup timestamp');
        }
        $cutoff = $checkedAt->sub(new \DateInterval('P' . $this->maxAgeDays . 'D'));
        return $date >= $cutoff ? $latest : null;
    }

    /** @param \Closure(): \DateTimeImmutable $clock */
    private function submitCapture(string $url, \Closure $clock): ?string
    {
        try {
            $timestamp = $this->client->capture($url);
        } catch (ArchiveRateLimited $limited) {
            $this->throttle->pauseUntil($limited->retryAt($clock()->getTimestamp()));
            // Without a provider guarantee, do not replay a submitted capture.
            return null;
        } catch (\Exception) {
            // A timeout may happen after the archive accepts the request.
            return null;
        }
        return $timestamp !== null && self::captureDate($timestamp) !== null ? $timestamp : null;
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
