<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Persistence;

use App\Config\AppConfig;
use App\Domain\Model\{CollectionContext, CollectionId};
use App\Infrastructure\Persistence\Sqlite\Query\SearchUris;
use PDO;
use PHPUnit\Framework\TestCase;

final class SearchUrisTest extends TestCase
{
    public function testCollectionSearchWorksWithoutOptionalTablesOrMigration(): void
    {
        $root = sys_get_temp_dir() . '/hazuri-search-' . bin2hex(random_bytes(12));
        $config = new AppConfig($root);
        $context = new CollectionContext(new CollectionId(str_repeat('a', 32)));
        $dir = $config->collectionDir($context->collectionId);
        $path = $dir . '/' . $config->dbFilename();
        mkdir($dir, 0700, true);

        try {
            $db = new PDO('sqlite:' . $path);
            $db->exec("CREATE TABLE uris (url_id INTEGER PRIMARY KEY, original_uri TEXT NOT NULL);
                CREATE TABLE collection_urls (collection_id TEXT NOT NULL, url_id INTEGER NOT NULL);
                INSERT INTO uris VALUES (1, 'https://example.test/own'), (2, 'https://example.test/other');");
            $binding = $db->prepare('INSERT INTO collection_urls VALUES (?, ?)');
            $binding->execute([$context->collectionId->value, 1]);
            $binding->execute([str_repeat('b', 32), 2]);

            $search = new SearchUris($config);
            self::assertSame([
                ['url' => 'https://example.test/own', 'title' => null, 'tags' => [],
                    'archive' => ['pending' => false, 'eligible' => false]],
            ], $search->pageForCollection($context, 'EXAMPLE', 1, true));
            self::assertSame(['https://example.test/own'], $search->pageForCollection($context, 'EXAMPLE', 1));
            self::assertSame([], $search->pageForCollection($context, 'EXAMPLE', 2, true));
            self::assertSame(['collection_urls', 'uris'], $db->query(
                "SELECT name FROM sqlite_schema WHERE type = 'table' ORDER BY name"
            )->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            unset($binding, $db);
            if (is_file($path)) {
                unlink($path);
            }
            rmdir($dir);
            rmdir($root);
        }
    }
}
