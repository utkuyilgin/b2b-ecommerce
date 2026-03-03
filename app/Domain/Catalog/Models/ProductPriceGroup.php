<?php

namespace App\Domain\Catalog\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductPriceGroup extends Model
{
    public $timestamps = false;

    protected $fillable = ['product_id', 'price_group', 'price'];

    protected $casts = ['price' => 'decimal:4'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
