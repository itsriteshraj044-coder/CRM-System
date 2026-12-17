<?php
declare(strict_types=1);

namespace App\Core;

class HttpException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message = '', public readonly array $headers = [])
    {
        parent::__construct($message ?: (Response::STATUS_TEXT[$status] ?? 'Error'), $status);
    }
}
