<?php

namespace Tests\Unit\Domain\Inventory;

use App\Domain\Inventory\Models\Stock;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StockTest extends TestCase
{
    #[Test]
    public function available_returns_quantity_minus_reserved(): void
    {
        $stock = new Stock(['quantity' => 50, 'reserved' => 10]);

        $this->assertEquals(40, $stock->available());
    }

    #[Test]
    public function has_stock_returns_true_when_enough(): void
    {
        $stock = new Stock(['quantity' => 50, 'reserved' => 10]);

        $this->assertTrue($stock->hasStock(30));
    }

    #[Test]
    public function has_stock_returns_false_when_not_enough(): void
    {
        $stock = new Stock(['quantity' => 20, 'reserved' => 10]);

        $this->assertFalse($stock->hasStock(30));
    }

    #[Test]
    public function has_stock_returns_true_for_exact_quantity(): void
    {
        $stock = new Stock(['quantity' => 50, 'reserved' => 20]);

        $this->assertTrue($stock->hasStock(30));
    }

    #[Test]
    public function has_stock_returns_false_when_fully_reserved(): void
    {
        $stock = new Stock(['quantity' => 10, 'reserved' => 10]);

        $this->assertFalse($stock->hasStock(1));
    }

    #[Test]
    public function available_returns_zero_when_reserved_equals_quantity(): void
    {
        $stock = new Stock(['quantity' => 25, 'reserved' => 25]);

        $this->assertEquals(0, $stock->available());
    }
}
