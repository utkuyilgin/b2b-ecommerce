<?php

namespace App\Domain\Order\Models;

use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Domain\Order\States\OrderStateMachine;

class Order extends Model
{
    use HasFactory, SoftDeletes;

    protected static function newFactory(): Factory
    {
        return OrderFactory::new();
    }

    protected $fillable = [
        'order_number', 'dealer_id', 'created_by',
        'status', 'subtotal', 'discount_amount', 'tax_amount', 'total_amount',
        'currency', 'notes', 'correlation_id', 'trace_id',
    ];

    protected $casts = [
        'subtotal'        => 'decimal:4',
        'discount_amount' => 'decimal:4',
        'tax_amount'      => 'decimal:4',
        'total_amount'    => 'decimal:4',
    ];

    // ── İlişkiler ─────────────────────────────────────────────────────────────

    public function dealer(): BelongsTo
    {
        return $this->belongsTo(\App\Domain\Dealer\Models\Dealer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(\App\Domain\Payment\Models\Payment::class);
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(\App\Domain\Payment\Models\Invoice::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class);
    }

    // ── State Machine ─────────────────────────────────────────────────────────

    public function stateMachine(): OrderStateMachine
    {
        return new OrderStateMachine($this);
    }

    // ── Scope'lar ─────────────────────────────────────────────────────────────

    public function scopeForDealer(Builder $q, int $dealerId): Builder
    {
        return $q->where('dealer_id', $dealerId);
    }

    public function scopeByCorrelation(Builder $q, string $correlationId): Builder
    {
        return $q->where('correlation_id', $correlationId);
    }
}
