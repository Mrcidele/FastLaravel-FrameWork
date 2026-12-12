<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Wallet>
 */
class WalletFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'currency' => 'BRL',
            'balance_cents' => 0,
        ];
    }

    public function withBalance(int $cents): static
    {
        return $this->state(fn (): array => ['balance_cents' => $cents]);
    }
}
