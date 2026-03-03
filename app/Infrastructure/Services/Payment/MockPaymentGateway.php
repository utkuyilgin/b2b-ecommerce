<?php

namespace App\Infrastructure\Services\Payment;

use App\DTOs\Payment\PaymentResultDTO;
use Illuminate\Support\Str;

/**
 * Mock ödeme gateway — local ve test ortamında kullanılır.
 * MOCK_PAYMENT_FAIL=true ile tüm ödemeler başarısız döner.
 * Circuit breaker testi için kullanılır.
 */
class MockPaymentGateway implements PaymentGatewayInterface
{
    public function charge(
        float  $amount,
        string $currency,
        string $reference,
        array  $metadata = [],
    ): PaymentResultDTO {
        $start = microtime(true);

        // Simüle edilmiş gecikme (50-200ms)
        usleep(random_int(50000, 200000));

        $shouldFail = config('app.mock_payment_fail', false);

        if ($shouldFail) {
            throw new \RuntimeException('Mock payment gateway: simulated failure');
        }

        return new PaymentResultDTO(
            success:       true,
            transactionId: 'MOCK-' . strtoupper(Str::random(12)),
            durationMs:    round((microtime(true) - $start) * 1000, 2),
        );
    }
}
