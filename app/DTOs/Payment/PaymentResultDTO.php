<?php

namespace App\DTOs\Payment;

readonly class PaymentResultDTO
{
    public function __construct(
        public bool    $success,
        public ?string $transactionId  = null,
        public ?string $failureReason  = null,
        public float   $durationMs     = 0,
    ) {}
}
