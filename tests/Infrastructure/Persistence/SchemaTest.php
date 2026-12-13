<?php
declare(strict_types=1);
namespace Tests\Infrastructure\Persistence;

use App\Infrastructure\Persistence\{HostParts, SqliteSchemaInitializer, UrlProcessor};
use App\Infrastructure\Persistence\Sqlite\Command\InsertUri;
use App\Infrastructure\Persistence\Sqlite\Query\FindOriginalUri;
use App\Domain\Model\Url;
use PDO;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase
{
    public function testLegacyUpgradePreservesOriginalRowsAndMissingOriginals(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec("CREATE TABLE urls(id INTEGER PRIMARY KEY,url_hash TEXT UNIQUE,scheme TEXT,subdomain TEXT,domain TEXT,domainendung TEXT,path TEXT,created_at TEXT);
            CREATE TABLE user_urls(id INTEGER PRIMARY KEY,user_hash TEXT,token_hash TEXT,url_id INTEGER,created_at TEXT, UNIQUE(user_hash,token_hash,url_id));
            INSERT INTO urls(id,url_hash) VALUES(42,'old'); INSERT INTO user_urls(user_hash,token_hash,url_id) VALUES('u','t',42)");
        $init = new SqliteSchemaInitializer();
        $init->initialize($db);
        $init->initialize($db);
        self::assertSame(1, (int) $db->query('PRAGMA user_version')->fetchColumn());
        self::assertSame(42, (int) $db->query('SELECT url_id FROM user_urls')->fetchColumn());
        self::assertNull((new FindOriginalUri($db))->byHash('u','t','old'));
    }

    public function testFutureVersionRefused(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('PRAGMA user_version=9');
        $this->expectException(\RuntimeException::class);
        (new SqliteSchemaInitializer())->initialize($db);
    }

    public function testUnknownDatabaseRefused(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE TABLE other (id INTEGER)');
        $this->expectException(\RuntimeException::class);
        (new SqliteSchemaInitializer())->initialize($db);
    }

    public function testDdlRollback(): void
    {
        $db = new PDO('sqlite::memory:');
        $db->exec('CREATE VIEW hosts AS SELECT 1');
        try {
            (new SqliteSchemaInitializer())->initialize($db);
            self::fail('Migration should fail');
        } catch (\PDOException) {
            self::assertSame(0, (int) $db->query('PRAGMA user_version')->fetchColumn());
            self::assertSame(0, (int) $db->query("SELECT count(*) FROM sqlite_schema WHERE type='table'")->fetchColumn());
        }
    }

    public function testRoundTripAndIsolation(): void
    {
        $db = new PDO('sqlite::memory:');
        (new SqliteSchemaInitializer())->initialize($db);
        $url = new Url('https://Docs.api.example.co.uk:8443/path?q=x#section');
        $parts = (new UrlProcessor())->parse($url->value());
        $write = new InsertUri($db);
        self::assertTrue($write->execute('u','t',$url,$parts));
        self::assertFalse($write->execute('u','t',$url,$parts));
        $read = new FindOriginalUri($db);
        self::assertSame($url->value(), $read->byHash('u','t',$url->hash()));
        self::assertNull($read->byHash('other','t',$url->hash()));
        self::assertSame('docs.api|example|co.uk|uk|8443', $db->query("SELECT subdomains||'|'||domain_name||'|'||suffix||'|'||t.name||'|'||port FROM uris u JOIN hosts h ON h.id=u.host_id JOIN domains d ON d.id=h.domain_id JOIN public_suffixes p ON p.id=d.public_suffix_id JOIN top_level_domains t ON t.id=p.tld_id")->fetchColumn());
    }

    public function testNonDnsHostsAndHostlessSchemes(): void
    {
        self::assertSame('ipv6', HostParts::from('[::1]')->kind);
        self::assertSame('ipv4', HostParts::from('192.0.2.1')->kind);
        self::assertNull(HostParts::from('localhost')->domain);
        self::assertNull((new UrlProcessor())->parse('mailto:hello@example.org')->host);
        self::assertNull((new UrlProcessor())->parse('tel:+491234')->host);
    }
}
