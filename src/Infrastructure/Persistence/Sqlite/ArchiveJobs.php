<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence\Sqlite;

use App\Domain\Model\{ArchiveCandidate, CollectionId, Url};
use PDO;

/** Separate from local nominations; never reads or migrates them. */
final readonly class ArchiveJobs
{
    public function __construct(private PDO $db, private CollectionId $collection)
    {
        $db->exec("CREATE TABLE IF NOT EXISTS collection_archive_jobs (
            collection_id TEXT NOT NULL, url_id INTEGER NOT NULL,
            state TEXT NOT NULL CHECK(state IN ('queued','sending','captured','unconfirmed','blocked')),
            authorized_uri TEXT NOT NULL, captured_at TEXT,
            PRIMARY KEY (collection_id,url_id),
            FOREIGN KEY (collection_id,url_id) REFERENCES collection_urls(collection_id,url_id) ON DELETE CASCADE)");
    }

    /** The caller must collect a fresh, explicit authorization to transmit this exact URL. */
    public function enqueue(Url $url): bool
    {
        if (!ArchiveCandidate::allows($url->value())) {
            return false;
        }
        $stmt = $this->db->prepare("INSERT INTO collection_archive_jobs(collection_id,url_id,state,authorized_uri)
            SELECT b.collection_id,b.url_id,'queued',u.original_uri FROM collection_urls b JOIN uris u ON u.url_id = b.url_id
            JOIN urls h ON h.id = b.url_id
            WHERE b.collection_id = ? AND h.url_hash = ? AND u.original_uri = ?
            ON CONFLICT(collection_id,url_id) DO NOTHING");
        $stmt->execute([$this->collection->value, $url->hash(), $url->value()]);
        return $stmt->rowCount() === 1;
    }

    public function cancel(Url $url): bool
    {
        $stmt = $this->db->prepare("DELETE FROM collection_archive_jobs WHERE collection_id = ? AND state = 'queued'
            AND url_id = (SELECT u.url_id FROM uris u JOIN urls h ON h.id = u.url_id WHERE h.url_hash = ? AND u.original_uri = ?)");
        $stmt->execute([$this->collection->value, $url->hash(), $url->value()]);
        return $stmt->rowCount() === 1;
    }

    /** @return array{id:int,url:string,matches:bool}|null */
    public function claim(): ?array
    {
        if ($this->db->inTransaction()) {
            throw new \LogicException('Archive claims must be committed independently');
        }
        $stmt = $this->db->prepare("UPDATE collection_archive_jobs SET state = 'sending'
            WHERE collection_id = ? AND state = 'queued' AND url_id = (
                SELECT url_id FROM collection_archive_jobs WHERE collection_id = ? AND state = 'queued' ORDER BY url_id LIMIT 1
            ) RETURNING url_id, authorized_uri, EXISTS (
                SELECT 1 FROM collection_urls b JOIN uris u ON u.url_id = b.url_id
                WHERE b.collection_id = collection_archive_jobs.collection_id
                  AND b.url_id = collection_archive_jobs.url_id
                  AND u.original_uri = collection_archive_jobs.authorized_uri
            ) AS still_matches");
        $stmt->execute([$this->collection->value, $this->collection->value]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor(); // Commit the claim before any remote call.
        return $row === false ? null : ['id' => (int) $row['url_id'], 'url' => $row['authorized_uri'], 'matches' => (bool) $row['still_matches']];
    }

    /** Return a deferred job to the queue only if no capture could have been accepted. */
    public function defer(int $id): void
    {
        $stmt = $this->db->prepare("UPDATE collection_archive_jobs SET state = 'queued'
            WHERE collection_id = ? AND url_id = ? AND state = 'sending'");
        $stmt->execute([$this->collection->value, $id]);
        if ($stmt->rowCount() !== 1) {
            throw new \RuntimeException('Archive claim no longer active');
        }
    }

    public function finish(int $id, ?string $timestamp, bool $blocked = false): void
    {
        $valid = !$blocked && $timestamp !== null && preg_match('/\A[0-9]{14}\z/', $timestamp) === 1;
        $stmt = $this->db->prepare("UPDATE collection_archive_jobs SET state = ?, captured_at = ?
            WHERE collection_id = ? AND url_id = ? AND state = 'sending'");
        $stmt->execute([$blocked ? 'blocked' : ($valid ? 'captured' : 'unconfirmed'), $valid ? $timestamp : null, $this->collection->value, $id]);
        if ($stmt->rowCount() !== 1) {
            throw new \RuntimeException('Archive claim no longer active');
        }
    }
}
