<?php
declare(strict_types=1);

namespace App\Application;

/** Inbox entries are regular files published by rename inside private storage. */
final class InboxEntryFile
{
    public static function modificationTime(string $path): ?int
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
            return null;
        }
        return $stat['mtime'];
    }
}
