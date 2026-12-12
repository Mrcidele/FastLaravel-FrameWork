<?php

declare(strict_types=1);

namespace Tests\Feature\Finance;

use App\Events\User\UserRegistered;
use App\Listeners\Finance\CreateUserWalletListener;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

final class WalletProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_listener_is_registered_for_user_registered(): void
    {
        $this->assertContains(CreateUserWalletListener::class, Event::getRawListeners()[UserRegistered::class] ?? []);
    }

    public function test_registering_a_user_provisions_a_brl_wallet(): void
    {
        $response = $this->postJson(route('api.v1.users.store'), [
            'name' => 'Ana',
            'email' => 'ana@example.com',
            'password' => 'Secr3t!pass',
            'password_confirmation' => 'Secr3t!pass',
        ])->assertCreated();

        $wallet = Wallet::query()->where('user_id', $response->json('data.id'))->firstOrFail();

        $this->assertSame('BRL', $wallet->currency);
        $this->assertSame(0, $wallet->balance_cents);
    }

    public function test_listener_is_idempotent(): void
    {
        $user = User::factory()->create();
        $listener = $this->app->make(CreateUserWalletListener::class);

        $listener->handle(new UserRegistered($user));
        $listener->handle(new UserRegistered($user));

        $this->assertSame(1, Wallet::query()->where('user_id', $user->id)->count());
    }

    public function test_listener_keeps_existing_wallet_untouched(): void
    {
        $existing = Wallet::factory()->withBalance(4_200)->create(['currency' => 'USD']);

        $this->app->make(CreateUserWalletListener::class)
            ->handle(new UserRegistered($existing->user()->firstOrFail()));

        $existing->refresh();
        $this->assertSame('USD', $existing->currency);
        $this->assertSame(4_200, $existing->balance_cents);
        $this->assertDatabaseCount('wallets', 1);
    }
}
