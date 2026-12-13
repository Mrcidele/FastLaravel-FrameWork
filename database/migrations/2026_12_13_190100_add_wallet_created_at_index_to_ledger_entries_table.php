<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Soma diária/noturna e velocity check (débitos da carteira por janela de tempo). No PostgreSQL o índice
     * do pai particionado é criado em todas as partições, inclusive nas futuras.
     */
    public function up(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->index(['wallet_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->dropIndex(['wallet_id', 'created_at']);
        });
    }
};
