<?php

namespace App\Infrastructure\Repositories\Contracts;

use App\Domain\Catalog\Models\Product;
use App\DTOs\Product\ProductFilterDTO;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface ProductRepositoryInterface
{
    public function findOrFail(int $id): Product;
    public function findBySku(string $sku): ?Product;
    public function paginate(ProductFilterDTO $filter): LengthAwarePaginator;
    public function create(array $data): Product;
    public function update(Product $product, array $data): bool;
    public function delete(Product $product): bool;
}
