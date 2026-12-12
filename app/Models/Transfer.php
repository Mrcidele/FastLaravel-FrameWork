<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Finance\PaymentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Status, refund_reference_id e refunded_at não são fillable: só mudam via TransferRepository.
 *
 * @property PaymentStatus $status
 * @property CarbonImmutable|null $refunded_at
 */
#[Fillable(['reference_id', 'from_wallet_id', 'to_wallet_id', 'amount_cents', 'currency', 'status'])]
class Transfer extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_wallet_id' => 'int',
            'to_wallet_id' => 'int',
            'amount_cents' => 'int',
            'status' => PaymentStatus::class,
            'refunded_at' => 'immutable_datetime',
        ];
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
