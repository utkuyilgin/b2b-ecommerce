<?php

namespace App\Exceptions;

use RuntimeException;

class InsufficientStockException extends RuntimeException
{
    public function __construct(
        public readonly int $productId,
        public readonly int $available,
        public readonly int $required,
    ) {
        parent::__construct(
            "Ürün #{$productId} için stok yetersiz. Mevcut: {$available}, Gereken: {$required}"
        );
    }
}
