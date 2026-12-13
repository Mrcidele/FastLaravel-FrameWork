<?php

declare(strict_types=1);

namespace App\Providers;

use App\Events\User\UserRegistered;
use App\Listeners\Finance\CreateUserWalletListener;
use App\Listeners\User\SendWelcomeNotificationListener;
use App\Repositories\Contracts\AccountLimitRepositoryInterface;
use App\Repositories\Contracts\AdminAuditLogRepositoryInterface;
use App\Repositories\Contracts\ApiClientRepositoryInterface;
use App\Repositories\Contracts\DatabaseHealthRepositoryInterface;
use App\Repositories\Contracts\LedgerPartitionRepositoryInterface;
use App\Repositories\Contracts\OutboxWebhookRepositoryInterface;
use App\Repositories\Contracts\ScheduledTransferRepositoryInterface;
use App\Repositories\Contracts\TransactionPolicyRepositoryInterface;
use App\Repositories\Contracts\TransferRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Repositories\Contracts\WalletRepositoryInterface;
use App\Repositories\Eloquent\EloquentAccountLimitRepository;
use App\Repositories\Eloquent\EloquentAdminAuditLogRepository;
use App\Repositories\Eloquent\EloquentApiClientRepository;
use App\Repositories\Eloquent\EloquentOutboxWebhookRepository;
use App\Repositories\Eloquent\EloquentScheduledTransferRepository;
use App\Repositories\Eloquent\EloquentTransactionPolicyRepository;
use App\Repositories\Eloquent\EloquentTransferRepository;
use App\Repositories\Eloquent\EloquentUserRepository;
use App\Repositories\Eloquent\EloquentWalletRepository;
use App\Repositories\Eloquent\PdoDatabaseHealthRepository;
use App\Repositories\Eloquent\PostgresLedgerPartitionRepository;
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
        $this->app->bind(ApiClientRepositoryInterface::class, EloquentApiClientRepository::class);
        $this->app->bind(AdminAuditLogRepositoryInterface::class, EloquentAdminAuditLogRepository::class);
        $this->app->bind(WalletRepositoryInterface::class, EloquentWalletRepository::class);
        $this->app->bind(AccountLimitRepositoryInterface::class, EloquentAccountLimitRepository::class);
        $this->app->bind(TransactionPolicyRepositoryInterface::class, EloquentTransactionPolicyRepository::class);
        $this->app->bind(TransferRepositoryInterface::class, EloquentTransferRepository::class);
        $this->app->bind(ScheduledTransferRepositoryInterface::class, EloquentScheduledTransferRepository::class);
        $this->app->bind(OutboxWebhookRepositoryInterface::class, EloquentOutboxWebhookRepository::class);
        $this->app->bind(LedgerPartitionRepositoryInterface::class, PostgresLedgerPartitionRepository::class);
        $this->app->bind(DatabaseHealthRepositoryInterface::class, PdoDatabaseHealthRepository::class);

        // Singleton imutável: a biblioteca nativa é carregada uma vez por processo (seguro no Octane).
        $this->app->singleton(RustLedgerBridge::class, static function (Application $app): RustLedgerBridge {
            $config = $app->make(Config::class);
            $configured = $config->get('finance.ledger.hmac_keys');
            $keys = [];
            foreach (is_array($configured) ? $configured : [] as $version => $key) {
                if (is_int($version) && is_string($key)) {
                    $keys[$version] = str_starts_with($key, 'base64:') ? (base64_decode(substr($key, 7), true) ?: '') : $key;
                }
            }
            $currentVersion = $config->get('finance.ledger.hmac_current_version', 1);
            $path = $config->get('finance.ledger.engine_path');

            return new RustLedgerBridge(
                keys: $keys,
                currentKeyVersion: is_int($currentVersion) ? $currentVersion : 1,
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
