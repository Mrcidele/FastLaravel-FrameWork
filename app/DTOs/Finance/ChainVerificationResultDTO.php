<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Enums\Finance\ChainVerificationStatus;

final readonly class ChainVerificationResultDTO
{
    /**
     * @param  int|null  $failedIndex  índice (no lote) do primeiro lançamento inválido
     * @param  string|null  $lastHash  hash (hex) do último lançamento válido; null se nenhum
     * @param  int|null  $lastKeyVersion  key_version do último lançamento válido; null se nenhum
     */
    public function __construct(
        public ChainVerificationStatus $status,
        public ?int $failedIndex,
        public int $finalBalanceCents,
        public ?string $lastHash,
        public ?int $lastKeyVersion = null,
    ) {}

    public function isValid(): bool
    {
        return $this->status === ChainVerificationStatus::VALID;
    }
}
