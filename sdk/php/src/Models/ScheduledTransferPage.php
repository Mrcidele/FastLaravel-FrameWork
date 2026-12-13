<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

final readonly class ScheduledTransferPage
{
    /**
     * @param  list<ScheduledTransfer>  $schedules
     */
    public function __construct(
        public array $schedules,
        public ?string $nextCursor,
        public int $perPage,
    ) {}

    /**
     * @param  array<string, mixed>  $body  resposta inteira (data + meta)
     */
    public static function fromArray(array $body): self
    {
        $meta = Json::object($body, 'meta');

        return new self(
            schedules: array_map(ScheduledTransfer::fromArray(...), Json::list($body, 'data')),
            nextCursor: Json::nullableString($meta, 'next_cursor'),
            perPage: Json::int($meta, 'per_page'),
        );
    }
}
