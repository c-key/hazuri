<?php
declare(strict_types=1);

namespace App\Domain\Port;

interface BookmarkArchiveClient
{
    /** A verified HTTP 429 must be reported as ArchiveRateLimited, not as a miss.
     *  Return the newest confirmed capture for this exact URL, or null if none exists.
     *  Throw if the lookup could not be completed or verified.
     */
    public function latestCapture(string $url): ?string;

    /** Return the timestamp confirmed for this specific submission and exact URL, or null.
     *  Report a verified HTTP 429 as ArchiveRateLimited so other jobs can pause.
     */
    public function capture(string $url): ?string;
}
