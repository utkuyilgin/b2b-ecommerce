<?php

namespace App\Domain\Inventory\Models;

use Database\Factories\StockFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Stock extends Model
{
    use HasFactory;

    public $timestamps = true;

    const CREATED_AT = null;
    const UPDATED_AT = 'updated_at';

    protected $fillable = ['product_id', 'quantity', 'reserved'];

    protected $casts = [
        'quantity' => 'integer',
        'reserved' => 'integer',
    ];

    protected static function newFactory(): StockFactory
    {
        return StockFactory::new();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(\App\Domain\Catalog\Models\Product::class);
    }

    public function available(): int
    {
        return $this->quantity - $this->reserved;
    }

    public function hasStock(int $needed): bool
    {
        return $this->available() >= $needed;
    }
}
