<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\DTOs\Finance\CreateWalletDTO;
use App\Enums\Finance\Currency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreateWalletRequest extends FormRequest
{
    public function authorize(): bool
    {
        // A carteira é sempre aberta para o próprio usuário autenticado.
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $currency = $this->input('currency');

        $this->merge([
            'currency' => is_string($currency) ? strtoupper(trim($currency)) : $currency,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'currency' => ['required', 'string', 'max:3', Rule::enum(Currency::class)],
        ];
    }

    public function toDto(): CreateWalletDTO
    {
        return CreateWalletDTO::fromRequest($this);
    }
}
