<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence\Sqlite\Query;

use App\Config\AppConfig;
use App\Domain\Model\{ApiToken, ArchiveCandidate, CollectionContext, Username};
use PDO;

final readonly class SearchUris
{
    public function __construct(private AppConfig $config) {}

    /** @return list<string|array{url:string,title:?string}> */
    public function page(Username $user, ApiToken $token, string $text, int $page, bool $details = false): array
    {
        $path = $this->config->dbPath($user->hash(), $token->hash());
        return $this->query($path, false, [$user->hash(), $token->hash()], $text, $page, $details);
    }

    /** @return list<string|array{url:string,title:?string,tags:list<string>,archive:array{pending:bool,eligible:bool,dispatch?:array{state:string,capturedAt:?string}}}> */
    public function pageForCollection(CollectionContext $context, string $text, int $page, bool $details = false): array
    {
        $path = $this->config->collectionDir($context->collectionId) . '/' . $this->config->dbFilename();
        return $this->query($path, true, [$context->collectionId->value], $text, $page, $details);
    }

    private function query(string $path, bool $collection, array $keys, string $text, int $page, bool $details): array
    {
        if (is_link($this->config->storageDir()) || is_link(dirname($path)) || is_link($path)) {
            throw new \RuntimeException('Linked database');
        }
        if (!is_file($path)) {
            return [];
        }
        $db = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_TIMEOUT => 1,
            \Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READONLY,
        ]);
        $table = $collection ? 'collection_urls' : 'user_urls';
        $scope = $collection ? 'b.collection_id = ?' : 'b.user_hash = ? AND b.token_hash = ?';
        // Pre-title databases stay searchable without a write or migration on the HTTP path.
        $titles = $details && $collection && $db->query("SELECT 1 FROM sqlite_schema WHERE type='table' AND name='collection_titles'")->fetchColumn() !== false;
        $title = $titles ? 't.title' : 'NULL';
        $join = $titles ? 'LEFT JOIN collection_titles t ON t.collection_id = b.collection_id AND t.url_id = b.url_id' : '';
        $match = $titles ? ' OR instr(lower(t.title), lower(?)) > 0' : '';
        $tags = $details && $collection && $db->query("SELECT 1 FROM sqlite_schema WHERE type='table' AND name='collection_tags'")->fetchColumn() !== false;
        $tagScope = 'ct.collection_id = b.collection_id AND ct.url_id = b.url_id';
        $tagList = $tags ? "(SELECT group_concat(tag, ',') FROM (SELECT ct.tag FROM collection_tags ct WHERE $tagScope ORDER BY ct.tag))" : 'NULL';
        if ($tags) {
            $match .= " OR EXISTS (SELECT 1 FROM collection_tags ct WHERE $tagScope AND instr(lower(ct.tag), lower(?)) > 0)";
        }
        $archive = $details && $collection && $db->query("SELECT 1 FROM sqlite_schema WHERE type='table' AND name='collection_archive_requests'")->fetchColumn() !== false;
        $pending = $archive ? 'EXISTS (SELECT 1 FROM collection_archive_requests a WHERE a.collection_id = b.collection_id AND a.url_id = b.url_id)' : '0';
        $jobs = $details && $collection && $db->query("SELECT 1 FROM sqlite_schema WHERE type='table' AND name='collection_archive_jobs'")->fetchColumn() !== false;
        $jobJoin = $jobs ? 'LEFT JOIN collection_archive_jobs j ON j.collection_id = b.collection_id AND j.url_id = b.url_id AND j.authorized_uri = u.original_uri' : '';
        $jobFields = $jobs ? 'j.state AS archive_state, j.captured_at AS archive_timestamp' : 'NULL AS archive_state, NULL AS archive_timestamp';
        $stmt = $db->prepare("SELECT u.original_uri AS url, $title AS title, $tagList AS tags, $pending AS archive_pending, $jobFields FROM uris u
            JOIN $table b ON b.url_id = u.url_id
            $join
            $jobJoin
            WHERE $scope AND (instr(lower(u.original_uri), lower(?)) > 0$match)
            ORDER BY u.url_id DESC LIMIT 26 OFFSET ?");
        $params = [...$keys, $text];
        if ($titles) {
            $params[] = $text;
        }
        if ($tags) {
            $params[] = $text;
        }
        $stmt->execute([...$params, ($page - 1) * 25]);
        if (!$details) {
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            if ($collection) {
                // Commas are excluded by BookmarkTags; SQLite JSON support is not required.
                $row['tags'] = $row['tags'] === null ? [] : explode(',', $row['tags']);
                $row['archive'] = [
                    'pending' => (bool) $row['archive_pending'],
                    'eligible' => ArchiveCandidate::allows($row['url']),
                ];
                if ($row['archive_state'] !== null) {
                    $row['archive']['dispatch'] = [
                        'state' => $row['archive_state'],
                        'capturedAt' => $row['archive_timestamp'],
                    ];
                }
            } else {
                unset($row['tags']);
            }
            unset($row['archive_pending'], $row['archive_state'], $row['archive_timestamp']);
        }
        return $rows;
    }
}
