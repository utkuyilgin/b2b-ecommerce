<?php

namespace Tests\Unit\Domain\Order;

use App\DTOs\Order\OrderItemDTO;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OrderItemDTOTest extends TestCase
{
    #[Test]
    public function total_price_returns_unit_times_quantity(): void
    {
        $dto = new OrderItemDTO(productId: 1, quantity: 3, unitPrice: 100.0);

        $this->assertEquals(300.0, $dto->totalPrice());
    }

    #[Test]
    public function total_price_with_decimal_unit_price(): void
    {
        $dto = new OrderItemDTO(productId: 1, quantity: 2, unitPrice: 99.99);

        $this->assertEqualsWithDelta(199.98, $dto->totalPrice(), 0.001);
    }

    #[Test]
    public function total_price_with_quantity_one(): void
    {
        $dto = new OrderItemDTO(productId: 1, quantity: 1, unitPrice: 500.0);

        $this->assertEquals(500.0, $dto->totalPrice());
    }

    #[Test]
    public function total_price_with_large_quantity(): void
    {
        $dto = new OrderItemDTO(productId: 1, quantity: 1000, unitPrice: 9.99);

        $this->assertEqualsWithDelta(9990.0, $dto->totalPrice(), 0.01);
    }
}
