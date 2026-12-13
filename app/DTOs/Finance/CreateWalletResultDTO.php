<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

final readonly class CreateWalletResultDTO
{
    public function __construct(
        public WalletSummaryDTO $wallet,
        public bool $created,
    ) {}
}
