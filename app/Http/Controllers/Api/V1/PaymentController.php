<?php

namespace App\Http\Controllers\Api\V1;

use App\Application\Commands\Payment\ProcessPaymentCommand;
use App\Application\Commands\Payment\ProcessPaymentHandler;
use App\Infrastructure\Repositories\Contracts\OrderRepositoryInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController extends BaseApiController
{
    public function __construct(
        private readonly ProcessPaymentHandler    $handler,
        private readonly OrderRepositoryInterface $orders,
    ) {}

    public function process(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'gateway' => 'sometimes|in:iyzico,stripe,wire_transfer,mock',
        ]);

        $order = $this->orders->findOrFail($id);

        // Dealer sadece kendi siparişi için ödeme yapabilir
        if ($request->user()->isDealer() && $order->dealer_id !== $request->user()->dealer_id) {
            return $this->error('Bu sipariş için ödeme yetkiniz yok.', 403, [], 'FORBIDDEN');
        }

        $result = $this->handler->handle(
            new ProcessPaymentCommand($id, $validated['gateway'] ?? config('app.payment_gateway', 'mock'))
        );

        if ($result->success) {
            return $this->success([
                'success'        => true,
                'transaction_id' => $result->transactionId,
                'duration_ms'    => $result->durationMs,
            ]);
        }

        return $this->error(
            'Ödeme işlemi başarısız.',
            422,
            ['reason' => $result->failureReason],
            'PAYMENT_FAILED'
        );
    }
}
