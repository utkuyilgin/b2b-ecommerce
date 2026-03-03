<?php

namespace App\Listeners\Payment;

use App\Events\Payment\PaymentProcessed;
use Illuminate\Support\Facades\Log;

class UpdateOrderOnPaymentProcessed
{
    public function handle(PaymentProcessed $event): void
    {
        if ($event->result->success) {
            // Sipariş zaten confirmed veya daha ileri bir durumdaysa geçiş yapma
            $alreadyAdvanced = in_array($event->order->status, [
                'confirmed', 'processing', 'shipped', 'delivered',
            ]);

            if (! $alreadyAdvanced) {
                $event->order->stateMachine()->transitionTo('confirmed');
            }

            Log::info('order.confirmed_after_payment', [
                'order_id'        => $event->order->id,
                'transaction_id'  => $event->result->transactionId,
                'previous_status' => $event->order->status,
                'skipped'         => $alreadyAdvanced,
            ]);
        }
    }
}
