<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Catalog\Models\Product;
use App\DTOs\Product\ProductFilterDTO;
use App\Http\Resources\Product\ProductResource;
use App\Infrastructure\Repositories\Contracts\ProductRepositoryInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ProductController extends BaseApiController
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filter = new ProductFilterDTO(
            categoryId: $request->integer('category_id') ?: null,
            status:     $request->input('status', 'active'),
            search:     $request->input('search'),
            minPrice:   $request->float('min_price') ?: null,
            maxPrice:   $request->float('max_price') ?: null,
            perPage:    $request->integer('per_page', 15),
            sortBy:     $request->input('sort_by', 'created_at'),
            sortDir:    $request->input('sort_dir', 'desc'),
        );

        $paginator = $this->products->paginate($filter);

        return $this->paginated($paginator, ProductResource::class);
    }

    public function show(int $id): JsonResponse
    {
        $product = $this->products->findOrFail($id);
        return $this->success(new ProductResource($product));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category_id'  => 'required|exists:categories,id',
            'sku'          => 'required|string|unique:products,sku',
            'name'         => 'required|string|max:255',
            'description'  => 'nullable|string',
            'base_price'   => 'required|numeric|min:0',
            'currency'     => 'sometimes|string|size:3',
            'unit'         => 'sometimes|string|max:20',
            'min_quantity' => 'sometimes|integer|min:1',
        ]);

        $data['supplier_id'] = $request->user()->id;

        $product = $this->products->create($data);

        return $this->created(new ProductResource($product));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $product = $this->products->findOrFail($id);

        $data = $request->validate([
            'name'        => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'base_price'  => 'sometimes|numeric|min:0',
            'status'      => 'sometimes|in:active,inactive,discontinued',
        ]);

        $this->products->update($product, $data);

        return $this->success(new ProductResource($product->fresh()));
    }

    public function destroy(int $id): JsonResponse
    {
        $product = $this->products->findOrFail($id);
        $this->products->delete($product);

        return $this->noContent();
    }
}
