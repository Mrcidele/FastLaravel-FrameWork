<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Lançamentos anteriores a esta migration ficam sem hash e são reportados pela reconciliação
        // (as triggers de imutabilidade impedem preenchê-los retroativamente).
        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->char('entry_hash', 64)->nullable();
        });

        // Âncora do fim da cadeia: detecta remoção dos últimos lançamentos.
        Schema::table('wallets', function (Blueprint $table): void {
            $table->char('last_entry_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('wallets', function (Blueprint $table): void {
            $table->dropColumn('last_entry_hash');
        });

        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->dropColumn('entry_hash');
        });
    }
};
