<?php

namespace App\Application\Commands\Order;

use App\DTOs\Order\CreateOrderDTO;
use App\Domain\Dealer\Models\Dealer;
use App\Domain\Order\Models\Order;

/**
 * Sipariş oluşturma komutu — Pipeline boyunca taşınan veri paketi.
 * Pipeline adımları bu nesne üzerindeki property'leri doldurur.
 */
class CreateOrderCommand
{
    // Pipeline girişi
    public function __construct(
        public readonly CreateOrderDTO $dto,
    ) {}

    // Pipeline'ın doldurduğu alanlar
    public ?Dealer $dealer          = null;
    public array   $products        = [];   // productId => Product
    public array   $resolvedItems   = [];   // productId => OrderItemDTO (fiyat uygulanmış)
    public float   $subtotal        = 0;
    public float   $discountAmount  = 0;
    public float   $taxAmount       = 0;
    public float   $calculatedTotal = 0;
    public ?Order  $order           = null;
}
