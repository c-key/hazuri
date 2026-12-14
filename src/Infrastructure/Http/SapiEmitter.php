<?php
declare(strict_types=1);

namespace App\Infrastructure\Http;

use Psr\Http\Message\ResponseInterface;

interface SapiEmitter
{
    public function send(ResponseInterface $response): void;
}
