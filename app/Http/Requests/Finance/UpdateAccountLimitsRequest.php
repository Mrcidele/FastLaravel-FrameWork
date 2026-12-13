<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\DTOs\Finance\UpdateAccountLimitsDTO;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateAccountLimitsRequest extends FormRequest
{
    public const int MAX_LIMIT_CENTS = 100_000_000;

    public function authorize(): bool
    {
        // Sempre os limites do próprio usuário autenticado.
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $limit = ['nullable', 'integer', 'min:0', 'max:'.self::MAX_LIMIT_CENTS];

        return [
            'daily_limit_cents' => [...$limit, 'required_without_all:nightly_limit_cents,single_tx_limit_cents'],
            'nightly_limit_cents' => $limit,
            'single_tx_limit_cents' => $limit,
        ];
    }

    public function toDto(): UpdateAccountLimitsDTO
    {
        return UpdateAccountLimitsDTO::fromRequest($this);
    }
}
