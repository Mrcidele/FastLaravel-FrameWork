<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Enums\Finance\ChainVerificationStatus;

final readonly class LedgerChainViolationDTO
{
    public function __construct(
        public int $walletId,
        public int $userId,
        public ChainVerificationStatus $status,
        public ?int $entryId,
    ) {}
}
