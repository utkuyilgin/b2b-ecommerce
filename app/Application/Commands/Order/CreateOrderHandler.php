<?php

namespace App\Application\Commands\Order;

use App\Domain\Catalog\Models\Product;
use App\Domain\Dealer\Models\Dealer;
use App\Domain\Order\Models\Order;
use App\Infrastructure\Repositories\Contracts\DealerRepositoryInterface;
use App\Infrastructure\Repositories\Contracts\OrderRepositoryInterface;
use App\Infrastructure\Repositories\Contracts\StockRepositoryInterface;
use App\Traits\HasObservability;
use Illuminate\Pipeline\Pipeline;

class CreateOrderHandler
{
    use HasObservability;

    public function __construct(
        private readonly OrderRepositoryInterface  $orders,
        private readonly DealerRepositoryInterface $dealers,
        private readonly StockRepositoryInterface  $stocks,
    ) {}

    public function handle(CreateOrderCommand $command): Order
    {
        $this->logOperationStart('order.create', [
            'dealer_id'  => $command->dto->dealerId,
            'item_count' => count($command->dto->items),
        ]);

        return $this->measureOperation('order.create', function () use ($command) {
            // Dealer'ı yükle
            $command->dealer = $this->dealers->findOrFail($command->dto->dealerId);

            // Ürünleri yükle
            foreach ($command->dto->items as $item) {
                $command->products[$item->productId] = Product::with(['priceGroups', 'stock'])
                    ->findOrFail($item->productId);
            }

            // İlk toplam tahmini (ApplyDealerDiscount sonrası güncellenecek)
            $command->calculatedTotal = collect($command->dto->items)
                ->sum(fn($i) => $i->quantity * (float) $command->products[$i->productId]->base_price);

            return app(Pipeline::class)
                ->send($command)
                ->through([
                    \App\Pipelines\Order\ValidateCreditLimit::class,
                    \App\Pipelines\Order\CheckStockAvailability::class,
                    \App\Pipelines\Order\ApplyDealerDiscount::class,
                    \App\Pipelines\Order\CreateOrderRecord::class,
                    \App\Pipelines\Order\ReserveStock::class,
                    \App\Pipelines\Order\DispatchOrderJobs::class,
                ])
                ->then(fn(CreateOrderCommand $cmd) => $cmd->order);
        });
    }
}
