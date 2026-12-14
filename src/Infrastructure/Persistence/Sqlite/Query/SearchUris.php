<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence\Sqlite\Query;

use App\Config\AppConfig;
use App\Domain\Model\{ApiToken, Username};
use PDO;

final readonly class SearchUris
{
    public function __construct(private AppConfig $config) {}

    /** @return list<string> */
    public function page(Username $user, ApiToken $token, string $text, int $page): array
    {
        $path = $this->config->dbPath($user->hash(), $token->hash());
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
        $stmt = $db->prepare('SELECT u.original_uri FROM uris u
            JOIN user_urls b ON b.url_id = u.url_id
            WHERE b.user_hash = ? AND b.token_hash = ? AND instr(lower(u.original_uri), lower(?)) > 0
            ORDER BY u.url_id DESC LIMIT 26 OFFSET ?');
        $stmt->execute([$user->hash(), $token->hash(), $text, ($page - 1) * 25]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
