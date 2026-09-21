<?php
declare(strict_types=1);

/**
 * Konfiguration.
 *
 * Benutzer und API-Tokens werden manuell als Verzeichnisse unter
 * `storage_dir` im Format `<sha256(username)>_<sha256(token)>` angelegt.
 * Es gibt keine zentrale `users.json` und kein CLI-Tool mehr.
 */
$storageDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';

return [
    'storage_dir' => $storageDir,
];
