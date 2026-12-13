<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_transfers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('from_wallet_id')->constrained('wallets');
            $table->foreignId('to_wallet_id')->constrained('wallets');
            $table->unsignedBigInteger('amount_cents');
            $table->char('currency', 3);
            $table->string('recurrence', 20);
            $table->timestamp('next_run_at')->index();
            $table->string('status', 20);
            $table->text('last_error')->nullable();
            $table->timestamps();

            // Varredura do processador (status = scheduled AND next_run_at <= now) e listagem por cursor.
            $table->index(['status', 'next_run_at']);
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_transfers');
    }
};
