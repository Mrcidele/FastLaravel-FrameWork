<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Limites transacionais por usuário (TransactionPolicyGuardService). Aumentos ficam em pending_* até
     * effective_at (carência de 24h); reduções valem na hora.
     */
    public function up(): void
    {
        Schema::create('account_limits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained();
            $table->bigInteger('daily_limit_cents')->default(500_000);
            $table->bigInteger('nightly_limit_cents')->default(100_000);
            $table->bigInteger('single_tx_limit_cents')->default(200_000);
            $table->bigInteger('pending_daily_limit_cents')->nullable();
            $table->bigInteger('pending_nightly_limit_cents')->nullable();
            $table->bigInteger('pending_single_tx_limit_cents')->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->timestamps();
        });

        // Usuários já cadastrados recebem os limites padrão.
        $now = now();
        DB::table('account_limits')->insertUsing(
            ['user_id', 'created_at', 'updated_at'],
            DB::table('users')->select('id')->selectRaw('?, ?', [$now, $now]),
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('account_limits');
    }
};
