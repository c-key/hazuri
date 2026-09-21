<?php
declare(strict_types=1);

/**
 * install.php
 *
 * Verschiebt alle Dateien und Verzeichnisse, die für den produktiven
 * Betrieb auf einem Webserver NICHT benötigt werden, in einen Ordner
 * `ToDelete/` im Projekt-Root. So kann der Betreiber sie nach einer
 * letzten Sichtkontrolle einfach löschen.
 *
 * Für den Betrieb auf einem Server werden ausschließlich benötigt:
 *   - public/         (DocumentRoot mit index.php, .htaccess)
 *   - src/            (Anwendungscode, PSR-4 Autoloader)
 *   - config/         (Konfiguration)
 *   - storage/        (User-/Token-Verzeichnisse + URL-Dateien)
 *   - vendor/         (Composer-Autoloader; nur falls produktiv benötigt)
 *   - composer.json   (für ggf. `composer install --no-dev` auf dem Server)
 *
 * Alles andere (Tests, Dev-Konfiguration, README, Caches, dieses Skript
 * selbst, etc.) wird nach `ToDelete/` verschoben.
 *
 * Aufruf (einmalig, direkt nach dem Deployment):
 *   - per Browser:  http://<host>/install.php
 *   - per CLI:      php public/install.php
 *
 * Aus Sicherheitsgründen sollte das Skript nach erfolgreicher Ausführung
 * mitsamt dem `ToDelete/`-Ordner manuell vom Server entfernt werden.
 */

$projectRoot = dirname(__DIR__);
$toDelete    = $projectRoot . DIRECTORY_SEPARATOR . 'ToDelete';

/**
 * Whitelist: Diese Einträge im Projekt-Root werden für den Betrieb
 * benötigt und bleiben unangetastet.
 */
$keep = [
    'public',
    'src',
    'config',
    'storage',
    'vendor',
    'composer.json',
    'ToDelete', // Zielordner selbst nie verschieben
];

/**
 * Innerhalb von `public/` wird ebenfalls aufgeräumt: nur die wirklich
 * benötigten Dateien bleiben liegen, der Rest (inkl. install.php selbst)
 * wandert nach ToDelete/public/.
 */
$keepInPublic = [
    'index.php',
    '.htaccess',
];

$isCli = PHP_SAPI === 'cli';
$log   = [];

$say = static function (string $msg) use (&$log, $isCli): void {
    $log[] = $msg;
    if ($isCli) {
        echo $msg, PHP_EOL;
    }
};

if (!is_dir($toDelete) && !mkdir($toDelete, 0775, true) && !is_dir($toDelete)) {
    http_response_code(500);
    exit('Cannot create ToDelete directory: ' . $toDelete);
}

/**
 * Verschiebt $src nach $dest. Erstellt Zielverzeichnisse bei Bedarf.
 * Fällt auf rekursives Kopieren+Löschen zurück, wenn rename() scheitert
 * (z.B. über Dateisystem-Grenzen hinweg).
 */
$move = static function (string $src, string $dest) use (&$move): bool {
    $parent = dirname($dest);
    if (!is_dir($parent) && !mkdir($parent, 0775, true) && !is_dir($parent)) {
        return false;
    }
    if (@rename($src, $dest)) {
        return true;
    }
    // Fallback: rekursiv kopieren und löschen
    if (is_dir($src)) {
        if (!is_dir($dest) && !mkdir($dest, 0775, true) && !is_dir($dest)) {
            return false;
        }
        $ok = true;
        foreach (scandir($src) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $ok = $move($src . DIRECTORY_SEPARATOR . $entry,
                        $dest . DIRECTORY_SEPARATOR . $entry) && $ok;
        }
        if ($ok) {
            @rmdir($src);
        }
        return $ok;
    }
    if (!@copy($src, $dest)) {
        return false;
    }
    return @unlink($src);
};

// 1) Projekt-Root durchgehen
$rootEntries = scandir($projectRoot) ?: [];
foreach ($rootEntries as $entry) {
    if ($entry === '.' || $entry === '..') {
        continue;
    }
    if (in_array($entry, $keep, true)) {
        continue;
    }
    $src  = $projectRoot . DIRECTORY_SEPARATOR . $entry;
    $dest = $toDelete    . DIRECTORY_SEPARATOR . $entry;
    if ($move($src, $dest)) {
        $say('moved: ' . $entry);
    } else {
        $say('FAILED: ' . $entry);
    }
}

// 2) public/ aufräumen (install.php selbst inklusive)
$publicDir       = $projectRoot . DIRECTORY_SEPARATOR . 'public';
$toDeletePublic  = $toDelete    . DIRECTORY_SEPARATOR . 'public';
$publicEntries   = scandir($publicDir) ?: [];
foreach ($publicEntries as $entry) {
    if ($entry === '.' || $entry === '..') {
        continue;
    }
    if (in_array($entry, $keepInPublic, true)) {
        continue;
    }
    $src  = $publicDir      . DIRECTORY_SEPARATOR . $entry;
    $dest = $toDeletePublic . DIRECTORY_SEPARATOR . $entry;
    if ($move($src, $dest)) {
        $say('moved: public/' . $entry);
    } else {
        $say('FAILED: public/' . $entry);
    }
}

$say('');
$say('Done. Review ToDelete/ and remove it manually when satisfied.');

if (!$isCli) {
    header('Content-Type: text/plain; charset=utf-8');
    echo implode("\n", $log);
}
