<?php

namespace App\Application\Commands\Payment;

use App\Domain\Payment\Models\Payment;
use App\DTOs\Payment\PaymentResultDTO;
use App\Events\Payment\PaymentProcessed;
use App\Exceptions\CircuitBreaker;
use App\Infrastructure\Repositories\Contracts\OrderRepositoryInterface;
use App\Infrastructure\Services\Payment\PaymentGatewayInterface;
use App\Metrics\MetricsCollector;
use App\Traits\HasObservability;

class ProcessPaymentHandler
{
    use HasObservability;

    public function __construct(
        private readonly PaymentGatewayInterface  $gateway,
        private readonly OrderRepositoryInterface $orders,
    ) {}

    public function handle(ProcessPaymentCommand $command): PaymentResultDTO
    {
        $order = $this->orders->findOrFail($command->orderId);

        $this->logOperationStart('payment.process', [
            'order_id'     => $order->id,
            'order_number' => $order->order_number,
            'amount'       => $order->total_amount,
        ]);

        $start = microtime(true);

        try {
            $result = CircuitBreaker::call(
                service: 'payment-gateway',
                operation: fn() => $this->gateway->charge(
                    amount:    (float) $order->total_amount,
                    currency:  $order->currency,
                    reference: $order->order_number,
                    metadata:  [
                        'order_id'       => $order->id,
                        'dealer_id'      => $order->dealer_id,
                        'correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a',
                    ],
                ),
            );
        } catch (\Throwable $e) {
            $durationMs = round((microtime(true) - $start) * 1000, 2);
            $result = new PaymentResultDTO(
                success:       false,
                failureReason: $e->getMessage(),
                durationMs:    $durationMs,
            );

            Payment::create([
                'order_id'       => $order->id,
                'gateway'        => $command->gateway,
                'amount'         => $order->total_amount,
                'currency'       => $order->currency,
                'status'         => 'failed',
                'failure_reason' => $e->getMessage(),
                'correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a',
                'processed_at'   => now(),
            ]);

            $this->logOperationFailure('payment.process', $e, ['order_id' => $order->id]);
            return $result;
        }

        $payment = Payment::create([
            'order_id'       => $order->id,
            'gateway'        => $command->gateway,
            'amount'         => $order->total_amount,
            'currency'       => $order->currency,
            'status'         => 'succeeded',
            'gateway_ref'    => $result->transactionId,
            'correlation_id' => app()->bound('correlation_id') ? app('correlation_id') : 'n/a',
            'processed_at'   => now(),
        ]);

        MetricsCollector::queueJob('PaymentProcessing', 'payments', 'processed', $result->durationMs);

        event(new PaymentProcessed($order, $payment, $result));

        $this->logOperationSuccess('payment.process', [
            'order_id'       => $order->id,
            'transaction_id' => $result->transactionId,
            'duration_ms'    => $result->durationMs,
        ]);

        return $result;
    }
}
