<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table): void {
            // Versão da chave HMAC que assinou o lançamento (rotação sem invalidar o histórico).
            $table->smallInteger('key_version')->default(1)->after('entry_hash');
        });
    }

    public function down(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table): void {
            $table->dropColumn('key_version');
        });
    }
};
