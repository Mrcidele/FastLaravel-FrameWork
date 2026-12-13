<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\CreateScheduledTransferDTO;
use App\Exceptions\Finance\CurrencyMismatchException;
use App\Exceptions\Finance\WalletNotFoundException;
use App\Models\ScheduledTransfer;
use App\Repositories\Contracts\ScheduledTransferRepositoryInterface;
use App\Repositories\Contracts\WalletRepositoryInterface;

/**
 * Grava o agendamento entre as carteiras principais. Saldo e limites só são verificados na execução.
 */
final readonly class CreateScheduledTransferService
{
    public function __construct(
        private WalletRepositoryInterface $walletRepository,
        private ScheduledTransferRepositoryInterface $scheduledTransferRepository,
    ) {}

    public function execute(CreateScheduledTransferDTO $dto): ScheduledTransfer
    {
        $from = $this->walletRepository->findByUserId($dto->userId)
            ?? throw new WalletNotFoundException('Carteira de origem não encontrada.');
        $to = $this->walletRepository->findByUserId($dto->toUserId)
            ?? throw new WalletNotFoundException('Carteira de destino não encontrada.');

        if ($from->currency !== $to->currency) {
            throw new CurrencyMismatchException('As carteiras de origem e destino usam moedas diferentes.');
        }

        $schedule = $this->scheduledTransferRepository->create(
            $dto->userId, $from->id, $to->id, $dto->amountCents, $from->currency, $dto->recurrence, $dto->nextRunAt,
        );

        return $schedule->setRelation('toWallet', $to);
    }
}
