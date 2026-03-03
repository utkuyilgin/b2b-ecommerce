<?php

namespace Tests;

use App\Domain\Dealer\Models\Dealer;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    // ── Kullanıcı yardımcıları ────────────────────────────────────────────────

    protected function adminUser(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    protected function dealerUser(?Dealer $dealer = null): User
    {
        $dealer ??= Dealer::factory()->create();

        return User::factory()->create([
            'role'      => 'dealer',
            'dealer_id' => $dealer->id,
        ]);
    }

    protected function warehouseUser(): User
    {
        return User::factory()->create(['role' => 'warehouse']);
    }

    // ── HTTP yardımcısı ───────────────────────────────────────────────────────

    /**
     * Kimliği doğrulanmış kullanıcı olarak JSON API isteği atar.
     * Tüm Feature testleri bunu kullanır — prefix ve header'lar otomatik.
     */
    protected function apiAs(User $user, string $method, string $url, array $data = []): TestResponse
    {
        return $this->actingAs($user)
                    ->json($method, '/api/v1' . $url, $data);
    }
}
