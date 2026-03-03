<?php

namespace Tests\Feature\Order;

use App\Domain\Dealer\Models\Dealer;
use App\Domain\Order\Models\Order;
use App\Events\Order\OrderStatusChanged;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OrderStatusTest extends TestCase
{
    use RefreshDatabase;

    private function dealerWithOrder(string $status = 'pending'): array
    {
        $dealer = Dealer::factory()->create();
        $user   = User::factory()->create(['role' => 'dealer', 'dealer_id' => $dealer->id]);
        $order  = Order::factory()->create(['status' => $status, 'dealer_id' => $dealer->id, 'created_by' => $user->id]);
        return compact('dealer', 'user', 'order');
    }

    #[Test]
    public function admin_can_transition_pending_to_confirmed(): void
    {
        $admin = $this->adminUser();
        ['order' => $order] = $this->dealerWithOrder('pending');

        $response = $this->apiAs($admin, 'PATCH', "/orders/{$order->id}/status", [
            'status' => 'confirmed',
        ]);

        $response->assertStatus(200)
                 ->assertJsonPath('data.status', 'confirmed');
    }

    #[Test]
    public function admin_can_transition_confirmed_to_processing(): void
    {
        $admin = $this->adminUser();
        ['order' => $order] = $this->dealerWithOrder('confirmed');

        $this->apiAs($admin, 'PATCH', "/orders/{$order->id}/status", ['status' => 'processing'])
             ->assertStatus(200)
             ->assertJsonPath('data.status', 'processing');
    }

    #[Test]
    public function status_history_is_recorded(): void
    {
        $admin = $this->adminUser();
        ['order' => $order] = $this->dealerWithOrder('pending');

        $this->apiAs($admin, 'PATCH', "/orders/{$order->id}/status", [
            'status' => 'confirmed',
            'note'   => 'Onaylandı',
        ])->assertStatus(200);

        $this->assertDatabaseHas('order_status_histories', [
            'order_id'    => $order->id,
            'from_status' => 'pending',
            'to_status'   => 'confirmed',
        ]);
    }

    #[Test]
    public function fails_on_invalid_transition(): void
    {
        $admin = $this->adminUser();
        ['order' => $order] = $this->dealerWithOrder('delivered');

        $this->apiAs($admin, 'PATCH', "/orders/{$order->id}/status", ['status' => 'cancelled'])
             ->assertStatus(422)
             ->assertJsonPath('error.code', 'INVALID_TRANSITION');
    }

    #[Test]
    public function dealer_cannot_update_order_status(): void
    {
        ['user' => $user, 'order' => $order] = $this->dealerWithOrder('pending');

        $this->apiAs($user, 'PATCH', "/orders/{$order->id}/status", ['status' => 'confirmed'])
             ->assertStatus(403);
    }

    #[Test]
    public function status_changed_event_is_fired(): void
    {
        Event::fake();
        $admin = $this->adminUser();
        ['order' => $order] = $this->dealerWithOrder('pending');

        $this->apiAs($admin, 'PATCH', "/orders/{$order->id}/status", ['status' => 'confirmed'])
             ->assertStatus(200);

        Event::assertDispatched(OrderStatusChanged::class, fn($e) =>
            $e->order->id === $order->id &&
            $e->fromStatus === 'pending' &&
            $e->toStatus === 'confirmed'
        );
    }
}
