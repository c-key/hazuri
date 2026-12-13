<?php
declare(strict_types=1);

namespace App\Application;

use App\Domain\Model\ApiToken;
use App\Domain\Model\Url;
use App\Domain\Model\Username;
use App\Domain\Port\UrlRepository;

/**
 * Application Service / Use Case: speichert eine URL für einen User.
 * Liefert true wenn neu gespeichert, false wenn bereits vorhanden.
 */
final class SaveUrlService
{
    public function __construct(private UrlRepository $repository) {}

    public function save(Username $user, ApiToken $token, Url $url): bool
    {
        if ($this->repository->exists($user, $token, $url)) {
            return false;
        }
        try {
            $this->repository->save($user, $token, $url);
            return true;
        } catch (\App\Domain\Port\DuplicateUrl) {
            return false;
        }
    }
}
