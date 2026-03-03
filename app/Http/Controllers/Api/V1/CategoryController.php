<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Catalog\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CategoryController extends BaseApiController
{
    public function index(): JsonResponse
    {
        $categories = Category::withCount('products')->orderBy('name')->get();
        return $this->success($categories);
    }

    public function show(int $id): JsonResponse
    {
        $category = Category::with('children')->findOrFail($id);
        return $this->success($category);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name'      => 'required|string|max:255',
            'parent_id' => 'nullable|exists:categories,id',
        ]);
        $data['slug'] = Str::slug($data['name']) . '-' . uniqid();
        $category = Category::create($data);
        return $this->created($category);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $category = Category::findOrFail($id);
        $data = $request->validate([
            'name'      => 'sometimes|string|max:255',
            'parent_id' => 'nullable|exists:categories,id',
        ]);
        $category->update($data);
        return $this->success($category->fresh());
    }

    public function destroy(int $id): JsonResponse
    {
        $category = Category::withCount('products')->findOrFail($id);

        if ($category->products_count > 0) {
            return $this->error(
                "Bu kategoriye bağlı {$category->products_count} ürün var. Önce ürünleri başka kategoriye taşıyın.",
                422,
                ['products_count' => $category->products_count],
                'CATEGORY_HAS_PRODUCTS'
            );
        }

        $category->delete();
        return $this->noContent();
    }
}
