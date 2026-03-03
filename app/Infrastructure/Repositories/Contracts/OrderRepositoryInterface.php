<?php

namespace App\Infrastructure\Repositories\Contracts;

use App\Domain\Order\Models\Order;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface OrderRepositoryInterface
{
    public function findOrFail(int $id): Order;
    public function findByOrderNumber(string $orderNumber): ?Order;
    public function paginateForDealer(int $dealerId, int $perPage = 15): LengthAwarePaginator;
    public function paginateAll(array $filters = [], int $perPage = 15): LengthAwarePaginator;
    public function create(array $data): Order;
    public function updateStatus(Order $order, string $status): bool;
    public function findByCorrelationId(string $correlationId): \Illuminate\Database\Eloquent\Collection;
}
