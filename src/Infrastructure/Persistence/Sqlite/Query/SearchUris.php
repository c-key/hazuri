<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence\Sqlite\Query;

use App\Config\AppConfig;
use App\Domain\Model\{ApiToken, CollectionContext, Username};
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

    /** @return list<string|array{url:string,title:?string,tags:list<string>}> */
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
        $stmt = $db->prepare("SELECT u.original_uri AS url, $title AS title, $tagList AS tags FROM uris u
            JOIN $table b ON b.url_id = u.url_id
            $join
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
            } else {
                unset($row['tags']);
            }
        }
        return $rows;
    }
}
