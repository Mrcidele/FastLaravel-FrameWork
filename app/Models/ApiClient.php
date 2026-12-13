<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Parceiro que assina com Ed25519: public_key_hex = 32 bytes em hex (64 caracteres).
 *
 * @property string $id
 * @property bool $is_active
 */
#[Fillable(['name', 'public_key_hex', 'is_active'])]
class ApiClient extends Model
{
    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'bool',
        ];
    }
}
