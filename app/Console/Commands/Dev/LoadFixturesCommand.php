<?php

declare(strict_types=1);

namespace App\Console\Commands\Dev;

use App\DTOs\Finance\ProcessDepositDTO;
use App\DTOs\User\CreateUserDTO;
use App\Repositories\Contracts\WalletRepositoryInterface;
use App\Services\Finance\ProcessDepositService;
use App\Services\User\CreateUserService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Contas para os testes de carga (scripts/load-smoke.sh e tests/load/*.js). O saldo entra por
 * ProcessDepositService, como um cash-in real: passa pelo ledger, pela cadeia HMAC e pelo outbox.
 */
final class LoadFixturesCommand extends Command
{
    /** @var string */
    protected $signature = 'dev:load-fixtures
        {--users=8 : Quantidade de contas}
        {--balance=50000 : Saldo inicial de cada conta, em centavos}
        {--output= : Arquivo JSON com user_id, token, email e phone (permissão 0600)}
        {--ttl=120 : Validade dos tokens Sanctum, em minutos}';

    /** @var string */
    protected $description = 'Cria contas com carteira, saldo (via depósito) e token Sanctum para testes de carga';

    public function handle(
        CreateUserService $users,
        WalletRepositoryInterface $wallets,
        ProcessDepositService $deposits,
    ): int {
        if ($this->laravel->environment('production')) {
            $this->components->error('dev:load-fixtures não roda em produção.');

            return self::FAILURE;
        }

        $count = (int) $this->option('users');
        $balance = (int) $this->option('balance');
        $ttl = (int) $this->option('ttl');
        $output = $this->option('output');
        if ($count < 2 || $count > 500 || $balance < 1 || $balance > 100_000_000 || $ttl < 1 || ! is_string($output) || $output === '') {
            $this->components->error('Use --users entre 2 e 500, --balance entre 1 e 100000000, --ttl >= 1 e --output.');

            return self::INVALID;
        }

        $run = Str::lower(Str::random(10));
        $expiresAt = CarbonImmutable::now()->addMinutes($ttl);
        $accounts = [];

        for ($i = 1; $i <= $count; $i++) {
            $user = $users->execute(new CreateUserDTO(
                name: "Load {$run} {$i}",
                email: "load-{$run}-{$i}@load.test",
                password: Str::password(32),
                phone: '119'.str_pad((string) random_int(0, 99_999_999), 8, '0', STR_PAD_LEFT),
            ));
            $wallets->firstOrCreateForUser($user->id, 'BRL');
            $deposits->execute(new ProcessDepositDTO("load-{$run}-{$i}", $user->id, $balance, 'BRL'));

            $accounts[] = [
                'user_id' => $user->id,
                'token' => $user->createToken("load-test:{$run}", ['*'], $expiresAt)->plainTextToken,
                'email' => $user->email,
                'phone' => $user->phone,
            ];
        }

        // Os tokens são credenciais: o arquivo nasce legível só pelo dono e nada é impresso no terminal.
        $previous = umask(0077);
        $written = file_put_contents($output, json_encode($accounts, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        umask($previous);
        if ($written === false) {
            $this->components->error("Não foi possível gravar {$output}.");

            return self::FAILURE;
        }
        chmod($output, 0600);

        $this->components->info("{$count} contas criadas (run {$run}, {$balance} centavos cada, tokens até {$expiresAt->toIso8601String()}) em {$output}.");

        return self::SUCCESS;
    }
}
