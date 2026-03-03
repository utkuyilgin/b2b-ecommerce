<?php

namespace App\Domain\Dealer\Models;

use Database\Factories\DealerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Dealer extends Model
{
    use HasFactory;

    protected static function newFactory(): Factory
    {
        return DealerFactory::new();
    }

    protected $fillable = [
        'name', 'tax_number', 'credit_limit', 'used_credit', 'price_group', 'status',
    ];

    protected $casts = [
        'credit_limit' => 'decimal:2',
        'used_credit'  => 'decimal:2',
    ];

    // ── İlişkiler ─────────────────────────────────────────────────────────────

    public function orders(): HasMany
    {
        return $this->hasMany(\App\Domain\Order\Models\Order::class);
    }

    // ── İş Mantığı ────────────────────────────────────────────────────────────

    public function availableCredit(): float
    {
        return (float) $this->credit_limit - (float) $this->used_credit;
    }

    public function hasEnoughCredit(float $amount): bool
    {
        return $this->availableCredit() >= $amount;
    }

    public function useCredit(float $amount): void
    {
        $this->increment('used_credit', $amount);
    }

    public function releaseCredit(float $amount): void
    {
        $this->decrement('used_credit', $amount);
    }

    // ── Scope'lar ─────────────────────────────────────────────────────────────

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }
}
