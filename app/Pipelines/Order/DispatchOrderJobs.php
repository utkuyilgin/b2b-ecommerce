<?php

namespace App\Pipelines\Order;

use App\Application\Commands\Order\CreateOrderCommand;
use App\Events\Order\OrderCreated;
use App\Jobs\Order\GenerateInvoiceJob;
use App\Jobs\Order\SendOrderConfirmationJob;

class DispatchOrderJobs
{
    public function handle(CreateOrderCommand $command, \Closure $next): mixed
    {
        $order = $command->order;

        // Domain event yayınla
        event(new OrderCreated($order));

        // Bayi kredi kullanımını güncelle
        $command->dealer->useCredit((float) $order->total_amount);

        // Job'ları kuyruğa at
        GenerateInvoiceJob::dispatch($order->id)->onQueue('low');
        SendOrderConfirmationJob::dispatch($order->id)->onQueue('low');

        return $next($command);
    }
}
