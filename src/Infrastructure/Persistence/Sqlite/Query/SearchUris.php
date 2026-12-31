<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence\Sqlite\Query;

use App\Config\AppConfig;
use App\Domain\Model\{ApiToken, ArchiveCandidate, CollectionContext, Username};
use PDO;
use PDOStatement;
use Pdo\Sqlite;
use RuntimeException;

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
        $db = $this->openDatabase($path);
        if ($db === null) {
            return [];
        }
        $tables = $details && $collection ? $this->optionalTables($db) : [];
        $stmt = $this->prepareSearch($db, $collection, $tables);
        $params = [...$keys, $text];
        foreach (['collection_titles', 'collection_tags'] as $table) {
            if (isset($tables[$table])) {
                $params[] = $text;
            }
        }
        $stmt->execute([...$params, ($page - 1) * 25]);

        if (!$details) {
            return $stmt->fetchAll(PDO::FETCH_COLUMN);
        }
        return array_map(fn (array $row): array => $this->formatRow($row, $collection), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function openDatabase(string $path): ?PDO
    {
        if (is_link($this->config->storageDir()) || is_link(dirname($path)) || is_link($path)) {
            throw new RuntimeException('Linked database');
        }
        if (!is_file($path)) {
            return null;
        }
        return new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_TIMEOUT => 1,
            Sqlite::ATTR_OPEN_FLAGS => Sqlite::OPEN_READONLY,
        ]);
    }

    /** @return array<string, true> */
    private function optionalTables(PDO $db): array
    {
        // Older databases stay searchable without a write or migration on the HTTP path.
        $stmt = $db->query("SELECT name FROM sqlite_schema WHERE type = 'table' AND name IN (
            'collection_titles', 'collection_tags', 'collection_archive_requests', 'collection_archive_jobs'
        )");
        if ($stmt === false) {
            throw new RuntimeException('Could not inspect URL search schema');
        }
        $tables = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
            if (!is_string($name)) {
                throw new RuntimeException('Unexpected URL search schema entry');
            }
            $tables[$name] = true;
        }
        return $tables;
    }

    /** @param array<string, true> $tables */
    private function prepareSearch(PDO $db, bool $collection, array $tables): PDOStatement
    {
        $table = $collection ? 'collection_urls' : 'user_urls';
        $scope = $collection ? 'b.collection_id = ?' : 'b.user_hash = ? AND b.token_hash = ?';
        $fields = ['u.original_uri AS url'];
        $joins = [];
        $matches = ['instr(lower(u.original_uri), lower(?)) > 0'];

        if (isset($tables['collection_titles'])) {
            $fields[] = 't.title AS title';
            $joins[] = 'LEFT JOIN collection_titles t ON t.collection_id = b.collection_id AND t.url_id = b.url_id';
            $matches[] = 'instr(lower(t.title), lower(?)) > 0';
        } else {
            $fields[] = 'NULL AS title';
        }
        if (isset($tables['collection_tags'])) {
            $tagScope = 'ct.collection_id = b.collection_id AND ct.url_id = b.url_id';
            $fields[] = "(SELECT group_concat(tag, ',') FROM (SELECT ct.tag FROM collection_tags ct WHERE $tagScope ORDER BY ct.tag)) AS tags";
            $matches[] = "EXISTS (SELECT 1 FROM collection_tags ct WHERE $tagScope AND instr(lower(ct.tag), lower(?)) > 0)";
        } else {
            $fields[] = 'NULL AS tags';
        }
        $fields[] = isset($tables['collection_archive_requests'])
            ? 'EXISTS (SELECT 1 FROM collection_archive_requests a WHERE a.collection_id = b.collection_id AND a.url_id = b.url_id) AS archive_pending'
            : '0 AS archive_pending';
        if (isset($tables['collection_archive_jobs'])) {
            $joins[] = 'LEFT JOIN collection_archive_jobs j ON j.collection_id = b.collection_id AND j.url_id = b.url_id AND j.authorized_uri = u.original_uri';
            $fields[] = 'j.state AS archive_state, j.captured_at AS archive_timestamp';
        } else {
            $fields[] = 'NULL AS archive_state, NULL AS archive_timestamp';
        }

        $select = implode(', ', $fields);
        $join = implode("\n", $joins);
        $match = implode(' OR ', $matches);
        $stmt = $db->prepare("SELECT $select FROM uris u
            JOIN $table b ON b.url_id = u.url_id
            $join
            WHERE $scope AND ($match)
            ORDER BY u.url_id DESC LIMIT 26 OFFSET ?");
        if ($stmt === false) {
            throw new RuntimeException('Could not prepare URL search');
        }
        return $stmt;
    }

    private function formatRow(array $row, bool $collection): array
    {
        $result = ['url' => $row['url'], 'title' => $row['title']];
        if (!$collection) {
            return $result;
        }
        // Commas are excluded by BookmarkTags; SQLite JSON support is not required.
        $result['tags'] = $row['tags'] === null ? [] : explode(',', $row['tags']);
        $result['archive'] = [
            'pending' => (bool) $row['archive_pending'],
            'eligible' => ArchiveCandidate::allows($row['url']),
        ];
        if ($row['archive_state'] !== null) {
            $result['archive']['dispatch'] = [
                'state' => $row['archive_state'],
                'capturedAt' => $row['archive_timestamp'],
            ];
        }
        return $result;
    }
}
