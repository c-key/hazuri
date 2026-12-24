<?php
declare(strict_types=1);

namespace App\Domain\Port;

interface BookmarkArchiveClient
{
    /** Return the 14-digit capture timestamp, or null if no capture could be confirmed. */
    public function capture(string $url): ?string;
}
