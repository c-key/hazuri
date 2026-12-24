<?php
declare(strict_types=1);
namespace App\Infrastructure\Persistence;

use App\Config\AppConfig;
use App\Domain\Model\{ApiToken,BookmarkTitle,CollectionId,Url,Username};
use App\Domain\Port\{CollectionUrlStore, UrlStore};
use App\Infrastructure\Persistence\Sqlite\Command\InsertUri;
use PDO;
use Psr\Log\LoggerInterface;

final class SqliteUrlStore implements UrlStore, CollectionUrlStore
{
    private ?PDO $connection = null;
    private readonly AppConfig $config;

    public function __construct(
        string $baseDir,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?SqliteSchemaInitializer $schemaInitializer = null,
        private readonly ?UrlProcessor $urlProcessor = null,
        ?AppConfig $config = null,
        private readonly bool $requireAccount = false,
    ) {
        $this->config = $config ?? new AppConfig($baseDir);
    }

    #[\Override]
    public function store(Username $user, ApiToken $token, Url $url): bool
    {
        return $this->storeByHash($user->hash(), $token->hash(), $url);
    }

    #[\Override]
    public function storeByHash(string $userHash, string $tokenHash, Url $url): bool
    {
        $parts = ($this->urlProcessor ?? new UrlProcessor())->parse($url->value());
        $db = $this->pdoFor($userHash, $tokenHash);
        return $this->storeIn($db, static fn (InsertUri $insert): bool => $insert->execute($userHash, $tokenHash, $url, $parts));
    }

    #[\Override]
    public function storeForCollection(CollectionId $id, Url $url, ?BookmarkTitle $title = null): bool
    {
        $parts = ($this->urlProcessor ?? new UrlProcessor())->parse($url->value());
        $db = $this->openDatabase($this->config->collectionDir($id), true);
        return $this->storeIn($db, static fn (InsertUri $insert): bool => $insert->executeForCollection($id->value, $url, $parts, $title));
    }

    /** Returns true only if a missing title was added to an already imported URL. */
    public function fillMissingCollectionTitle(CollectionId $id, Url $url, BookmarkTitle $title): bool
    {
        $dir = $this->config->collectionDir($id);
        $path = $dir . '/' . $this->config->dbFilename();
        clearstatcache();
        if (is_link($this->config->storageDir()) || is_link($dir) || is_link($path)) {
            throw new \RuntimeException('Refusing linked storage');
        }
        if (!is_file($path)) {
            return false;
        }
        $db = $this->openDatabase($dir, true);
        $stmt = $db->prepare('INSERT INTO collection_titles(collection_id,url_id,title)
            SELECT b.collection_id,b.url_id,? FROM collection_urls b JOIN urls u ON u.id = b.url_id
            WHERE b.collection_id = ? AND u.url_hash = ?
            ON CONFLICT(collection_id,url_id) DO NOTHING');
        $stmt->execute([$title->value, $id->value, $url->hash()]);
        return $stmt->rowCount() === 1;
    }

    /** Replace tags on an existing, imported collection entry only. */
    public function replaceCollectionTags(CollectionId $id, Url $url, \App\Domain\Model\BookmarkTags $tags): bool
    {
        $dir = $this->config->collectionDir($id);
        $path = $dir . '/' . $this->config->dbFilename();
        if (is_link($this->config->storageDir()) || is_link($dir) || is_link($path)) {
            throw new \RuntimeException('Refusing linked storage');
        }
        if (!is_file($path)) {
            return false;
        }
        $db = $this->openDatabase($dir, true);
        return $this->storeIn($db, static fn (InsertUri $write): bool => $write->replaceTags($id, $url, $tags));
    }

    /** Insert or remove a local request for an already imported bookmark. Null means missing. */
    public function setArchiveRequest(CollectionId $id, Url $url, bool $pending): ?bool
    {
        $dir = $this->config->collectionDir($id);
        $path = $dir . '/' . $this->config->dbFilename();
        clearstatcache();
        if (is_link($this->config->storageDir()) || is_link($dir) || is_link($path)) {
            throw new \RuntimeException('Refusing linked storage');
        }
        if (!is_file($path)) {
            return null;
        }
        $db = $this->openDatabase($dir, true);
        ($this->schemaInitializer ?? new SqliteSchemaInitializer())->initializeArchiveRequests($db);
        $db->beginTransaction();
        try {
            $stmt = $db->prepare('SELECT b.url_id FROM collection_urls b JOIN uris u ON u.url_id = b.url_id
                WHERE b.collection_id = ? AND u.original_uri = ? AND b.url_id = (SELECT id FROM urls WHERE url_hash = ?)');
            $stmt->execute([$id->value, $url->value(), $url->hash()]);
            $bookmark = $stmt->fetchColumn();
            $stmt->closeCursor();
            if ($bookmark !== false) {
                $sql = $pending
                    ? 'INSERT INTO collection_archive_requests(collection_id,url_id) VALUES (?,?) ON CONFLICT DO NOTHING'
                    : 'DELETE FROM collection_archive_requests WHERE collection_id = ? AND url_id = ?';
                $db->prepare($sql)->execute([$id->value, $bookmark]);
            }
            $db->commit();
            return $bookmark === false ? null : $pending;
        } catch (\Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    /** Open the separate dispatch queue for an existing collection. */
    public function archiveJobs(CollectionId $id): ?\App\Infrastructure\Persistence\Sqlite\ArchiveJobs
    {
        $dir = $this->config->collectionDir($id);
        $path = $dir . '/' . $this->config->dbFilename();
        clearstatcache();
        if (is_link($this->config->storageDir()) || is_link($dir) || is_link($path)) {
            throw new \RuntimeException('Refusing linked storage');
        }
        if (!is_file($path)) {
            return null;
        }
        return new \App\Infrastructure\Persistence\Sqlite\ArchiveJobs($this->openDatabase($dir, true), $id);
    }

    private function storeIn(PDO $db, callable $write): bool
    {
        $db->beginTransaction();
        try {
            $created = $write(new InsertUri($db));
            $db->commit();
            return $created;
        } catch (\Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    private ?string $databasePath = null;

    private function pdoFor(string $userHash, string $tokenHash): PDO
    {
        if (!preg_match('/^[a-f0-9]{64}_[a-f0-9]{64}$/D', $userHash . '_' . $tokenHash)) {
            throw new \InvalidArgumentException('Invalid storage key');
        }
        return $this->openDatabase($this->config->userDir($userHash, $tokenHash));
    }

    private function openDatabase(string $dir, bool $collection = false): PDO
    {
        $path = $dir . '/' . $this->config->dbFilename();
        clearstatcache(true, $dir);
        if (($this->requireAccount && !is_dir($dir)) || is_link($this->config->storageDir()) || is_link($dir) || is_link($path)) {
            throw new \RuntimeException('Refusing linked storage');
        }
        if ($path === $this->databasePath && $this->connection !== null) {
            return $this->connection;
        }
        $this->connection = null;
        if (!$this->requireAccount && !is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create storage');
        }
        $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_TIMEOUT => 1]);
        if ($collection) {
            $initializer = $this->schemaInitializer ?? new SqliteSchemaInitializer();
            $initializer->initializeCollection($db);
            $initializer->initializeTags($db);
        } else {
            ($this->schemaInitializer ?? new SqliteSchemaInitializer())->initialize($db);
        }
        $this->databasePath = $path;
        return $this->connection = $db;
    }
}
