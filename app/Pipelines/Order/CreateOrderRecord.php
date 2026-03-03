<?php

namespace App\Pipelines\Order;

use App\Application\Commands\Order\CreateOrderCommand;
use App\Tracing\TraceManager;
use Illuminate\Support\Facades\DB;

class CreateOrderRecord
{
    public function handle(CreateOrderCommand $command, \Closure $next): mixed
    {
        DB::transaction(function () use ($command) {
            $order = \App\Domain\Order\Models\Order::create([
                'order_number'    => $this->generateOrderNumber(),
                'dealer_id'       => $command->dto->dealerId,
                'created_by'      => $command->dto->createdBy,
                'status'          => 'pending',
                'subtotal'        => $command->subtotal,
                'discount_amount' => $command->discountAmount,
                'tax_amount'      => $command->taxAmount,
                'total_amount'    => $command->calculatedTotal,
                'currency'        => $command->dto->currency,
                'notes'           => $command->dto->notes,
                'correlation_id'  => app()->bound('correlation_id') ? app('correlation_id') : 'n/a',
                'trace_id'        => app(TraceManager::class)->getContext()?->traceId,
            ]);

            // Sipariş kalemlerini oluştur
            foreach ($command->resolvedItems as $item) {
                $order->items()->create([
                    'product_id'  => $item->productId,
                    'quantity'    => $item->quantity,
                    'unit_price'  => $item->unitPrice,
                    'total_price' => $item->totalPrice(),
                ]);
            }

            $command->order = $order;
        });

        return $next($command);
    }

    private function generateOrderNumber(): string
    {
        $year    = date('Y');
        $lastId  = \App\Domain\Order\Models\Order::max('id') ?? 0;
        return sprintf('ORD-%s-%06d', $year, $lastId + 1);
    }
}
