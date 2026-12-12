<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transfers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reference_id')->unique();
            $table->foreignId('from_wallet_id')->constrained('wallets');
            $table->foreignId('to_wallet_id')->constrained('wallets');
            $table->unsignedBigInteger('amount_cents');
            $table->char('currency', 3);
            $table->string('status', 20);
            // Liga a transferência aos lançamentos do estorno (reconhece repetição da Idempotency-Key).
            $table->uuid('refund_reference_id')->nullable()->unique();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transfers');
    }
};
