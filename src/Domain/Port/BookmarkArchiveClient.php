<?php
declare(strict_types=1);

namespace App\Domain\Port;

interface BookmarkArchiveClient
{
    /** Return the newest confirmed capture for this exact URL, or null if none exists.
     *  Throw if the lookup could not be completed or verified.
     */
    public function latestCapture(string $url): ?string;

    /** Return the timestamp confirmed for this specific submission and exact URL, or null. */
    public function capture(string $url): ?string;
}
