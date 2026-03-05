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
        // Not: onQueue() çağrılmaz — her Job constructor'ında $this->queue zaten
        // doğru RabbitMQ queue adına set edilmiştir (invoice.queue, notification.queue).
        // onQueue('low') ile override edilirse mesajlar kaybolur (binding yok).
        GenerateInvoiceJob::dispatch($order->id);
        SendOrderConfirmationJob::dispatch($order->id);

        return $next($command);
    }
}
