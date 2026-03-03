<?php

namespace App\Domain\Order\States;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderStatusHistory;
use App\Events\Order\OrderStatusChanged;
use App\Exceptions\InvalidOrderTransitionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderStateMachine
{
    private const TRANSITIONS = [
        'pending'    => ['confirmed', 'cancelled'],
        'confirmed'  => ['processing', 'cancelled'],
        'processing' => ['shipped', 'cancelled'],
        'shipped'    => ['delivered'],
        'delivered'  => [],
        'cancelled'  => [],
    ];

    public function __construct(private Order $order) {}

    public function canTransitionTo(string $newStatus): bool
    {
        return in_array($newStatus, self::TRANSITIONS[$this->order->status] ?? []);
    }

    public function transitionTo(string $newStatus, ?int $changedBy = null, ?string $note = null): void
    {
        if (! $this->canTransitionTo($newStatus)) {
            throw new InvalidOrderTransitionException(
                from: $this->order->status,
                to:   $newStatus,
            );
        }

        $oldStatus = $this->order->status;

        DB::transaction(function () use ($newStatus, $oldStatus, $changedBy, $note) {
            $this->order->update(['status' => $newStatus]);

            OrderStatusHistory::create([
                'order_id'    => $this->order->id,
                'from_status' => $oldStatus,
                'to_status'   => $newStatus,
                'changed_by'  => $changedBy,
                'note'        => $note,
            ]);
        });

        event(new OrderStatusChanged($this->order, $oldStatus, $newStatus));

        Log::info('order.status_changed', [
            'order_id'   => $this->order->id,
            'from'       => $oldStatus,
            'to'         => $newStatus,
            'changed_by' => $changedBy,
        ]);
    }
}
