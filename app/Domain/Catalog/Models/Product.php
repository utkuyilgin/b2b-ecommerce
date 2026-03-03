<?php

namespace App\Domain\Catalog\Models;

use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected static function newFactory(): Factory
    {
        return ProductFactory::new();
    }

    protected $fillable = [
        'category_id', 'supplier_id', 'sku', 'name', 'description',
        'base_price', 'currency', 'unit', 'min_quantity', 'status',
    ];

    protected $casts = [
        'base_price'   => 'decimal:4',
        'min_quantity' => 'integer',
    ];

    // ── İlişkiler ─────────────────────────────────────────────────────────────

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'supplier_id');
    }

    public function stock(): HasOne
    {
        return $this->hasOne(\App\Domain\Inventory\Models\Stock::class);
    }

    public function priceGroups(): HasMany
    {
        return $this->hasMany(ProductPriceGroup::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(\App\Domain\Inventory\Models\StockMovement::class);
    }

    // ── İş Mantığı ────────────────────────────────────────────────────────────

    public function getPriceForGroup(string $priceGroup): float
    {
        $pg = $this->priceGroups->firstWhere('price_group', $priceGroup);
        return $pg ? (float) $pg->price : (float) $this->base_price;
    }

    // ── Scope'lar ─────────────────────────────────────────────────────────────

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }
}
