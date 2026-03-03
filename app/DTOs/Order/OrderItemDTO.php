<?php

namespace App\DTOs\Order;

readonly class OrderItemDTO
{
    public function __construct(
        public int   $productId,
        public int   $quantity,
        public float $unitPrice,
    ) {}

    public function totalPrice(): float
    {
        return $this->unitPrice * $this->quantity;
    }
}
