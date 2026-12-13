<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Enums\Finance\Currency;
use App\Http\Requests\Finance\CreateWalletRequest;
use LogicException;

final readonly class CreateWalletDTO
{
    public function __construct(
        public int $userId,
        public Currency $currency,
    ) {}

    public static function fromRequest(CreateWalletRequest $request): self
    {
        /** @var array{currency: string} $data */
        $data = $request->validated();

        $user = $request->user() ?? throw new LogicException('Abrir carteira exige usuário autenticado.');

        return new self(userId: $user->id, currency: Currency::from($data['currency']));
    }
}
