<?php
declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use RuntimeException;

/**
 * Adapter: persistiert die User-Token-Map als JSON-Datei.
 * Wird ausschließlich vom CLI verwendet, um Benutzer und API-Tokens zu
 * verwalten. Der HTTP-Adapter liest dieselbe Datei nur lesend (via config).
 */
final class JsonUserRepository
{
    public function __construct(private string $file) {}

    /** @return array<string,string> */
    public function all(): array
    {
        if (!is_file($this->file)) {
            return [];
        }
        $raw = file_get_contents($this->file);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [];
        }
        $clean = [];
        foreach ($data as $user => $token) {
            if (is_string($user) && is_string($token) && $token !== '') {
                $clean[$user] = $token;
            }
        }
        return $clean;
    }

    public function add(string $username, string $token): void
    {
        $all = $this->all();
        $all[$username] = $token;
        $this->persist($all);
    }

    public function remove(string $username): bool
    {
        $all = $this->all();
        if (!array_key_exists($username, $all)) {
            return false;
        }
        unset($all[$username]);
        $this->persist($all);
        return true;
    }

    public function has(string $username): bool
    {
        return array_key_exists($username, $this->all());
    }

    /** @param array<string,string> $data */
    private function persist(array $data): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create config dir');
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Cannot encode users');
        }
        if (file_put_contents($this->file, $json, LOCK_EX) === false) {
            throw new RuntimeException('Cannot write users file');
        }
        @chmod($this->file, 0600);
    }
}
