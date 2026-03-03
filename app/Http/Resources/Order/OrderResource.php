<?php

namespace App\Http\Resources\Order;

use App\Http\Resources\BaseResource;
use Illuminate\Http\Request;

class OrderResource extends BaseResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'order_number'    => $this->order_number,
            'status'          => $this->status,
            'subtotal'        => $this->subtotal,
            'discount_amount' => $this->discount_amount,
            'tax_amount'      => $this->tax_amount,
            'total_amount'    => $this->total_amount,
            'currency'        => $this->currency,
            'notes'           => $this->notes,
            'correlation_id'  => $this->correlation_id,
            'created_at'      => $this->created_at?->toIso8601String(),
            'dealer'          => $this->whenLoaded('dealer', fn() => [
                'id'   => $this->dealer->id,
                'name' => $this->dealer->name,
            ]),
            'items' => $this->whenLoaded('items', fn() =>
                $this->items->map(fn($item) => [
                    'id'          => $item->id,
                    'product_id'  => $item->product_id,
                    'product'     => $item->relationLoaded('product') ? $item->product->name : null,
                    'quantity'    => $item->quantity,
                    'unit_price'  => $item->unit_price,
                    'total_price' => $item->total_price,
                ])
            ),
            'payment' => $this->whenLoaded('payment', fn() => $this->payment ? [
                'status'         => $this->payment->status,
                'gateway'        => $this->payment->gateway,
                'transaction_id' => $this->payment->gateway_ref,
                'processed_at'   => $this->payment->processed_at?->toIso8601String(),
            ] : null),
        ];
    }
}
