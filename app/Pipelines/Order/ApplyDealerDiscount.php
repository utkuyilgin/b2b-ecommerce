<?php

namespace App\Pipelines\Order;

use App\Application\Commands\Order\CreateOrderCommand;
use App\DTOs\Order\OrderItemDTO;

class ApplyDealerDiscount
{
    public function handle(CreateOrderCommand $command, \Closure $next): mixed
    {
        $priceGroup = $command->dealer->price_group;

        // Bayi fiyat grubuna göre ürün fiyatını güncelle
        foreach ($command->dto->items as $item) {
            $product = $command->products[$item->productId];
            $price   = $product->getPriceForGroup($priceGroup);

            // DTO'yu güncel fiyatla yeniden oluştur
            $command->resolvedItems[$item->productId] = new OrderItemDTO(
                productId: $item->productId,
                quantity:  $item->quantity,
                unitPrice: $price,
            );
        }

        // Toplam tutarı yeniden hesapla
        $subtotal = collect($command->resolvedItems)
            ->sum(fn(OrderItemDTO $i) => $i->totalPrice());

        $discountRate = match ($priceGroup) {
            'premium' => 0.05,
            'vip'     => 0.10,
            default   => 0.00,
        };

        $command->subtotal        = $subtotal;
        $command->discountAmount  = round($subtotal * $discountRate, 4);
        $command->taxAmount       = round(($subtotal - $command->discountAmount) * 0.18, 4);
        $command->calculatedTotal = $subtotal - $command->discountAmount + $command->taxAmount;

        return $next($command);
    }
}
