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
            ($this->schemaInitializer ?? new SqliteSchemaInitializer())->initializeCollection($db);
        } else {
            ($this->schemaInitializer ?? new SqliteSchemaInitializer())->initialize($db);
        }
        $this->databasePath = $path;
        return $this->connection = $db;
    }
}
