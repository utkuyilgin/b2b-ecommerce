<?php

namespace Tests\Unit\Domain\Order;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderStatusHistory;
use App\Events\Order\OrderStatusChanged;
use App\Exceptions\InvalidOrderTransitionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OrderStateMachineTest extends TestCase
{
    use RefreshDatabase;

    // ── canTransitionTo ───────────────────────────────────────────────────────

    #[Test]
    #[DataProvider('validTransitions')]
    public function can_transition_to_returns_true_for_valid_transitions(string $from, string $to): void
    {
        $order = Order::factory()->create(['status' => $from]);

        $this->assertTrue($order->stateMachine()->canTransitionTo($to));
    }

    #[Test]
    #[DataProvider('invalidTransitions')]
    public function can_transition_to_returns_false_for_invalid_transitions(string $from, string $to): void
    {
        $order = Order::factory()->create(['status' => $from]);

        $this->assertFalse($order->stateMachine()->canTransitionTo($to));
    }

    // ── transitionTo ─────────────────────────────────────────────────────────

    #[Test]
    public function transition_to_updates_order_status(): void
    {
        $order = Order::factory()->pending()->create();

        $order->stateMachine()->transitionTo('confirmed');

        $this->assertEquals('confirmed', $order->fresh()->status);
    }

    #[Test]
    public function transition_to_saves_status_history(): void
    {
        $order = Order::factory()->pending()->create();

        $order->stateMachine()->transitionTo('confirmed', changedBy: 1, note: 'Test geçişi');

        $this->assertDatabaseHas('order_status_histories', [
            'order_id'    => $order->id,
            'from_status' => 'pending',
            'to_status'   => 'confirmed',
            'note'        => 'Test geçişi',
        ]);
    }

    #[Test]
    public function transition_to_fires_order_status_changed_event(): void
    {
        Event::fake();
        $order = Order::factory()->pending()->create();

        $order->stateMachine()->transitionTo('confirmed');

        Event::assertDispatched(OrderStatusChanged::class, function ($event) use ($order) {
            return $event->order->id === $order->id
                && $event->fromStatus === 'pending'
                && $event->toStatus === 'confirmed';
        });
    }

    #[Test]
    public function transition_to_throws_on_invalid_transition(): void
    {
        $order = Order::factory()->delivered()->create();

        $this->expectException(InvalidOrderTransitionException::class);

        $order->stateMachine()->transitionTo('cancelled');
    }

    #[Test]
    public function transition_to_throws_when_already_cancelled(): void
    {
        $order = Order::factory()->cancelled()->create();

        $this->expectException(InvalidOrderTransitionException::class);

        $order->stateMachine()->transitionTo('confirmed');
    }

    #[Test]
    public function transition_to_is_atomic_on_failure(): void
    {
        $order = Order::factory()->delivered()->create();

        try {
            $order->stateMachine()->transitionTo('pending');
        } catch (InvalidOrderTransitionException) {
            // Hata sonrası status değişmemiş olmalı
        }

        $this->assertEquals('delivered', $order->fresh()->status);
        $this->assertDatabaseMissing('order_status_histories', [
            'order_id'  => $order->id,
            'to_status' => 'pending',
        ]);
    }

    // ── Data Providers ────────────────────────────────────────────────────────

    public static function validTransitions(): array
    {
        return [
            'pending → confirmed'   => ['pending',    'confirmed'],
            'pending → cancelled'   => ['pending',    'cancelled'],
            'confirmed → processing'=> ['confirmed',  'processing'],
            'confirmed → cancelled' => ['confirmed',  'cancelled'],
            'processing → shipped'  => ['processing', 'shipped'],
            'processing → cancelled'=> ['processing', 'cancelled'],
            'shipped → delivered'   => ['shipped',    'delivered'],
        ];
    }

    public static function invalidTransitions(): array
    {
        return [
            'delivered → cancelled' => ['delivered', 'cancelled'],
            'delivered → pending'   => ['delivered', 'pending'],
            'cancelled → confirmed' => ['cancelled', 'confirmed'],
            'cancelled → pending'   => ['cancelled', 'pending'],
            'shipped → pending'     => ['shipped',   'pending'],
            'shipped → confirmed'   => ['shipped',   'confirmed'],
        ];
    }
}
