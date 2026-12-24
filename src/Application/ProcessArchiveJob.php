<?php
declare(strict_types=1);

namespace App\Application;

use App\Domain\Model\ArchiveCandidate;
use App\Domain\Port\BookmarkArchiveClient;
use App\Infrastructure\Persistence\Sqlite\ArchiveJobs;

final readonly class ProcessArchiveJob
{
    public function __construct(private ArchiveJobs $jobs, private BookmarkArchiveClient $client) {}

    /** Process at most one explicitly queued job. Never retry an uncertain submission. */
    public function runOne(): bool
    {
        $job = $this->jobs->claim();
        if ($job === null) {
            return false;
        }
        if (!$job['matches'] || !ArchiveCandidate::allows($job['url'])) {
            $this->jobs->finish($job['id'], null, blocked: true);
            return true;
        }
        try {
            $timestamp = $this->client->capture($job['url']);
        } catch (\Exception) {
            // A timeout may happen after the archive accepts the request.
            $timestamp = null;
        }
        $this->jobs->finish($job['id'], $timestamp);
        return true;
    }
}
