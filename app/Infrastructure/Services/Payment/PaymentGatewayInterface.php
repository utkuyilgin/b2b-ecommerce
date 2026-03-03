<?php

namespace App\Infrastructure\Services\Payment;

use App\DTOs\Payment\PaymentResultDTO;

interface PaymentGatewayInterface
{
    public function charge(
        float  $amount,
        string $currency,
        string $reference,
        array  $metadata = [],
    ): PaymentResultDTO;
}
