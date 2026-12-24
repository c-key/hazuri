<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence\Sqlite;

use PDO;

/** All collections using the same account must share one private SQLite database. */
final readonly class ArchiveThrottle
{
    public function __construct(private PDO $db, private int $minimumCaptureInterval = 60)
    {
        if ($minimumCaptureInterval < 1 || $minimumCaptureInterval > 86400) {
            throw new \InvalidArgumentException('Invalid capture interval');
        }
        $db->exec('CREATE TABLE IF NOT EXISTS archive_throttle (
            id INTEGER PRIMARY KEY CHECK(id = 1), capture_after INTEGER NOT NULL, pause_until INTEGER NOT NULL)');
        $db->exec('INSERT OR IGNORE INTO archive_throttle VALUES (1, 0, 0)');
    }

    /** Check before a lookup to avoid repeatedly querying for a job that cannot proceed. */
    public function ready(int $now): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM archive_throttle WHERE id = 1 AND capture_after <= :now AND pause_until <= :now');
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }

    public function reserveCapture(int $now): bool
    {
        if ($this->db->inTransaction()) {
            throw new \LogicException('Capture reservation must commit before transmission');
        }
        $stmt = $this->db->prepare('UPDATE archive_throttle SET capture_after = :next
            WHERE id = 1 AND capture_after <= :now AND pause_until <= :now');
        $stmt->bindValue(':next', $now + $this->minimumCaptureInterval, PDO::PARAM_INT);
        $stmt->bindValue(':now', $now, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount() === 1;
    }

    public function pauseUntil(int $deadline): void
    {
        $stmt = $this->db->prepare('UPDATE archive_throttle SET pause_until = max(pause_until, ?) WHERE id = 1');
        $stmt->bindValue(1, $deadline, PDO::PARAM_INT);
        $stmt->execute();
    }
}
