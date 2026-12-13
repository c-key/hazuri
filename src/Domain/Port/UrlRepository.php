<?php
declare(strict_types=1);

namespace App\Domain\Port;

use App\Domain\Model\ApiToken;
use App\Domain\Model\Url;
use App\Domain\Model\Username;

/**
 * Port (Hexagonal Architecture): Persistenzgrenze der Domäne.
 *
 * Der ApiToken wird mit übergeben, damit der zugehörige Speicherort
 * (Verzeichnis) zusätzlich an den Token gebunden ist.
 */
interface UrlRepository
{
    public function exists(Username $user, ApiToken $token, Url $url): bool;

    /** @return \App\Shared\Result\Result<Url, DuplicateUrl> */
    public function save(Username $user, ApiToken $token, Url $url): \App\Shared\Result\Result;
}
