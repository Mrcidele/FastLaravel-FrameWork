<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

/**
 * Saldo exibido ao usuário: carteira + seus shards (hot-wallet), somados numa única leitura.
 */
final readonly class WalletSummaryDTO
{
    public function __construct(
        public int $walletId,
        public int $balanceCents,
        public string $currency,
    ) {}
}
