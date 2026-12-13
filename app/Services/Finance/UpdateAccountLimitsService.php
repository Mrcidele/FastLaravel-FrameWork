<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\AccountLimitsDTO;
use App\DTOs\Finance\UpdateAccountLimitsDTO;
use App\Repositories\Contracts\AccountLimitRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Redução vale na hora (e cancela o aumento pendente daquele limite); aumento fica pendente por 24h, para
 * que uma sessão roubada não consiga liberar um saque grande imediatamente. Um aumento novo reinicia a
 * carência de todos os pendentes.
 */
final readonly class UpdateAccountLimitsService
{
    public const int INCREASE_GRACE_HOURS = 24;

    public function __construct(
        private AccountLimitRepositoryInterface $limitRepository,
    ) {}

    public function execute(UpdateAccountLimitsDTO $dto): AccountLimitsDTO
    {
        return DB::transaction(function () use ($dto): AccountLimitsDTO {
            $this->limitRepository->firstOrCreateForUser($dto->userId);
            $limit = $this->limitRepository->findByUserIdForUpdate($dto->userId)
                ?? throw new LogicException('Limites do usuário não encontrados.');

            $now = CarbonImmutable::now();
            $state = AccountLimitsDTO::fromModel($limit)->matured($now);

            [$daily, $pendingDaily, $raisedDaily] = self::change($state->dailyLimitCents, $state->pendingDailyLimitCents, $dto->dailyLimitCents);
            [$nightly, $pendingNightly, $raisedNightly] = self::change($state->nightlyLimitCents, $state->pendingNightlyLimitCents, $dto->nightlyLimitCents);
            [$single, $pendingSingle, $raisedSingle] = self::change($state->singleTxLimitCents, $state->pendingSingleTxLimitCents, $dto->singleTxLimitCents);

            $hasPending = $pendingDaily !== null || $pendingNightly !== null || $pendingSingle !== null;
            $effectiveAt = match (true) {
                $raisedDaily || $raisedNightly || $raisedSingle => $now->addHours(self::INCREASE_GRACE_HOURS),
                $hasPending => $state->effectiveAt,
                default => null,
            };

            $next = new AccountLimitsDTO($daily, $nightly, $single, $pendingDaily, $pendingNightly, $pendingSingle, $effectiveAt);
            $this->limitRepository->apply($limit, $next);

            return $next;
        });
    }

    /**
     * @return array{int, ?int, bool} [vigente, pendente, aumento pedido agora]
     */
    private static function change(int $current, ?int $pending, ?int $requested): array
    {
        if ($requested === null) {
            return [$current, $pending, false];
        }
        if ($requested <= $current) {
            return [$requested, null, false];
        }

        return [$current, $requested, true];
    }
}
