<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\DTOs\Finance\ProcessDepositDTO;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Webhook do provedor de pagamentos: a autenticidade vem da assinatura (VerifyPayloadSignatureMiddleware:deposits).
 */
final class ProcessDepositRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $externalId = $this->input('external_transaction_id');
        $currency = $this->input('currency');

        $this->merge([
            'external_transaction_id' => is_string($externalId) ? trim($externalId) : $externalId,
            'currency' => is_string($currency) ? strtoupper(trim($currency)) : $currency,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Chave de idempotência do depósito; "deposit:" + id cabe nos 64 caracteres de ledger_entries.idempotency_key.
            'external_transaction_id' => ['required', 'string', 'max:56', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'user_id' => ['required', 'integer', 'min:1'],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:100000000'],
            'currency' => ['required', 'string', 'size:3'],
        ];
    }

    public function toDto(): ProcessDepositDTO
    {
        return ProcessDepositDTO::fromRequest($this);
    }
}
