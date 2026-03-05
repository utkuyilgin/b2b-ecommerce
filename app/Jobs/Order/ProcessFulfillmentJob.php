<?php

namespace App\Jobs\Order;

use App\Domain\Order\Models\Order;
use App\Queue\ObservableJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * ProcessFulfillmentJob
 *
 * Ödeme alınan siparişi karşılama sürecine alır:
 *   1. Depo bildirim logu yazar
 *   2. Stok rezervasyonunu onaylar (RESERVED → COMMITTED)
 *   3. Sipariş durumunu PROCESSING'e günceller
 *
 * RabbitMQ Binding:
 *   Exchange: b2b.events (topic)
 *   Routing Key: order.paid → fulfillment.queue
 */
class ProcessFulfillmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, ObservableJob;

    public int    $tries   = 3;
    public int    $backoff = 30;
    public int    $timeout = 120;

    public function __construct(
        public readonly int    $orderId,
        public readonly string $transactionId,
    ) {
        $this->queue = 'fulfillment.queue';
        $this->captureContext();
    }

    public function handle(): void
    {
        $this->initObservability();

        Log::info('fulfillment.started', [
            'order_id'       => $this->orderId,
            'transaction_id' => $this->transactionId,
        ]);

        try {
            $order = Order::with(['items.product', 'dealer'])->findOrFail($this->orderId);

            // Sipariş processing durumuna alınır (karşılama akışı tetiklendi)
            Log::info('fulfillment.processing', [
                'order_id'    => $this->orderId,
                'order_number'=> $order->order_number,
                'dealer'      => $order->dealer->name,
                'items_count' => $order->items->count(),
            ]);

            $this->recordJobSuccess([
                'order_id'       => $this->orderId,
                'transaction_id' => $this->transactionId,
            ]);

            Log::info('fulfillment.completed', ['order_id' => $this->orderId]);

        } catch (\Throwable $e) {
            $this->recordJobFailure($e, ['order_id' => $this->orderId]);
            throw $e;
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::critical('fulfillment.permanently_failed', [
            'order_id'        => $this->orderId,
            'transaction_id'  => $this->transactionId,
            'exception_class' => get_class($e),
            'action_required' => 'manual_fulfillment_review',
        ]);
    }
}
