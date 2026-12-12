<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cobre a soma por carteira da reconciliação sem tocar na tabela (index-only scan).
        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->index(['wallet_id', 'type', 'amount_cents'], 'ledger_entries_wallet_reconciliation_index');
        });
    }

    public function down(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->dropIndex('ledger_entries_wallet_reconciliation_index');
        });
    }
};
