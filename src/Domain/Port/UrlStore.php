<?php
declare(strict_types=1);

namespace App\Domain\Port;

use App\Domain\Model\ApiToken;
use App\Domain\Model\Url;
use App\Domain\Model\Username;

/**
 * Port (Hexagonal Architecture): Datenbank-Persistenzgrenze für importierte URLs.
 *
 * Getrennt vom {@see UrlRepository}, da dieser die (dateibasierte) Quelle abbildet,
 * während der Store das Ziel (SQLite/Turso) darstellt.
 */
interface UrlStore
{
    /**
     * Idempotentes Einfügen. Liefert true, wenn ein neuer Datensatz angelegt wurde,
     * false, wenn die (user, token, url)-Kombination bereits vorhanden war.
     */
    public function store(Username $user, ApiToken $token, Url $url): bool;

    /**
     * Wie {@see self::store()}, jedoch anhand bereits vorliegender Hashes
     * (z.B. beim Import aus dem Dateisystem, wo der Klartext des Users
     * bzw. Tokens nicht mehr verfügbar ist).
     *
     * @param string $userHash  sha256-Hex des Usernames (64 Zeichen)
     * @param string $tokenHash sha256-Hex des Tokens    (64 Zeichen)
     */
    public function storeByHash(string $userHash, string $tokenHash, Url $url): bool;
}
