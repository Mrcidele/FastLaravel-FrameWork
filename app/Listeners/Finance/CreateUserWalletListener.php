<?php

declare(strict_types=1);

namespace App\Listeners\Finance;

use App\Enums\Finance\Currency;
use App\Events\User\UserRegistered;
use App\Repositories\Contracts\AccountLimitRepositoryInterface;
use App\Repositories\Contracts\WalletRepositoryInterface;
use Illuminate\Contracts\Queue\ShouldQueue;

final readonly class CreateUserWalletListener implements ShouldQueue
{
    public function __construct(
        private WalletRepositoryInterface $walletRepository,
        private AccountLimitRepositoryInterface $limitRepository,
    ) {}

    public function handle(UserRegistered $event): void
    {
        // Idempotente: reentregas do job (ou usuário que já tem carteira) não criam outra.
        if ($this->walletRepository->findByUserId($event->user->id) === null) {
            $this->walletRepository->firstOrCreateForUser($event->user->id, Currency::BRL->value);
        }

        // Limites transacionais padrão junto com a carteira (também idempotente).
        $this->limitRepository->firstOrCreateForUser($event->user->id);
    }
}
