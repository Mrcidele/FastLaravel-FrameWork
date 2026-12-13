<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\DTOs\Finance\RequestWithdrawalDTO;
use Illuminate\Foundation\Http\FormRequest;

final class WithdrawalRequest extends FormRequest
{
    public function authorize(): bool
    {
        // O saque é sempre da carteira do próprio usuário autenticado.
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $destination = $this->input('destination');

        $this->merge([
            // Sempre do header: um "idempotency_key" enviado no corpo é sobrescrito.
            'idempotency_key' => $this->header('Idempotency-Key'),
            'destination' => is_string($destination) ? trim($destination) : $destination,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'max:64', 'uuid'],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:100000000'],
            // Chave Pix ou conta de destino, repassada ao processador pelo webhook withdrawal.requested.
            'destination' => ['required', 'string', 'max:140'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'idempotency_key' => 'Idempotency-Key',
        ];
    }

    public function toDto(): RequestWithdrawalDTO
    {
        return RequestWithdrawalDTO::fromRequest($this);
    }
}
