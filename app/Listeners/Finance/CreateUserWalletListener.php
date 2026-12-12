<?php

declare(strict_types=1);

namespace App\Listeners\Finance;

use App\Events\User\UserRegistered;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Illuminate\Contracts\Queue\ShouldQueue;

final readonly class CreateUserWalletListener implements ShouldQueue
{
    public function __construct(
        private WalletRepositoryInterface $walletRepository,
    ) {}

    public function handle(UserRegistered $event): void
    {
        // Idempotente: reentregas do job devolvem a carteira existente.
        $this->walletRepository->firstOrCreateForUser($event->user->id, 'BRL');
    }
}
