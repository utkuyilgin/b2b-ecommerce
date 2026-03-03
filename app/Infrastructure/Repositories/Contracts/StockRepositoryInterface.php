<?php

namespace App\Infrastructure\Repositories\Contracts;

use App\Domain\Inventory\Models\Stock;

interface StockRepositoryInterface
{
    public function findByProduct(int $productId): ?Stock;
    public function findByProductOrFail(int $productId): Stock;
    public function reserve(int $productId, int $quantity): void;
    public function release(int $productId, int $quantity): void;
    public function increment(int $productId, int $quantity): void;
    public function decrement(int $productId, int $quantity): void;
}
