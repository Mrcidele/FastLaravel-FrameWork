<?php

declare(strict_types=1);

namespace App\DTOs\Finance;

use App\Enums\Finance\EntryType;
use App\Http\Requests\Finance\ListLedgerEntriesRequest;
use LogicException;

final readonly class ListLedgerEntriesDTO
{
    public function __construct(
        public int $userId,
        public ?EntryType $type = null,
        public ?string $cursor = null,
    ) {}

    public static function fromRequest(ListLedgerEntriesRequest $request): self
    {
        /** @var array{type?: string|null, cursor?: string|null} $data */
        $data = $request->validated();

        $user = $request->user() ?? throw new LogicException('Extrato exige usuário autenticado.');

        return new self(
            userId: $user->id,
            type: isset($data['type']) ? EntryType::from($data['type']) : null,
            cursor: $data['cursor'] ?? null,
        );
    }
}
