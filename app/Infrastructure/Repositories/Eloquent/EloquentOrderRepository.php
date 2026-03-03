<?php

namespace App\Infrastructure\Repositories\Eloquent;

use App\Domain\Order\Models\Order;
use App\Infrastructure\Repositories\Contracts\OrderRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class EloquentOrderRepository implements OrderRepositoryInterface
{
    public function findOrFail(int $id): Order
    {
        return Order::with(['items.product', 'dealer', 'payment', 'invoice'])->findOrFail($id);
    }

    public function findByOrderNumber(string $orderNumber): ?Order
    {
        return Order::where('order_number', $orderNumber)->first();
    }

    public function paginateForDealer(int $dealerId, int $perPage = 15): LengthAwarePaginator
    {
        return Order::with(['items'])
            ->forDealer($dealerId)
            ->latest()
            ->paginate($perPage);
    }

    public function paginateAll(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Order::with(['dealer', 'items'])->latest();

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (!empty($filters['dealer_id'])) {
            $query->where('dealer_id', $filters['dealer_id']);
        }

        return $query->paginate($perPage);
    }

    public function create(array $data): Order
    {
        return Order::create($data);
    }

    public function updateStatus(Order $order, string $status): bool
    {
        return $order->update(['status' => $status]);
    }

    public function findByCorrelationId(string $correlationId): Collection
    {
        return Order::byCorrelation($correlationId)->get();
    }
}
