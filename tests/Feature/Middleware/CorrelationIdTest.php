<?php

namespace Tests\Feature\Middleware;

use App\Domain\Catalog\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CorrelationIdTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function response_contains_x_correlation_id_header(): void
    {
        $user = User::factory()->create();

        $response = $this->apiAs($user, 'GET', '/auth/me');

        $response->assertHeader('X-Correlation-ID');
    }

    #[Test]
    public function upstream_correlation_id_is_preserved(): void
    {
        $user = User::factory()->create();
        $myId = 'my-custom-correlation-id-123';

        $response = $this->actingAs($user)
                         ->withHeader('X-Correlation-ID', $myId)
                         ->getJson('/api/v1/auth/me');

        $response->assertHeader('X-Correlation-ID', $myId)
                 ->assertJsonPath('meta.correlation_id', $myId);
    }

    #[Test]
    public function new_uuid_is_generated_when_header_missing(): void
    {
        $user = User::factory()->create();

        $response = $this->apiAs($user, 'GET', '/auth/me');

        $cid = $response->headers->get('X-Correlation-ID');
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $cid
        );
    }

    #[Test]
    public function correlation_id_appears_in_meta_of_all_api_responses(): void
    {
        $user    = User::factory()->create(['role' => 'admin']);
        Product::factory()->withStock(10)->create();

        $endpoints = [
            ['GET', '/auth/me'],
            ['GET', '/products'],
        ];

        foreach ($endpoints as [$method, $url]) {
            $response = $this->apiAs($user, $method, $url);
            $response->assertJsonStructure(['meta' => ['correlation_id']]);
            $this->assertNotNull($response->json('meta.correlation_id'),
                "meta.correlation_id boş: $method $url");
        }
    }

    #[Test]
    public function header_and_meta_correlation_id_are_the_same(): void
    {
        $user = User::factory()->create();

        $response = $this->apiAs($user, 'GET', '/auth/me');

        $headerCid = $response->headers->get('X-Correlation-ID');
        $metaCid   = $response->json('meta.correlation_id');

        $this->assertEquals($headerCid, $metaCid);
    }
}
