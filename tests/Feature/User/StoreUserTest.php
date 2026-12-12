<?php

declare(strict_types=1);

namespace Tests\Feature\User;

use App\Events\User\UserRegistered;
use App\Listeners\User\SendWelcomeNotificationListener;
use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Psr\Log\LoggerInterface;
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

    public function test_welcome_listener_is_registered_exactly_once(): void
    {
        $listeners = Event::getRawListeners()[UserRegistered::class] ?? [];

        // Nenhum listener pode estar registrado em duplicidade (ex.: descoberta automática + boot()).
        $this->assertSame(1, count(array_keys($listeners, SendWelcomeNotificationListener::class, true)));
        $this->assertSame(array_values(array_unique($listeners)), $listeners);
    }

    public function test_welcome_listener_runs_only_once_for_the_same_user(): void
    {
        $user = User::factory()->create();
        $event = new UserRegistered($user);

        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')
            ->once()
            ->with('welcome_notification_dispatched', ['user_id' => $user->id]);

        // Duas instâncias distintas simulam duas entregas do mesmo job na fila.
        $cache = $this->app->make(CacheRepository::class);
        (new SendWelcomeNotificationListener($cache, $logger))->handle($event);
        (new SendWelcomeNotificationListener($cache, $logger))->handle($event);
    }

    public function test_registration_triggers_welcome_listener(): void
    {
        $response = $this->postJson(route('api.v1.users.store'), $this->validPayload())->assertCreated();

        $userId = $response->json('data.id');
        $this->assertIsInt($userId);
        $this->assertFalse(Cache::lock("welcome_sent:{$userId}", 10)->get(), 'Marcador de idempotência deveria existir.');
    }

    public function test_responses_include_security_headers(): void
    {
        $expected = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'geolocation=(), microphone=(), camera=()',
        ];

        $responses = [
            $this->postJson(route('api.v1.users.store'), $this->validPayload())->assertCreated(),
            $this->postJson(route('api.v1.users.store'), [])->assertUnprocessable(),
            $this->get('/')->assertOk(),
        ];

        foreach ($responses as $response) {
            foreach ($expected as $header => $value) {
                $response->assertHeader($header, $value);
            }
        }
    }
}
