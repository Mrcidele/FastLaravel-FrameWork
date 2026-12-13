<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Finance\ScheduledTransferStatus;
use App\Enums\Finance\TransferRecurrence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Status, next_run_at (depois da criação) e last_error só mudam via ScheduledTransferRepository.
 *
 * @property string $id
 * @property TransferRecurrence $recurrence
 * @property ScheduledTransferStatus $status
 * @property CarbonImmutable $next_run_at
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['user_id', 'from_wallet_id', 'to_wallet_id', 'amount_cents', 'currency', 'recurrence', 'next_run_at'])]
class ScheduledTransfer extends Model
{
    use HasUuids;

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'scheduled',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'int',
            'from_wallet_id' => 'int',
            'to_wallet_id' => 'int',
            'amount_cents' => 'int',
            'recurrence' => TransferRecurrence::class,
            'status' => ScheduledTransferStatus::class,
            'next_run_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Wallet, $this>
     */
    public function fromWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'from_wallet_id');
    }

    /**
     * @return BelongsTo<Wallet, $this>
     */
    public function toWallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'to_wallet_id');
    }
}
