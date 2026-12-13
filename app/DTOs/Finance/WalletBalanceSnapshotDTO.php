<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

final readonly class WalletBalanceSnapshotDTO
{
    public function __construct(
        public int $walletId,
        public int $userId,
        public int $storedBalanceCents,
        public int $ledgerBalanceCents,
        public ?int $lastEntryId = null,
        public ?string $lastEntryHash = null,
    ) {}

    public function differenceCents(): int
    {
        return $this->storedBalanceCents - $this->ledgerBalanceCents;
    }
}
