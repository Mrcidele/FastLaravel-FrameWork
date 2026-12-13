<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\AccountLimitsDTO;
use App\Exceptions\Finance\TransactionLimitExceededException;
use App\Exceptions\Finance\VelocityLimitExceededException;
use App\Models\Wallet;
use App\Repositories\Contracts\AccountLimitRepositoryInterface;
use App\Repositories\Contracts\TransactionPolicyRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Regras de débito aplicadas dentro da transação, com a carteira já travada (débitos concorrentes da mesma
 * carteira são serializados, então as somas não correm): teto por transação, teto noturno (20h–06h),
 * teto diário (soma dos DEBIT do dia no Ledger + o valor) e velocity check de débitos idênticos.
 */
final readonly class TransactionPolicyGuardService
{
    public const int NIGHT_STARTS_AT_HOUR = 20;

    public const int NIGHT_ENDS_AT_HOUR = 6;

    public const int VELOCITY_WINDOW_SECONDS = 300;

    /** A partir de 3 débitos idênticos na janela, o próximo é bloqueado. */
    public const int VELOCITY_MAX_IDENTICAL = 3;

    public function __construct(
        private AccountLimitRepositoryInterface $limitRepository,
        private TransactionPolicyRepositoryInterface $policyRepository,
        private Config $config,
    ) {}

    public function assertTransferAllowed(Wallet $from, int $toUserId, int $amountCents): void
    {
        $now = CarbonImmutable::now();
        $this->assertWithinLimits($from, $amountCents, $now);

        $identical = $this->policyRepository->countRecentTransfers(
            $from->id, $toUserId, $amountCents, $now->subSeconds(self::VELOCITY_WINDOW_SECONDS),
        );
        $this->assertVelocity($identical);
    }

    public function assertWithdrawalAllowed(Wallet $from, string $destination, int $amountCents): void
    {
        $now = CarbonImmutable::now();
        $this->assertWithinLimits($from, $amountCents, $now);

        $identical = $this->policyRepository->countRecentWithdrawals(
            $from->id, $destination, $amountCents, $now->subSeconds(self::VELOCITY_WINDOW_SECONDS),
        );
        $this->assertVelocity($identical);
    }

    /**
     * Limites vigentes do usuário (aumento pendente só conta depois da carência); sem registro, os padrões.
     */
    public function limitsFor(int $userId, CarbonImmutable $now): AccountLimitsDTO
    {
        $limit = $this->limitRepository->findByUserId($userId);

        return ($limit === null ? AccountLimitsDTO::defaults() : AccountLimitsDTO::fromModel($limit))->matured($now);
    }

    /**
     * Início do período noturno em curso (20:00 de hoje ou de ontem), ou null fora dele.
     */
    public static function nightStartedAt(CarbonImmutable $localNow): ?CarbonImmutable
    {
        if ($localNow->hour >= self::NIGHT_STARTS_AT_HOUR) {
            return $localNow->setTime(self::NIGHT_STARTS_AT_HOUR, 0);
        }
        if ($localNow->hour < self::NIGHT_ENDS_AT_HOUR) {
            return $localNow->subDay()->setTime(self::NIGHT_STARTS_AT_HOUR, 0);
        }

        return null;
    }

    private function assertWithinLimits(Wallet $wallet, int $amountCents, CarbonImmutable $now): void
    {
        $limits = $this->limitsFor($wallet->user_id, $now);

        if ($amountCents > $limits->singleTxLimitCents) {
            throw new TransactionLimitExceededException('Valor acima do limite por transação.');
        }

        $localNow = $now->setTimezone($this->timezone());

        $nightStart = self::nightStartedAt($localNow);
        if ($nightStart !== null
            && $this->policyRepository->sumDebitsSince($wallet->id, $nightStart) + $amountCents > $limits->nightlyLimitCents) {
            throw new TransactionLimitExceededException('Valor acima do limite noturno (20h às 6h).');
        }

        if ($this->policyRepository->sumDebitsSince($wallet->id, $localNow->startOfDay()) + $amountCents > $limits->dailyLimitCents) {
            throw new TransactionLimitExceededException('Valor acima do limite diário.');
        }
    }

    private function assertVelocity(int $identicalRecentDebits): void
    {
        if ($identicalRecentDebits >= self::VELOCITY_MAX_IDENTICAL) {
            throw new VelocityLimitExceededException(
                'Muitas operações idênticas em sequência. Tente novamente em alguns minutos.',
                self::VELOCITY_WINDOW_SECONDS,
            );
        }
    }

    private function timezone(): string
    {
        $timezone = $this->config->get('finance.limits.timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'UTC';
    }
}
