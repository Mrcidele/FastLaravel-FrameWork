<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Extrato: WHERE wallet_id = ? ORDER BY id DESC com cursor (id < ?) sem ordenar em memória.
        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->index(['wallet_id', 'id'], 'ledger_entries_wallet_statement_index');
        });
    }

    public function down(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->dropIndex('ledger_entries_wallet_statement_index');
        });
    }
};
