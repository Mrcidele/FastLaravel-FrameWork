<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

final readonly class ScheduledTransferInput
{
    private const array RECURRENCES = ['once', 'weekly', 'monthly'];

    public function __construct(
        public int $toUserId,
        public int $amountCents,
        /** once, weekly ou monthly */
        public string $recurrence,
        /** Primeira execução (no futuro). */
        public DateTimeInterface $nextRunAt,
    ) {
        if ($toUserId < 1 || $amountCents < 1) {
            throw new InvalidArgumentException('toUserId e amountCents devem ser >= 1.');
        }
        if (! in_array($recurrence, self::RECURRENCES, true)) {
            throw new InvalidArgumentException('recurrence deve ser once, weekly ou monthly.');
        }
    }

    /**
     * @return array<string, int|string>
     */
    public function toPayload(): array
    {
        $utc = DateTimeImmutable::createFromInterface($this->nextRunAt)->setTimezone(new DateTimeZone('UTC'));

        return [
            'to_user_id' => $this->toUserId,
            'amount_cents' => $this->amountCents,
            'recurrence' => $this->recurrence,
            'next_run_at' => $utc->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}
