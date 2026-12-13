<?php
declare(strict_types=1);

namespace App\Infrastructure\Http;

/**
 * Minimaler HTTP-Response-Helper (kein Framework).
 */
final class Response
{
    public static function json(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
    }
}
