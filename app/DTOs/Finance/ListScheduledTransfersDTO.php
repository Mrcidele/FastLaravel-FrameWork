<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Http\Requests\Finance\ListScheduledTransfersRequest;
use LogicException;

final readonly class ListScheduledTransfersDTO
{
    public function __construct(
        public int $userId,
        public ?string $cursor,
    ) {}

    public static function fromRequest(ListScheduledTransfersRequest $request): self
    {
        /** @var array{cursor?: string|null} $data */
        $data = $request->validated();

        $user = $request->user() ?? throw new LogicException('Listagem exige usuário autenticado.');

        return new self($user->id, $data['cursor'] ?? null);
    }
}
