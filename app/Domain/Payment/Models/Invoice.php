<?php

namespace App\Domain\Payment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Invoice extends Model
{
    public $timestamps = false;
    const CREATED_AT = 'created_at';

    protected $fillable = [
        'order_id', 'invoice_number', 'amount', 'issued_at', 'due_date', 'pdf_path',
    ];

    protected $casts = [
        'amount'    => 'decimal:4',
        'issued_at' => 'datetime',
        'due_date'  => 'date',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(\App\Domain\Order\Models\Order::class);
    }
}
