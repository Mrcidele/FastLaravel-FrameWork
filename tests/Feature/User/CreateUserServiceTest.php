<?php

declare(strict_types=1);

namespace Tests\Feature\User;

use App\DTOs\User\CreateUserDTO;
use App\Events\User\UserRegistered;
use App\Models\User;
use App\Services\User\CreateUserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class CreateUserServiceTest extends TestCase
{
    use RefreshDatabase;

    private function dto(string $email = 'ana@example.com'): CreateUserDTO
    {
        return new CreateUserDTO('Ana', $email, 'Secr3t!pass', '11988887777');
    }

    public function test_dispatches_user_registered_event(): void
    {
        Event::fake([UserRegistered::class]);

        $user = $this->app->make(CreateUserService::class)->execute($this->dto());

        Event::assertDispatchedTimes(UserRegistered::class, 1);
        Event::assertDispatched(UserRegistered::class, fn (UserRegistered $e): bool => $e->user->is($user));
    }

    public function test_duplicated_email_bypassing_form_request_returns_validation_error(): void
    {
        Event::fake([UserRegistered::class]);
        User::factory()->create(['email' => 'ana@example.com']);

        try {
            $this->app->make(CreateUserService::class)->execute($this->dto());
            $this->fail('ValidationException esperada.');
        } catch (ValidationException $e) {
            $this->assertSame(['email' => ['Este e-mail já está em uso.']], $e->errors());
        }

        $this->assertDatabaseCount('users', 1);
        Event::assertNotDispatched(UserRegistered::class);
    }

    public function test_releases_lock_after_execution(): void
    {
        $this->app->make(CreateUserService::class)->execute($this->dto());

        $lock = Cache::lock('register_user:'.hash('sha256', 'ana@example.com'), 10);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_event_is_not_dispatched_when_outer_transaction_rolls_back(): void
    {
        $dispatched = 0;
        Event::listen(UserRegistered::class, function () use (&$dispatched): void {
            $dispatched++;
        });

        $this->app['db']->beginTransaction();
        $this->app->make(CreateUserService::class)->execute($this->dto());
        $this->assertSame(0, $dispatched, 'Evento não pode disparar antes do commit.');
        $this->app['db']->rollBack();

        $this->assertSame(0, $dispatched);
    }
}
