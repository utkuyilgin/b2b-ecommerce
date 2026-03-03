<?php

namespace App\Pipelines\Order;

use App\Application\Commands\Order\CreateOrderCommand;
use App\Exceptions\CreditLimitExceededException;
use Illuminate\Support\Facades\Log;

class ValidateCreditLimit
{
    public function handle(CreateOrderCommand $command, \Closure $next): mixed
    {
        $dealer = $command->dealer;
        $total  = $command->calculatedTotal;

        if (! $dealer->hasEnoughCredit($total)) {
            Log::warning('order.credit_limit_exceeded', [
                'dealer_id'       => $dealer->id,
                'available_credit' => $dealer->availableCredit(),
                'required'        => $total,
            ]);

            throw new CreditLimitExceededException(
                available: $dealer->availableCredit(),
                required:  $total,
            );
        }

        return $next($command);
    }
}
