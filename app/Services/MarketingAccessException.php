<?php

namespace App\Services;

use RuntimeException;

final class MarketingAccessException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}
