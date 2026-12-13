<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\DTOs\Finance\ListScheduledTransfersDTO;
use App\Models\ScheduledTransfer;
use App\Repositories\Contracts\ScheduledTransferRepositoryInterface;
use Illuminate\Contracts\Pagination\CursorPaginator;

final readonly class ScheduledTransferQueryService
{
    public const int PER_PAGE = 25;

    public function __construct(
        private ScheduledTransferRepositoryInterface $scheduledTransferRepository,
    ) {}

    /**
     * @return CursorPaginator<int, ScheduledTransfer>
     */
    public function listForUser(ListScheduledTransfersDTO $dto): CursorPaginator
    {
        return $this->scheduledTransferRepository->paginateForUser($dto->userId, self::PER_PAGE, $dto->cursor);
    }
}
