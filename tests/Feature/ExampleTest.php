<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * API'nin çalıştığını doğrulayan basit smoke testi.
     * Kimlik doğrulaması gerektiren endpoint'e token olmadan istek atılır
     * ve 401 döndüğü doğrulanır — bu, routing + middleware'in çalıştığını gösterir.
     */
    public function test_api_returns_json_for_unauthenticated_requests(): void
    {
        $response = $this->getJson('/api/v1/auth/me');

        $response->assertStatus(401)
                 ->assertJsonStructure(['error' => ['code', 'message']]);
    }
}
