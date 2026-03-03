<?php

namespace App\Listeners\Order;

use App\Events\Order\OrderStatusChanged;
use Illuminate\Support\Facades\Log;

class NotifyDealerOnStatusChange
{
    public function handle(OrderStatusChanged $event): void
    {
        Log::info('order.dealer_notified', [
            'order_id'    => $event->order->id,
            'dealer_id'   => $event->order->dealer_id,
            'from_status' => $event->fromStatus,
            'to_status'   => $event->toStatus,
        ]);
        // Gerçek bildirim (email/SMS) buraya eklenir
    }
}
