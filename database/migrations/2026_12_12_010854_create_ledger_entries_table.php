<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('wallet_id')->constrained();
            $table->uuid('reference_id')->index();
            $table->string('idempotency_key', 64)->unique();
            $table->string('type', 10);
            $table->unsignedBigInteger('amount_cents');
            $table->bigInteger('balance_after_cents');
            $table->string('description', 255);
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
