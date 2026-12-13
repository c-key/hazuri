<?php
declare(strict_types=1);
namespace App\Infrastructure\Persistence\Sqlite\Query;

use PDO;

final readonly class FindOriginalUri
{
    public function __construct(private PDO $db) {}

    public function byHash(string $userHash, string $tokenHash, string $hash): ?string
    {
        $stmt = $this->db->prepare('SELECT u.original_uri FROM uris u JOIN urls a ON a.id=u.url_id JOIN user_urls b ON b.url_id=a.id WHERE b.user_hash=? AND b.token_hash=? AND a.url_hash=?');
        $stmt->execute([$userHash, $tokenHash, $hash]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    }
}
