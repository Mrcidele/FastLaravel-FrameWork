<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\WalletFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * O saldo (balance_cents) e a âncora da cadeia (last_entry_hash) não são fillable:
 * só mudam via lançamento no ledger. Shard = sub-carteira de uma hot-wallet (parent_wallet_id
 * preenchido, shard_index 1..N); a principal tem parent_wallet_id nulo e shard_index 0.
 *
 * @property int|null $parent_wallet_id
 * @property int $shard_index
 */
#[Fillable(['user_id', 'currency', 'parent_wallet_id', 'shard_index'])]
class Wallet extends Model
{
    /** @use HasFactory<WalletFactory> */
    use HasFactory;

    /**
     * Espelha os defaults da migration para o model recém-criado já ter os atributos.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency' => 'BRL',
        'balance_cents' => 0,
        'last_entry_hash' => null,
        'parent_wallet_id' => null,
        'shard_index' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'int',
            'balance_cents' => 'int',
            'parent_wallet_id' => 'int',
            'shard_index' => 'int',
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
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'parent_wallet_id');
    }

    /**
     * @return HasMany<Wallet, $this>
     */
    public function shards(): HasMany
    {
        return $this->hasMany(Wallet::class, 'parent_wallet_id');
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
