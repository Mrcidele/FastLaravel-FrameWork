<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Http\Requests\Finance\UpdateAccountLimitsRequest;
use LogicException;

/**
 * Campo nulo = limite não alterado.
 */
final readonly class UpdateAccountLimitsDTO
{
    public function __construct(
        public int $userId,
        public ?int $dailyLimitCents,
        public ?int $nightlyLimitCents,
        public ?int $singleTxLimitCents,
    ) {}

    public static function fromRequest(UpdateAccountLimitsRequest $request): self
    {
        /** @var array{daily_limit_cents?: int|string|null, nightly_limit_cents?: int|string|null, single_tx_limit_cents?: int|string|null} $data */
        $data = $request->validated();

        $user = $request->user() ?? throw new LogicException('Alterar limites exige usuário autenticado.');
        $cents = static fn (int|string|null $value): ?int => $value === null ? null : (int) $value;

        return new self(
            userId: $user->id,
            dailyLimitCents: $cents($data['daily_limit_cents'] ?? null),
            nightlyLimitCents: $cents($data['nightly_limit_cents'] ?? null),
            singleTxLimitCents: $cents($data['single_tx_limit_cents'] ?? null),
        );
    }
}
