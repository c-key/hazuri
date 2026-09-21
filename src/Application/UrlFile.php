<?php
declare(strict_types=1);

namespace App\Application;

/**
 * Immutable Value Object: beschreibt eine einzelne, noch zu importierende
 * URL-Datei, die vom {@see UrlFileCollector} zusammengesammelt wurde.
 *
 * Enthält die für den Import nötigen Kontextinformationen: den User- und
 * Token-Hash (aus dem Verzeichnisnamen `<userhash>_<tokenhash>`) sowie den
 * absoluten Pfad zur Datei im `urls/`-Unterordner.
 */
final class UrlFile
{
    public function __construct(
        private readonly string $userHash,
        private readonly string $tokenHash,
        private readonly string $path
    ) {}

    public function userHash(): string
    {
        return $this->userHash;
    }

    public function tokenHash(): string
    {
        return $this->tokenHash;
    }

    public function path(): string
    {
        return $this->path;
    }
}
