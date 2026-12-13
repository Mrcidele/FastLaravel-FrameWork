<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Multi-moeda: uma carteira por (usuário, moeda) em vez de uma por usuário. O índice composto é
     * criado antes de remover o antigo, para a FK de user_id nunca ficar sem índice.
     */
    public function up(): void
    {
        Schema::table('wallets', function (Blueprint $table): void {
            $table->unique(['user_id', 'currency']);
        });

        Schema::table('wallets', function (Blueprint $table): void {
            $table->dropUnique(['user_id']);
        });
    }

    /**
     * Falha se algum usuário já tiver mais de uma carteira.
     */
    public function down(): void
    {
        Schema::table('wallets', function (Blueprint $table): void {
            $table->unique('user_id');
        });

        Schema::table('wallets', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'currency']);
        });
    }
};
