<?php

declare(strict_types=1);

namespace App\Providers;

use App\Events\User\UserRegistered;
use App\Listeners\Finance\CreateUserWalletListener;
use App\Listeners\User\SendWelcomeNotificationListener;
use App\Repositories\Contracts\TransferRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Contracts\WalletRepositoryInterface;
use App\Repositories\Eloquent\EloquentTransferRepository;
use App\Repositories\Eloquent\EloquentUserRepository;
use App\Repositories\Eloquent\EloquentWalletRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(UserRepositoryInterface::class, EloquentUserRepository::class);
        $this->app->bind(WalletRepositoryInterface::class, EloquentWalletRepository::class);
        $this->app->bind(TransferRepositoryInterface::class, EloquentTransferRepository::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        Event::listen(UserRegistered::class, SendWelcomeNotificationListener::class);
        Event::listen(UserRegistered::class, CreateUserWalletListener::class);
    }
}
