<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\DTOs\Finance\RefundTransferDTO;
use Illuminate\Foundation\Http\FormRequest;

final class RefundTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        // A posse da transferência é verificada no RefundTransferService, com a linha travada.
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        // Ambos vêm de fora do corpo: valores homônimos enviados no payload são sobrescritos.
        $this->merge([
            'reference_id' => $this->route('referenceId'),
            'idempotency_key' => $this->header('Idempotency-Key'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reference_id' => ['required', 'string', 'uuid'],
            'idempotency_key' => ['required', 'string', 'max:64', 'uuid'],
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

    public function toDto(): RefundTransferDTO
    {
        return RefundTransferDTO::fromRequest($this);
    }
}
