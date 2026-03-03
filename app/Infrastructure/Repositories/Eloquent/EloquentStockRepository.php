<?php

namespace App\Infrastructure\Repositories\Eloquent;

use App\Domain\Inventory\Models\Stock;
use App\Infrastructure\Repositories\Contracts\StockRepositoryInterface;
use Illuminate\Support\Facades\DB;

class EloquentStockRepository implements StockRepositoryInterface
{
    public function findByProduct(int $productId): ?Stock
    {
        return Stock::where('product_id', $productId)->first();
    }

    public function findByProductOrFail(int $productId): Stock
    {
        return Stock::where('product_id', $productId)->firstOrFail();
    }

    public function reserve(int $productId, int $quantity): void
    {
        DB::table('stocks')
            ->where('product_id', $productId)
            ->increment('reserved', $quantity, ['updated_at' => now()]);
    }

    public function release(int $productId, int $quantity): void
    {
        DB::table('stocks')
            ->where('product_id', $productId)
            ->decrement('reserved', $quantity, ['updated_at' => now()]);
    }

    public function increment(int $productId, int $quantity): void
    {
        DB::table('stocks')
            ->where('product_id', $productId)
            ->increment('quantity', $quantity, ['updated_at' => now()]);
    }

    public function decrement(int $productId, int $quantity): void
    {
        DB::table('stocks')
            ->where('product_id', $productId)
            ->decrement('quantity', $quantity, ['updated_at' => now()]);
    }
}
