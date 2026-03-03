<?php

namespace App\Domain\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $fillable = [
        'order_id', 'gateway', 'amount', 'currency',
        'status', 'gateway_ref', 'failure_reason',
        'correlation_id', 'processed_at',
    ];

    protected $casts = [
        'amount'       => 'decimal:4',
        'processed_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(\App\Domain\Order\Models\Order::class);
    }
}
