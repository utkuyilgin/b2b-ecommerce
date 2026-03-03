<?php

namespace App\Http\Resources\Product;

use App\Http\Resources\BaseResource;
use Illuminate\Http\Request;

class ProductResource extends BaseResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'sku'          => $this->sku,
            'name'         => $this->name,
            'description'  => $this->description,
            'base_price'   => $this->base_price,
            'currency'     => $this->currency,
            'unit'         => $this->unit,
            'min_quantity' => $this->min_quantity,
            'status'       => $this->status,
            'category'     => $this->whenLoaded('category', fn() => [
                'id'   => $this->category->id,
                'name' => $this->category->name,
            ]),
            'stock' => $this->whenLoaded('stock', fn() => $this->stock ? [
                'quantity'  => $this->stock->quantity,
                'reserved'  => $this->stock->reserved,
                'available' => $this->stock->available(),
            ] : null),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
