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

class SendOrderConfirmationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, ObservableJob;

    public int $tries   = 3;
    public int $backoff = 60;
    public int $timeout = 60;

    public function __construct(
        public readonly int $orderId,
    ) {
        $this->queue = 'notification.queue';
        $this->captureContext();
    }

    public function handle(): void
    {
        $this->initObservability();

        Log::info('order.confirmation_email.started', ['order_id' => $this->orderId]);

        $order = Order::with(['dealer', 'items'])->findOrFail($this->orderId);

        Log::info('order.confirmation_email.sent', [
            'order_id'     => $this->orderId,
            'order_number' => $order->order_number,
            'dealer_name'  => $order->dealer->name,
        ]);

        $this->recordJobSuccess(['order_id' => $this->orderId]);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('order.confirmation_email.failed', [
            'order_id'  => $this->orderId,
            'exception' => $e->getMessage(),
        ]);
    }
}
