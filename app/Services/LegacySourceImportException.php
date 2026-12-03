<?php

namespace App\Services;

use RuntimeException;

final class LegacySourceImportException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}
