<?php

namespace Tests\Unit\Pipelines;

use App\Application\Commands\Order\CreateOrderCommand;
use App\Domain\Inventory\Models\Stock;
use App\DTOs\Order\CreateOrderDTO;
use App\DTOs\Order\OrderItemDTO;
use App\Exceptions\InsufficientStockException;
use App\Infrastructure\Repositories\Contracts\StockRepositoryInterface;
use App\Pipelines\Order\CheckStockAvailability;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CheckStockAvailabilityTest extends TestCase
{
    private function makeCommand(array $items): CreateOrderCommand
    {
        $dtoItems = array_map(
            fn($i) => new OrderItemDTO(productId: $i['product_id'], quantity: $i['quantity'], unitPrice: 0),
            $items
        );

        $dto = new CreateOrderDTO(
            dealerId:  1,
            createdBy: 1,
            items:     $dtoItems,
            currency:  'TRY',
            notes:     null,
        );

        return new CreateOrderCommand($dto);
    }

    private function makeStock(int $quantity, int $reserved): Stock
    {
        $stock = new Stock(['quantity' => $quantity, 'reserved' => $reserved]);
        return $stock;
    }

    #[Test]
    public function passes_when_stock_sufficient(): void
    {
        $stockRepo = Mockery::mock(StockRepositoryInterface::class);
        $stockRepo->shouldReceive('findByProductOrFail')
                  ->with(1)
                  ->andReturn($this->makeStock(quantity: 50, reserved: 0));

        $command    = $this->makeCommand([['product_id' => 1, 'quantity' => 10]]);
        $pipe       = new CheckStockAvailability($stockRepo);
        $nextCalled = false;

        $pipe->handle($command, function ($cmd) use (&$nextCalled) {
            $nextCalled = true;
            return $cmd;
        });

        $this->assertTrue($nextCalled);
    }

    #[Test]
    public function throws_when_stock_insufficient(): void
    {
        $stockRepo = Mockery::mock(StockRepositoryInterface::class);
        $stockRepo->shouldReceive('findByProductOrFail')
                  ->andReturn($this->makeStock(quantity: 5, reserved: 0));

        $command = $this->makeCommand([['product_id' => 1, 'quantity' => 10]]);
        $pipe    = new CheckStockAvailability($stockRepo);

        $this->expectException(InsufficientStockException::class);

        $pipe->handle($command, fn($c) => $c);
    }

    #[Test]
    public function exception_carries_product_id_available_required(): void
    {
        $stockRepo = Mockery::mock(StockRepositoryInterface::class);
        $stockRepo->shouldReceive('findByProductOrFail')
                  ->with(42)
                  ->andReturn($this->makeStock(quantity: 3, reserved: 0));

        $command = $this->makeCommand([['product_id' => 42, 'quantity' => 10]]);
        $pipe    = new CheckStockAvailability($stockRepo);

        try {
            $pipe->handle($command, fn($c) => $c);
            $this->fail('Exception fırlatılmadı');
        } catch (InsufficientStockException $e) {
            $this->assertEquals(42, $e->productId);
            $this->assertEquals(3,  $e->available);
            $this->assertEquals(10, $e->required);
        }
    }

    #[Test]
    public function checks_all_items_when_all_stock_sufficient(): void
    {
        $stockRepo = Mockery::mock(StockRepositoryInterface::class);
        $stockRepo->shouldReceive('findByProductOrFail')->with(1)->andReturn($this->makeStock(100, 0));
        $stockRepo->shouldReceive('findByProductOrFail')->with(2)->andReturn($this->makeStock(50, 0));
        $stockRepo->shouldReceive('findByProductOrFail')->with(3)->andReturn($this->makeStock(200, 0));

        $command = $this->makeCommand([
            ['product_id' => 1, 'quantity' => 5],
            ['product_id' => 2, 'quantity' => 5],
            ['product_id' => 3, 'quantity' => 5],
        ]);

        $pipe       = new CheckStockAvailability($stockRepo);
        $nextCalled = false;

        $pipe->handle($command, function ($cmd) use (&$nextCalled) {
            $nextCalled = true;
            return $cmd;
        });

        $this->assertTrue($nextCalled);
    }

    #[Test]
    public function throws_on_second_insufficient_product(): void
    {
        $stockRepo = Mockery::mock(StockRepositoryInterface::class);
        $stockRepo->shouldReceive('findByProductOrFail')->with(1)->andReturn($this->makeStock(100, 0));
        $stockRepo->shouldReceive('findByProductOrFail')->with(2)->andReturn($this->makeStock(2, 0));

        $command = $this->makeCommand([
            ['product_id' => 1, 'quantity' => 5],
            ['product_id' => 2, 'quantity' => 10],
        ]);

        $pipe = new CheckStockAvailability($stockRepo);

        try {
            $pipe->handle($command, fn($c) => $c);
            $this->fail('Exception fırlatılmadı');
        } catch (InsufficientStockException $e) {
            $this->assertEquals(2, $e->productId);
        }
    }
}
