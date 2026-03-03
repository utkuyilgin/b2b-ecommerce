<?php

namespace App\Events\Payment;

use App\Domain\Order\Models\Order;
use App\Domain\Payment\Models\Payment;
use App\DTOs\Payment\PaymentResultDTO;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PaymentProcessed
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Order            $order,
        public readonly Payment          $payment,
        public readonly PaymentResultDTO $result,
    ) {}
}
