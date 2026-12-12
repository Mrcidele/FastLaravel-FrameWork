<?php

declare(strict_types=1);

namespace Tests\Feature\User;

use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

final class StoreUserTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function validPayload(): array
    {
        return [
            'name' => '  Ana Souza  ',
            'email' => '  ANA@Example.COM ',
            'password' => 'Secr3t!pass',
            'password_confirmation' => 'Secr3t!pass',
            'phone' => '(11) 98888-7777',
        ];
    }

    public function test_creates_user_with_sanitized_data_and_hides_password(): void
    {
        $response = $this->postJson(route('api.v1.users.store'), $this->validPayload());

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Ana Souza')
            ->assertJsonPath('data.email', 'ana@example.com')
            ->assertJsonPath('data.phone', '11988887777')
            ->assertJsonStructure(['data' => ['id', 'name', 'email', 'phone', 'created_at']])
            ->assertJsonMissingPath('data.password')
            ->assertJsonMissingPath('data.remember_token');

        $user = User::query()->where('email', 'ana@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('Secr3t!pass', $user->password));
    }

    public function test_discards_fields_outside_whitelist(): void
    {
        $response = $this->postJson(route('api.v1.users.store'), [
            ...$this->validPayload(),
            'is_admin' => true,
            'email_verified_at' => '2020-01-01 00:00:00',
            'remember_token' => 'injected',
        ]);

        $response->assertCreated()->assertJsonMissingPath('data.is_admin');

        $user = User::query()->where('email', 'ana@example.com')->firstOrFail();
        $this->assertNull($user->email_verified_at);
        $this->assertNotSame('injected', $user->remember_token);
    }

    public function test_rejects_invalid_payload(): void
    {
        $this->postJson(route('api.v1.users.store'), [
            'name' => str_repeat('a', 121),
            'email' => 'not-an-email',
            'password' => 'short',
            'phone' => str_repeat('9', 21),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'password', 'phone']);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_rejects_duplicated_email(): void
    {
        User::factory()->create(['email' => 'ana@example.com']);

        $this->postJson(route('api.v1.users.store'), $this->validPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertDatabaseCount('users', 1);
    }

    public function test_policy_blocks_access_to_another_users_record(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();

        foreach (['view', 'update', 'delete'] as $ability) {
            $this->assertTrue($owner->can($ability, $owner), "{$ability} próprio");
            $this->assertFalse($intruder->can($ability, $owner), "{$ability} de terceiro");
        }
    }

    public function test_returns_conflict_when_registration_lock_times_out(): void
    {
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('block')->once()->andThrow(new LockTimeoutException);

        // O mock substitui o cache inteiro; o throttle (que também usa cache) fica fora deste teste.
        $this->withoutMiddleware(ThrottleRequests::class);

        Cache::shouldReceive('lock')
            ->once()
            ->with('register_user:'.hash('sha256', 'ana@example.com'), 10)
            ->andReturn($lock);

        $this->postJson(route('api.v1.users.store'), $this->validPayload())
            ->assertStatus(409)
            ->assertExactJson([
                'message' => 'A requisição já está em processamento. Tente novamente em instantes.',
            ]);

        $this->assertDatabaseCount('users', 0);
    }
}
