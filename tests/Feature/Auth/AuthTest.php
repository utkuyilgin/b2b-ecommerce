<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function login_returns_token_with_valid_credentials(): void
    {
        $user = User::factory()->create(['email' => 'test@b2b.test']);

        $response = $this->postJson('/api/v1/auth/login', [
            'email'    => 'test@b2b.test',
            'password' => 'password',
        ]);

        $response->assertStatus(200)
                 ->assertJsonPath('data.token_type', 'Bearer')
                 ->assertJsonStructure(['data' => ['token', 'token_type', 'user']]);
    }

    #[Test]
    public function login_fails_with_wrong_password(): void
    {
        User::factory()->create(['email' => 'test@b2b.test']);

        $response = $this->postJson('/api/v1/auth/login', [
            'email'    => 'test@b2b.test',
            'password' => 'yanlis_sifre',
        ]);

        $response->assertStatus(401)
                 ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    #[Test]
    public function login_fails_with_unknown_email(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'email'    => 'yok@b2b.test',
            'password' => 'password',
        ]);

        $response->assertStatus(401);
    }

    #[Test]
    public function login_validates_required_fields(): void
    {
        $response = $this->postJson('/api/v1/auth/login', []);

        $response->assertStatus(422)
                 ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $details = $response->json('error.details');
        $this->assertArrayHasKey('email', $details);
        $this->assertArrayHasKey('password', $details);
    }

    #[Test]
    public function me_returns_authenticated_user(): void
    {
        $user = User::factory()->create(['email' => 'me@b2b.test', 'role' => 'admin']);

        $response = $this->apiAs($user, 'GET', '/auth/me');

        $response->assertStatus(200)
                 ->assertJsonPath('data.email', 'me@b2b.test')
                 ->assertJsonPath('data.role', 'admin');
    }

    #[Test]
    public function me_fails_without_token(): void
    {
        $this->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    #[Test]
    public function logout_returns_no_content(): void
    {
        $user  = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        $this->withToken($token)
             ->postJson('/api/v1/auth/logout')
             ->assertStatus(204);
    }

    #[Test]
    public function response_always_contains_correlation_id_in_meta(): void
    {
        $user = User::factory()->create();

        $response = $this->apiAs($user, 'GET', '/auth/me');

        $response->assertStatus(200)
                 ->assertJsonStructure(['meta' => ['correlation_id', 'timestamp']]);

        $cid = $response->json('meta.correlation_id');
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $cid
        );
    }
}
