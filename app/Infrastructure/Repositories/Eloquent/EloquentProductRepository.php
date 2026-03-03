<?php

namespace App\Infrastructure\Repositories\Eloquent;

use App\Domain\Catalog\Models\Product;
use App\DTOs\Product\ProductFilterDTO;
use App\Infrastructure\Repositories\Contracts\ProductRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class EloquentProductRepository implements ProductRepositoryInterface
{
    public function findOrFail(int $id): Product
    {
        return Product::with(['category', 'stock', 'priceGroups'])->findOrFail($id);
    }

    public function findBySku(string $sku): ?Product
    {
        return Product::where('sku', $sku)->first();
    }

    public function paginate(ProductFilterDTO $filter): LengthAwarePaginator
    {
        $query = Product::with(['category', 'stock'])
            ->when($filter->status, fn($q) => $q->where('status', $filter->status))
            ->when($filter->categoryId, fn($q) => $q->where('category_id', $filter->categoryId))
            ->when($filter->search, fn($q) => $q->where('name', 'like', "%{$filter->search}%"))
            ->when($filter->minPrice, fn($q) => $q->where('base_price', '>=', $filter->minPrice))
            ->when($filter->maxPrice, fn($q) => $q->where('base_price', '<=', $filter->maxPrice))
            ->orderBy($filter->sortBy, $filter->sortDir);

        return $query->paginate($filter->perPage);
    }

    public function create(array $data): Product
    {
        return Product::create($data);
    }

    public function update(Product $product, array $data): bool
    {
        return $product->update($data);
    }

    public function delete(Product $product): bool
    {
        return (bool) $product->delete();
    }
}
