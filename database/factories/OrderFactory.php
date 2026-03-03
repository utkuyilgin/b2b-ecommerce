<?php

namespace Database\Factories;

use App\Domain\Dealer\Models\Dealer;
use App\Domain\Order\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        $dealer = Dealer::factory()->create();
        $user   = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);

        return [
            'order_number'    => 'ORD-TEST-' . strtoupper(Str::random(6)),
            'dealer_id'       => $dealer->id,
            'created_by'      => $user->id,
            'status'          => 'pending',
            'subtotal'        => 1000.00,
            'discount_amount' => 0.00,
            'tax_amount'      => 180.00,
            'total_amount'    => 1180.00,
            'currency'        => 'TRY',
            'correlation_id'  => (string) Str::uuid(),
        ];
    }

    public function pending(): static
    {
        return $this->state(['status' => 'pending']);
    }

    public function confirmed(): static
    {
        return $this->state(['status' => 'confirmed']);
    }

    public function processing(): static
    {
        return $this->state(['status' => 'processing']);
    }

    public function shipped(): static
    {
        return $this->state(['status' => 'shipped']);
    }

    public function delivered(): static
    {
        return $this->state(['status' => 'delivered']);
    }

    public function cancelled(): static
    {
        return $this->state(['status' => 'cancelled']);
    }

    public function forDealer(Dealer $dealer, User $user): static
    {
        return $this->state([
            'dealer_id'  => $dealer->id,
            'created_by' => $user->id,
        ]);
    }
}
