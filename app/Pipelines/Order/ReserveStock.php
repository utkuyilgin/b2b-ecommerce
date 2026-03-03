<?php

namespace App\Pipelines\Order;

use App\Application\Commands\Order\CreateOrderCommand;
use App\Domain\Inventory\Models\StockMovement;
use App\Infrastructure\Repositories\Contracts\StockRepositoryInterface;
use Illuminate\Support\Facades\DB;

class ReserveStock
{
    public function __construct(
        private readonly StockRepositoryInterface $stocks,
    ) {}

    public function handle(CreateOrderCommand $command, \Closure $next): mixed
    {
        DB::transaction(function () use ($command) {
            foreach ($command->resolvedItems as $item) {
                $this->stocks->reserve($item->productId, $item->quantity);

                StockMovement::create([
                    'product_id' => $item->productId,
                    'order_id'   => $command->order->id,
                    'type'       => 'reserve',
                    'quantity'   => $item->quantity,
                    'note'       => "Sipariş #{$command->order->order_number} rezervasyonu",
                ]);
            }
        });

        return $next($command);
    }
}
