<?php
declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Domain\Model\ApiToken;

/**
 * API-Token-Authentifizierung pro Benutzer via Header
 * `Authorization: Bearer <token>`.
 *
 * Es wird eine Map `username => token` erwartet. Der Token aus dem Header
 * muss exakt dem für den angefragten Benutzer hinterlegten Token entsprechen.
 * Vergleich erfolgt konstantzeitig (hash_equals).
 */
final class ApiTokenAuthenticator
{
    /** @var array<string,string> */
    private array $tokensByUser;

    /**
     * @param array<string,string> $tokensByUser  Map username => token
     */
    public function __construct(array $tokensByUser)
    {
        // Nur stringbasierte, nicht-leere Einträge übernehmen.
        $clean = [];
        foreach ($tokensByUser as $user => $token) {
            if (is_string($user) && is_string($token) && $token !== '') {
                $clean[$user] = $token;
            }
        }
        $this->tokensByUser = $clean;
    }

    /**
     * Authentifiziert den Request für den gegebenen Username.
     * Gibt bei Erfolg das zugehörige ApiToken-Objekt zurück, sonst null.
     */
    public function authenticate(array $headers, string $username): ?ApiToken
    {
        $auth = $headers['authorization'] ?? $headers['Authorization'] ?? '';
        if (!is_string($auth) || stripos($auth, 'Bearer ') !== 0) {
            return null;
        }
        $token    = substr($auth, 7);
        $expected = $this->tokensByUser[$username] ?? '';
        if ($expected === '' || $token === '') {
            return null;
        }
        if (!hash_equals($expected, $token)) {
            return null;
        }
        return new ApiToken($expected);
    }
}
