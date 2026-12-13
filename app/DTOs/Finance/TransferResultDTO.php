<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Models\LedgerEntry;

final readonly class TransferResultDTO
{
    public function __construct(
        public string $referenceId,
        public int $fromUserId,
        public int $toUserId,
        public LedgerEntry $debit,
        public LedgerEntry $credit,
        public bool $replayed,
        // Preenchida quando o destino veio por chave: a resposta mostra a chave, não o id interno.
        public ?string $toKey = null,
    ) {}
}
