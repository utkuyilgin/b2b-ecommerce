<?php

namespace Database\Factories;

use App\Domain\Dealer\Models\Dealer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Dealer>
 */
class DealerFactory extends Factory
{
    protected $model = Dealer::class;

    public function definition(): array
    {
        return [
            'name'        => fake()->company(),
            'tax_number'  => fake()->numerify('##########'),
            'credit_limit' => 100000.00,
            'used_credit'  => 0.00,
            'price_group'  => 'standard',
            'status'       => 'active',
        ];
    }

    /** VIP fiyat grubu */
    public function vip(): static
    {
        return $this->state(['price_group' => 'vip']);
    }

    /** Premium fiyat grubu */
    public function premium(): static
    {
        return $this->state(['price_group' => 'premium']);
    }

    /** Belirli kredi limiti — used_credit=0 */
    public function withCredit(float $limit): static
    {
        return $this->state(['credit_limit' => $limit, 'used_credit' => 0]);
    }

    /** Kredi tamamen dolu — yeni sipariş veremez */
    public function noCredit(): static
    {
        return $this->state(function (array $attrs) {
            return ['used_credit' => $attrs['credit_limit']];
        });
    }

    /** Pasif bayi */
    public function inactive(): static
    {
        return $this->state(['status' => 'inactive']);
    }
}
