<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Enums\Finance\EntryType;

final readonly class LedgerChainEntryDTO
{
    public function __construct(
        public int $id,
        public EntryType $type,
        public int $amountCents,
        public int $balanceAfterCents,
        public string $referenceId,
        public int $keyVersion,
        public ?string $entryHash,
    ) {}
}
