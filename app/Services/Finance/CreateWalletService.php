<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\CreateWalletDTO;
use App\DTOs\Finance\CreateWalletResultDTO;
use App\DTOs\Finance\WalletSummaryDTO;
use App\Repositories\Contracts\WalletRepositoryInterface;

/**
 * Abre uma carteira adicional do usuário. Idempotente por (usuário, moeda): pedir de novo uma moeda
 * que já existe devolve a carteira existente, sem alterá-la.
 */
final readonly class CreateWalletService
{
    public function __construct(
        private WalletRepositoryInterface $walletRepository,
    ) {}

    public function execute(CreateWalletDTO $dto): CreateWalletResultDTO
    {
        $wallet = $this->walletRepository->firstOrCreateForUser($dto->userId, $dto->currency->value);

        $summary = new WalletSummaryDTO($wallet->id, $this->walletRepository->consolidatedBalance($wallet->id), $wallet->currency);

        return new CreateWalletResultDTO($summary, created: $wallet->wasRecentlyCreated);
    }
}
