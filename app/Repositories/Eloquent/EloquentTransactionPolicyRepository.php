<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\Finance\EntryType;
use App\Enums\Finance\WebhookEvent;
use App\Models\LedgerEntry;
use App\Models\OutboxWebhook;
use App\Models\Transfer;
use App\Models\Wallet;
use App\Repositories\Contracts\TransactionPolicyRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as Config;

final readonly class EloquentTransactionPolicyRepository implements TransactionPolicyRepositoryInterface
{
    /** Teto de lançamentos examinados no velocity check (bem acima do limite de 3). */
    private const int VELOCITY_SCAN_LIMIT = 100;

    public function __construct(
        private LedgerEntry $ledgerEntry,
        private Transfer $transfer,
        private OutboxWebhook $outbox,
        private Wallet $wallet,
        private Config $config,
    ) {}

    public function sumDebitsSince(int $walletId, CarbonImmutable $since): int
    {
        return (int) $this->ledgerEntry->newQuery()
            ->where('wallet_id', $walletId)
            ->where('type', EntryType::DEBIT)
            ->where('created_at', '>=', $this->utc($since))
            ->sum('amount_cents');
    }

    public function countRecentTransfers(int $fromWalletId, int $toUserId, int $amountCents, CarbonImmutable $since): int
    {
        $references = $this->recentDebitReferences($fromWalletId, $amountCents, $since);
        if ($references === []) {
            return 0;
        }

        // Destino = usuário (a carteira creditada pode ser qualquer shard dele).
        return $this->transfer->newQuery()
            ->whereIn('reference_id', $references)
            ->where('from_wallet_id', $fromWalletId)
            ->whereIn('to_wallet_id', $this->wallet->newQuery()->select('id')->where('user_id', $toUserId))
            ->count();
    }

    public function countRecentWithdrawals(int $walletId, string $destination, int $amountCents, CarbonImmutable $since): int
    {
        $references = $this->recentDebitReferences($walletId, $amountCents, $since);
        if ($references === []) {
            return 0;
        }

        // O destino do saque só existe no payload do outbox (aggregate_id = reference_id, indexado);
        // a comparação fica em PHP para não depender de operadores JSON de cada banco.
        return $this->outbox->newQuery()
            ->where('event_type', WebhookEvent::WITHDRAWAL_REQUESTED)
            ->whereIn('aggregate_id', $references)
            ->get(['payload'])
            ->filter(static fn (OutboxWebhook $message): bool => ($message->payload['destination'] ?? null) === $destination)
            ->count();
    }

    /**
     * @return list<string>
     */
    private function recentDebitReferences(int $walletId, int $amountCents, CarbonImmutable $since): array
    {
        return array_values($this->ledgerEntry->newQuery()
            ->where('wallet_id', $walletId)
            ->where('type', EntryType::DEBIT)
            ->where('amount_cents', $amountCents)
            ->where('created_at', '>=', $this->utc($since))
            ->limit(self::VELOCITY_SCAN_LIMIT)
            ->pluck('reference_id')
            ->map(static fn ($reference): string => (string) $reference)
            ->all());
    }

    /**
     * created_at é gravado no fuso da aplicação; a janela pode ter sido calculada em outro.
     */
    private function utc(CarbonImmutable $moment): CarbonImmutable
    {
        $timezone = $this->config->get('app.timezone');

        return $moment->setTimezone(is_string($timezone) ? $timezone : 'UTC');
    }
}
