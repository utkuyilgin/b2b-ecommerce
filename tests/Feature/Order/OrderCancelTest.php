<?php

namespace Tests\Feature\Order;

use App\Domain\Dealer\Models\Dealer;
use App\Domain\Order\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OrderCancelTest extends TestCase
{
    use RefreshDatabase;

    private function createDealerAndOrder(string $status = 'pending'): array
    {
        $dealer = Dealer::factory()->create();
        $user   = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);
        $order  = Order::factory()->create([
            'status'     => $status,
            'dealer_id'  => $dealer->id,
            'created_by' => $user->id,
        ]);
        return compact('dealer', 'user', 'order');
    }

    #[Test]
    public function dealer_can_cancel_own_pending_order(): void
    {
        ['user' => $user, 'order' => $order] = $this->createDealerAndOrder('pending');

        $this->apiAs($user, 'POST', "/orders/{$order->id}/cancel")
             ->assertStatus(200)
             ->assertJsonPath('data.status', 'cancelled');
    }

    #[Test]
    public function dealer_cannot_cancel_another_dealers_order(): void
    {
        ['order' => $order] = $this->createDealerAndOrder('pending');

        // Farklı bir dealer kullanıcısı
        $otherDealer = Dealer::factory()->create();
        $otherUser   = User::factory()->create(['role' => 'dealer', 'dealer_id' => $otherDealer->id]);

        $this->apiAs($otherUser, 'POST', "/orders/{$order->id}/cancel")
             ->assertStatus(403);
    }

    #[Test]
    public function cannot_cancel_delivered_order(): void
    {
        ['user' => $user, 'order' => $order] = $this->createDealerAndOrder('delivered');

        $this->apiAs($user, 'POST', "/orders/{$order->id}/cancel")
             ->assertStatus(422)
             ->assertJsonPath('error.code', 'INVALID_TRANSITION');
    }

    #[Test]
    public function cannot_cancel_already_cancelled_order(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        ['order' => $order] = $this->createDealerAndOrder('cancelled');

        $this->apiAs($admin, 'POST', "/orders/{$order->id}/cancel")
             ->assertStatus(422);
    }

    #[Test]
    public function admin_can_cancel_any_pending_order(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        ['order' => $order] = $this->createDealerAndOrder('pending');

        $this->apiAs($admin, 'POST', "/orders/{$order->id}/cancel")
             ->assertStatus(200)
             ->assertJsonPath('data.status', 'cancelled');
    }
}
