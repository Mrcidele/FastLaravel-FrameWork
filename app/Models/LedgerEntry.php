<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Finance\EntryType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property EntryType $type
 * @property int $key_version
 */
#[Fillable([
    'wallet_id',
    'reference_id',
    'idempotency_key',
    'type',
    'amount_cents',
    'balance_after_cents',
    'description',
    'entry_hash',
    'key_version',
])]
class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(static fn (): never => throw new LogicException('Ledger entries are immutable.'));
        static::deleting(static fn (): never => throw new LogicException('Ledger entries are immutable.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'wallet_id' => 'int',
            'type' => EntryType::class,
            'amount_cents' => 'int',
            'balance_after_cents' => 'int',
            'key_version' => 'int',
        ];
    }

    /**
     * @return BelongsTo<Wallet, $this>
     */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }
}
