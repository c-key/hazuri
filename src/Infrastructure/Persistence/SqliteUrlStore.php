<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Config\AppConfig;
use App\Domain\Model\ApiToken;
use App\Domain\Model\Url;
use App\Domain\Model\Username;
use App\Domain\Port\UrlStore;
use PDO;
use PDOException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Adapter (Hexagonal): SQLite-basierte Persistenz via PDO.
 *
 * Das Schema ist bewusst Turso/libSQL-kompatibel gehalten
 * (siehe https://github.com/tursodatabase/turso), sodass die Datei
 * bei Bedarf ohne Änderungen mit Turso genutzt werden kann.
 *
 * URLs werden normalisiert gespeichert: Tabelle `urls` enthält die
 * zerlegten Bestandteile (`scheme`, `subdomain`, `domain`, `domainendung`,
 * `path`) plus den `url_hash` als UNIQUE-Schlüssel — dadurch landen
 * identische URLs nur einmal in der DB. Die Zuordnung zu (user_hash,
 * token_hash) erfolgt über die separate Tabelle `user_urls`
 * (UNIQUE-Kombination).
 */
final class SqliteUrlStore implements UrlStore
{
    /** @var array<string, PDO> Cache: "<userHash>_<tokenHash>" => PDO */
    private array $pdos = [];
    private AppConfig $config;
    private LoggerInterface $logger;
    private SqliteSchemaInitializer $schemaInitializer;
    private UrlProcessor $urlProcessor;

    /**
     * @param string $baseDir Verzeichnis, unter dem pro User/Token ein
     *                        Unterordner `<userhash>_<tokenhash>/` existiert.
     *                        Die SQLite-DB wird direkt in diesem Ordner
     *                        angelegt: `<baseDir>/<userhash>_<tokenhash>/db.sqlite`
     *                        (auf gleicher Ebene wie der `urls/`-Unterordner).
     *                        Der konkrete DB-Pfad wird von {@see AppConfig}
     *                        geliefert.
     */
    public function __construct(
        string $baseDir,
        ?LoggerInterface $logger = null,
        ?SqliteSchemaInitializer $schemaInitializer = null,
        ?UrlProcessor $urlProcessor = null,
        ?AppConfig $config = null
    ) {
        $this->config            = $config ?? new AppConfig($baseDir);
        $this->logger            = $logger ?? new NullLogger();
        $this->schemaInitializer = $schemaInitializer ?? new SqliteSchemaInitializer();
        $this->urlProcessor      = $urlProcessor ?? new UrlProcessor();
    }

    public function store(Username $user, ApiToken $token, Url $url): bool
    {
        return $this->storeByHash($user->hash(), $token->hash(), $url);
    }

    public function storeByHash(string $userHash, string $tokenHash, Url $url): bool
    {
        $pdo      = $this->pdoFor($userHash, $tokenHash);
        $pdo->beginTransaction();
        try {
            $created = $this->insert($pdo, $userHash, $tokenHash, $url);
            $pdo->commit();
            return $created;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    private function insert(PDO $pdo, string $userHash, string $tokenHash, Url $url): bool
    {
        $urlHash  = $url->hash();
        $parts    = $this->urlProcessor->parse($url->value());

        // 1) URL normalisiert einfügen (dedupliziert über url_hash).
        $insertUrl = $pdo->prepare(
            'INSERT OR IGNORE INTO urls (url_hash, scheme, subdomain, domain, domainendung, path)
             VALUES (:h, :scheme, :sub, :dom, :tld, :path)'
        );
        $insertUrl->execute([
            ':h'      => $urlHash,
            ':scheme' => $parts['scheme'],
            ':sub'    => $parts['subdomain'],
            ':dom'    => $parts['domain'],
            ':tld'    => $parts['domainendung'],
            ':path'   => $parts['path'],
        ]);

        // url_id ermitteln (unabhängig davon, ob neu oder bereits vorhanden).
        $sel = $pdo->prepare('SELECT id FROM urls WHERE url_hash = :h');
        $sel->execute([':h' => $urlHash]);
        $urlId = (int) $sel->fetchColumn();

        // 2) Zuordnung (user_hash, token_hash) -> url_id einfügen.
        $insertLink = $pdo->prepare(
            'INSERT OR IGNORE INTO user_urls (user_hash, token_hash, url_id)
             VALUES (:u, :t, :uid)'
        );
        $insertLink->execute([
            ':u'   => $userHash,
            ':t'   => $tokenHash,
            ':uid' => $urlId,
        ]);
        return $insertLink->rowCount() === 1;
    }

    /**
     * Öffnet (und cached) die SQLite-Verbindung für einen einzelnen User.
     *
     * Die DB liegt direkt im User-Verzeichnis
     * `<baseDir>/<userHash>_<tokenHash>/db.sqlite` — auf gleicher Ebene
     * wie der `urls/`-Unterordner (siehe {@see \App\Infrastructure\Persistence\FileSystemUrlRepository}).
     */
    private function pdoFor(string $userHash, string $tokenHash): PDO
    {
        $cacheKey = $userHash . '_' . $tokenHash;
        if (isset($this->pdos[$cacheKey])) {
            return $this->pdos[$cacheKey];
        }

        // Nur die zuletzt verwendete Verbindung behalten: der Collector arbeitet je Benutzer.
        $this->pdos = [];
        $userDir = $this->config->userDir($userHash, $tokenHash);
        if (!is_dir($userDir) && !@mkdir($userDir, 0775, true) && !is_dir($userDir)) {
            $this->logger->error('Cannot create user dir', ['dir' => $userDir]);
            throw new RuntimeException('Cannot create user dir');
        }

        $databasePath = $this->config->dbPath($userHash, $tokenHash);

        try {
            $pdo = new PDO('sqlite:' . $databasePath, null, null, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            $this->logger->error('Cannot open sqlite database', [
                'path'  => $databasePath,
                'error' => $e->getMessage(),
            ]);
            throw new RuntimeException('Cannot open sqlite database', 0, $e);
        }

        // Schema-Setup (Pragmas, Tabellen, Indizes) an dedizierten Initializer
        // delegieren — siehe {@see SqliteSchemaInitializer}.
        $this->schemaInitializer->initialize($pdo);

        return $this->pdos[$cacheKey] = $pdo;
    }
}
