<?php
declare(strict_types=1);

/**
 * Konfiguration.
 *
 * Quelle der Wahrheit für Benutzer + API-Tokens ist `storage/users.json`,
 * gepflegt über das CLI `bin/console.php`. Format:
 *   { "<username>": "<token>", ... }
 *
 * Optional kann die Map über die Umgebungsvariable `API_TOKENS`
 * als JSON-Objekt überschrieben werden (z.B. für Tests).
 */
$storageDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
$usersFile  = $storageDir . DIRECTORY_SEPARATOR . 'users.json';

$tokens = [];
if (is_file($usersFile)) {
    $raw = file_get_contents($usersFile);
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $tokens = $decoded;
        }
    }
}

$envTokens = getenv('API_TOKENS');
if (is_string($envTokens) && $envTokens !== '') {
    $decoded = json_decode($envTokens, true);
    if (is_array($decoded)) {
        $tokens = $decoded;
    }
}

return [
    'api_tokens'  => $tokens,
    'storage_dir' => $storageDir,
    'users_file'  => $usersFile,
];
