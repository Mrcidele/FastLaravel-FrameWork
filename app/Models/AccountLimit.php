<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Só user_id é fillable: os valores mudam pelo AccountLimitRepositoryInterface::apply().
 *
 * @property int $user_id
 * @property int $daily_limit_cents
 * @property int $nightly_limit_cents
 * @property int $single_tx_limit_cents
 * @property int|null $pending_daily_limit_cents
 * @property int|null $pending_nightly_limit_cents
 * @property int|null $pending_single_tx_limit_cents
 * @property CarbonImmutable|null $effective_at
 */
#[Fillable(['user_id'])]
class AccountLimit extends Model
{
    /**
     * Espelha os defaults da migration.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'daily_limit_cents' => 500_000,
        'nightly_limit_cents' => 100_000,
        'single_tx_limit_cents' => 200_000,
        'pending_daily_limit_cents' => null,
        'pending_nightly_limit_cents' => null,
        'pending_single_tx_limit_cents' => null,
        'effective_at' => null,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'int',
            'daily_limit_cents' => 'int',
            'nightly_limit_cents' => 'int',
            'single_tx_limit_cents' => 'int',
            'pending_daily_limit_cents' => 'int',
            'pending_nightly_limit_cents' => 'int',
            'pending_single_tx_limit_cents' => 'int',
            'effective_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
