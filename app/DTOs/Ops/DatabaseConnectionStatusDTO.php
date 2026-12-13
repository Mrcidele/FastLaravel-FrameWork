<?php

declare(strict_types=1);

namespace App\DTOs\Ops;

final readonly class DatabaseConnectionStatusDTO
{
    public function __construct(
        public bool $ok,
        public ?float $latencyMs,
    ) {}

    public static function down(): self
    {
        return new self(false, null);
    }
}
