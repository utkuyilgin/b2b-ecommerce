<?php

namespace App\Jobs\Order;

use App\Domain\Order\Models\Order;
use App\Domain\Payment\Models\Invoice;
use App\Queue\ObservableJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GenerateInvoiceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels, ObservableJob;

    public int $tries   = 3;
    public int $backoff = 30;
    public int $timeout = 120;

    public function __construct(
        public readonly int $orderId,
    ) {
        $this->captureContext();
    }

    public function handle(): void
    {
        $this->initObservability();

        Log::info('invoice.generation.started', ['order_id' => $this->orderId]);

        try {
            $order = Order::with(['items.product', 'dealer', 'payment'])->findOrFail($this->orderId);

            $invoiceNumber = sprintf('INV-%s-%06d', date('Y'), $order->id);

            Invoice::create([
                'order_id'       => $order->id,
                'invoice_number' => $invoiceNumber,
                'amount'         => $order->total_amount,
                'issued_at'      => now(),
                'due_date'       => now()->addDays(30),
            ]);

            $this->recordJobSuccess(['order_id' => $this->orderId, 'invoice_number' => $invoiceNumber]);
            Log::info('invoice.generation.completed', ['order_id' => $this->orderId, 'invoice_number' => $invoiceNumber]);

        } catch (\Throwable $e) {
            $this->recordJobFailure($e, ['order_id' => $this->orderId]);
            throw $e;
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::critical('invoice.generation.permanently_failed', [
            'order_id'        => $this->orderId,
            'exception_class' => get_class($e),
            'action_required' => 'manual_invoice_generation',
        ]);
    }
}
