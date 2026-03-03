<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Catalog\Models\Product;
use App\Domain\Inventory\Models\Stock;
use App\Domain\Inventory\Models\StockMovement;
use App\Infrastructure\Repositories\Contracts\StockRepositoryInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventoryController extends BaseApiController
{
    public function __construct(
        private readonly StockRepositoryInterface $stocks,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $stocks = Stock::with('product:id,sku,name,status')
            ->orderByDesc('updated_at')
            ->paginate($request->integer('per_page', 20));

        return response()->json([
            'data' => $stocks->map(fn($s) => [
                'product_id'   => $s->product_id,
                'product_sku'  => $s->product?->sku,
                'product_name' => $s->product?->name,
                'quantity'     => $s->quantity,
                'reserved'     => $s->reserved,
                'available'    => $s->available(),
                'updated_at'   => $s->updated_at?->toIso8601String(),
            ]),
            'meta' => [
                'total'          => $stocks->total(),
                'correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a',
            ],
        ]);
    }

    public function updateStock(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'quantity'  => 'required|integer',
            'type'      => 'required|in:in,out,adjustment',
            'note'      => 'nullable|string|max:500',
        ]);

        $product = Product::findOrFail($id);
        $stock   = Stock::firstOrCreate(
            ['product_id' => $id],
            ['quantity' => 0, 'reserved' => 0]
        );

        DB::transaction(function () use ($stock, $validated, $id, $request) {
            if ($validated['type'] === 'in') {
                $this->stocks->increment($id, $validated['quantity']);
            } elseif ($validated['type'] === 'out') {
                $this->stocks->decrement($id, $validated['quantity']);
            } else {
                DB::table('stocks')
                    ->where('product_id', $id)
                    ->update(['quantity' => $validated['quantity'], 'updated_at' => now()]);
            }

            StockMovement::create([
                'product_id' => $id,
                'type'       => $validated['type'],
                'quantity'   => $validated['quantity'],
                'note'       => $validated['note'] ?? null,
            ]);
        });

        return $this->success([
            'product_id' => $id,
            'stock'      => $stock->fresh(),
        ]);
    }
}
