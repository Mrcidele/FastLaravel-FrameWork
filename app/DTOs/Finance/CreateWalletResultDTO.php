<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Models\Wallet;

final readonly class CreateWalletResultDTO
{
    public function __construct(
        public Wallet $wallet,
        public bool $created,
    ) {}
}
