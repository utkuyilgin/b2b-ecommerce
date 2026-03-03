<?php

namespace App\Exceptions;

use RuntimeException;

class CreditLimitExceededException extends RuntimeException
{
    public function __construct(
        public readonly float $available,
        public readonly float $required,
    ) {
        parent::__construct(
            "Kredi limiti yetersiz. Mevcut: {$available}, Gereken: {$required}"
        );
    }
}
