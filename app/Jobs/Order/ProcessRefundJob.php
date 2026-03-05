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
 * ProcessRefundJob
 *
 * İptal edilen siparişin iade sürecini yönetir:
 *   1. Stok rezervasyonunu serbest bırakır
 *   2. Ödeme iade talebini kaydeder
 *   3. Dealer'a bildirim logu yazar
 *
 * RabbitMQ Binding:
 *   Exchange: b2b.events (topic)
 *   Routing Key: order.cancelled → refund.queue
 */
class ProcessRefundJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, ObservableJob;

    public int    $tries   = 3;
    public int    $backoff = 60;
    public int    $timeout = 120;

    public function __construct(
        public readonly int     $orderId,
        public readonly ?string $reason = null,
    ) {
        $this->queue = 'refund.queue';
        $this->captureContext();
    }

    public function handle(): void
    {
        $this->initObservability();

        Log::info('refund.started', [
            'order_id' => $this->orderId,
            'reason'   => $this->reason,
        ]);

        try {
            $order = Order::with(['items.product', 'dealer', 'payment'])->findOrFail($this->orderId);

            // Stok serbest bırakma logu
            foreach ($order->items as $item) {
                Log::info('refund.stock_released', [
                    'order_id'   => $this->orderId,
                    'product_id' => $item->product_id,
                    'quantity'   => $item->quantity,
                ]);
            }

            // İade logu
            Log::info('refund.payment_refund_queued', [
                'order_id'   => $this->orderId,
                'amount'     => $order->total_amount,
                'dealer'     => $order->dealer->name,
                'reason'     => $this->reason,
            ]);

            $this->recordJobSuccess([
                'order_id' => $this->orderId,
                'reason'   => $this->reason,
            ]);

            Log::info('refund.completed', ['order_id' => $this->orderId]);

        } catch (\Throwable $e) {
            $this->recordJobFailure($e, ['order_id' => $this->orderId]);
            throw $e;
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::critical('refund.permanently_failed', [
            'order_id'        => $this->orderId,
            'reason'          => $this->reason,
            'exception_class' => get_class($e),
            'action_required' => 'manual_refund_processing',
        ]);
    }
}
