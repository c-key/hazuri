<?php
declare(strict_types=1);

namespace Tests\Infrastructure\Persistence;

use PHPUnit\Framework\TestCase;

final class CollectionCredentialsCliTest extends TestCase
{
    public function testConcurrentIssuanceAndCliRevocation(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is unavailable');
        }
        $dir = sys_get_temp_dir() . '/hazuri-cli-' . bin2hex(random_bytes(12));
        mkdir($dir, 0700);
        $path = $dir . '/registry.json';
        $children = [];
        try {
            self::assertSame(['initialized' => true], $this->finish($this->start('init', $path)));
            $first = $this->finish($this->start('issue', $path, 'alice'));
            $id = $first['collectionId'];
            // Launch both before collecting either result so both operate on the same registry.
            $children[] = $this->start('issue', $path, 'alice', $id);
            $children[] = $this->start('issue', $path, 'alice', $id);
            $second = $this->finish(array_shift($children));
            $third = $this->finish(array_shift($children));
            self::assertSame($id, $second['collectionId']);
            self::assertSame($id, $third['collectionId']);
            self::assertSame(['revoked' => true], $this->finish($this->start('revoke', $path, 'alice', $id, $first['tokenId'])));
            $tokens = $this->finish($this->start('list', $path, 'alice', $id));
            self::assertCount(3, $tokens);
            self::assertEqualsCanonicalizing([
                ['tokenId' => $first['tokenId'], 'active' => false],
                ['tokenId' => $second['tokenId'], 'active' => true],
                ['tokenId' => $third['tokenId'], 'active' => true],
            ], $tokens);
        } finally {
            foreach ($children as [$process, $pipes]) {
                proc_terminate($process);
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($process);
            }
            foreach (array_diff(scandir($dir), ['.', '..']) as $name) {
                unlink($dir . '/' . $name);
            }
            rmdir($dir);
        }
    }

    private function start(string ...$args): array
    {
        $script = dirname(__DIR__, 3) . '/bin/collection-credentials.php';
        $process = proc_open([PHP_BINARY, $script, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        return [$process, $pipes];
    }

    private function finish(array $child): array
    {
        [$process, $pipes] = $child;
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $err);
        return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
    }
}
