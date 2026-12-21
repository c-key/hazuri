<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence\Sqlite\Query;

use App\Config\AppConfig;
use App\Domain\Model\{ApiToken, CollectionContext, Username};
use PDO;

final readonly class SearchUris
{
    public function __construct(private AppConfig $config) {}

    /** @return list<string> */
    public function page(Username $user, ApiToken $token, string $text, int $page): array
    {
        $path = $this->config->dbPath($user->hash(), $token->hash());
        return $this->query($path, 'user_urls', 'b.user_hash = ? AND b.token_hash = ?', [$user->hash(), $token->hash()], $text, $page);
    }

    /** @return list<string> */
    public function pageForCollection(CollectionContext $context, string $text, int $page): array
    {
        $path = $this->config->collectionDir($context->collectionId) . '/' . $this->config->dbFilename();
        return $this->query($path, 'collection_urls', 'b.collection_id = ?', [$context->collectionId->value], $text, $page);
    }

    private function query(string $path, string $table, string $scope, array $keys, string $text, int $page): array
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
        // Both SQL fragments are internal constants from the two entry points.
        $stmt = $db->prepare("SELECT u.original_uri FROM uris u
            JOIN $table b ON b.url_id = u.url_id
            WHERE $scope AND instr(lower(u.original_uri), lower(?)) > 0
            ORDER BY u.url_id DESC LIMIT 26 OFFSET ?");
        $stmt->execute([...$keys, $text, ($page - 1) * 25]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
