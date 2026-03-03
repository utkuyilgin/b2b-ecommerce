<?php

namespace App\Application\Commands\Payment;

class ProcessPaymentCommand
{
    public function __construct(
        public readonly int    $orderId,
        public readonly string $gateway = 'mock',
    ) {}
}
