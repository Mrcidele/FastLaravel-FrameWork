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
use App\Services\Rust\RustLedgerBridge;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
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

        // Singleton imutável: a biblioteca nativa é carregada uma vez por processo (seguro no Octane).
        $this->app->singleton(RustLedgerBridge::class, static function (Application $app): RustLedgerBridge {
            $config = $app->make(Config::class);
            $key = $config->get('finance.ledger.hmac_key');
            $key = is_string($key) ? $key : '';
            if (str_starts_with($key, 'base64:')) {
                $key = base64_decode(substr($key, 7), true) ?: '';
            }
            $path = $config->get('finance.ledger.engine_path');

            return new RustLedgerBridge(
                secretKey: $key,
                libraryPath: is_string($path) ? $path : null,
                preferNative: (bool) $config->get('finance.ledger.native', true),
            );
        });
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
