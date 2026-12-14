<?php
declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Domain\Model\ApiToken;
use App\Domain\Port\UserRepository;
use InvalidArgumentException;

/**
 * API-Token-Authentifizierung pro Benutzer via Header
 * `Authorization: Bearer <token>`.
 *
 * Quelle der Wahrheit ist das Dateisystem: Benutzer und ihre Tokens werden
 * manuell als Verzeichnis `storage/<sha256(user)>_<sha256(token)>` angelegt.
 * Die Authentifizierung berechnet beide Hashes und prüft die Existenz des
 * entsprechenden Verzeichnisses über {@see FileUserRepository::verify()}.
 *
 * Da der Vergleich rein über sha256-Hashes der bekannten Eingaben erfolgt,
 * ist er deterministisch und nicht direkt anfällig für Timing-Angriffe auf
 * den Token-Klartext (der Klartext wird nie mit einem geheimen Wert
 * char-für-char verglichen).
 */
final class ApiTokenAuthenticator
{
    public function __construct(private UserRepository $users) {}

    /**
     * Authentifiziert den Request für den gegebenen Username.
     * Gibt bei Erfolg das zugehörige ApiToken-Objekt zurück, sonst null.
     *
     * @param array<string,string> $headers
     */
    public function authenticate(array $headers, string $username): ?ApiToken
    {
        $auth = $headers['authorization'] ?? $headers['Authorization'] ?? '';
        if (!is_string($auth) || stripos($auth, 'Bearer ') !== 0) {
            return null;
        }
        $token = substr($auth, 7);
        if ($token === '' || $username === '') {
            return null;
        }
        try {
            $candidate = new ApiToken($token);
            new \App\Domain\Model\Username($username);
        } catch (InvalidArgumentException) {
            return null;
        }
        return $this->users->verify($username, $token) ? $candidate : null;
    }
}
