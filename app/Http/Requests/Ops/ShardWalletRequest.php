<?php

declare(strict_types=1);

namespace App\Http\Requests\Ops;

use App\DTOs\Ops\ShardWalletDTO;
use Illuminate\Foundation\Http\FormRequest;

final class ShardWalletRequest extends FormRequest
{
    public const int DEFAULT_SHARDS = 8;

    public const int MAX_SHARDS = 64;

    public function authorize(): bool
    {
        // O papel de administrador é verificado pelo EnsureUserIsAdminMiddleware.
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            // Do parâmetro da rota: um "wallet_id" enviado no corpo é sobrescrito.
            'wallet_id' => $this->route('walletId'),
            'shards' => $this->input('shards', self::DEFAULT_SHARDS),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'wallet_id' => ['required', 'integer', 'min:1', 'max:9223372036854775807'],
            'shards' => ['required', 'integer', 'min:1', 'max:'.self::MAX_SHARDS],
        ];
    }

    public function toDto(): ShardWalletDTO
    {
        return ShardWalletDTO::fromRequest($this);
    }
}
