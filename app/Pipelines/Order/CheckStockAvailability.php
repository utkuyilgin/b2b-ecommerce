<?php

namespace App\Pipelines\Order;

use App\Application\Commands\Order\CreateOrderCommand;
use App\Exceptions\InsufficientStockException;
use App\Infrastructure\Repositories\Contracts\StockRepositoryInterface;
use Illuminate\Support\Facades\Log;

class CheckStockAvailability
{
    public function __construct(
        private readonly StockRepositoryInterface $stocks,
    ) {}

    public function handle(CreateOrderCommand $command, \Closure $next): mixed
    {
        foreach ($command->dto->items as $item) {
            $stock = $this->stocks->findByProductOrFail($item->productId);

            if (! $stock->hasStock($item->quantity)) {
                Log::warning('order.insufficient_stock', [
                    'product_id' => $item->productId,
                    'available'  => $stock->available(),
                    'required'   => $item->quantity,
                ]);

                throw new InsufficientStockException(
                    productId: $item->productId,
                    available: $stock->available(),
                    required:  $item->quantity,
                );
            }
        }

        return $next($command);
    }
}
