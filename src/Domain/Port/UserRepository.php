<?php
declare(strict_types=1);

namespace App\Domain\Port;

/**
 * Port (Hexagonal): User-/Token-Verifikation.
 *
 * Konkrete Adapter (z.B. {@see \App\Infrastructure\Persistence\FileUserRepository})
 * prüfen, ob ein Benutzer mit dem gegebenen Token bekannt ist. Der Port
 * abstrahiert die Persistenz und ermöglicht u.a. das Mocken in Tests
 * (London-Style).
 */
interface UserRepository
{
    /**
     * Prüft, ob für (Username, Token-Klartext) eine gültige Hinterlegung
     * existiert.
     */
    public function verify(string $username, string $token): bool;

    /**
     * Prüft, ob der Benutzer (unabhängig vom Token) registriert ist.
     */
    public function hasUser(string $username): bool;
}
