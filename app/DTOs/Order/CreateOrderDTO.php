<?php

namespace App\DTOs\Order;

readonly class CreateOrderDTO
{
    /**
     * @param OrderItemDTO[] $items
     */
    public function __construct(
        public int    $dealerId,
        public int    $createdBy,
        public array  $items,
        public string $currency = 'TRY',
        public ?string $notes   = null,
    ) {}
}
