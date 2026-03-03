<?php

namespace App\Domain\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockMovement extends Model
{
    public $timestamps = false;
    const CREATED_AT = 'created_at';

    protected $fillable = [
        'product_id', 'order_id', 'type', 'quantity', 'note',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(\App\Domain\Catalog\Models\Product::class);
    }
}
