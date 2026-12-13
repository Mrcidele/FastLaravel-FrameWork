<?php

declare(strict_types=1);

namespace App\Http\Requests\Finance;

use App\DTOs\Finance\ExchangeCurrencyDTO;
use App\Enums\Finance\Currency;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ExchangeCurrencyRequest extends FormRequest
{
    /** Taxa máxima aceita: 1.000.000 unidades de destino por unidade de origem. */
    public const int MAX_RATE_MICROS = 1_000_000_000_000;

    public function authorize(): bool
    {
        // O câmbio é sempre entre carteiras do próprio usuário autenticado.
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $from = $this->input('from_currency');
        $to = $this->input('to_currency');

        $this->merge([
            // Sempre do header: um "idempotency_key" enviado no corpo é sobrescrito.
            'idempotency_key' => $this->header('Idempotency-Key'),
            'from_currency' => is_string($from) ? strtoupper(trim($from)) : $from,
            'to_currency' => is_string($to) ? strtoupper(trim($to)) : $to,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'idempotency_key' => ['required', 'string', 'max:64', 'uuid'],
            'from_currency' => ['required', 'string', 'max:3', Rule::enum(Currency::class)],
            'to_currency' => ['required', 'string', 'max:3', Rule::enum(Currency::class), 'different:from_currency'],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:100000000'],
            // Taxa inteira × 1.000.000 (ex.: 0,181818 → 181818): o cálculo nunca passa por float.
            'rate_micros' => ['required', 'integer', 'min:1', 'max:'.self::MAX_RATE_MICROS],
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

    public function toDto(): ExchangeCurrencyDTO
    {
        return ExchangeCurrencyDTO::fromRequest($this);
    }
}
