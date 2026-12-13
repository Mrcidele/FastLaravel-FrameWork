<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Contagem de pendentes/failed no GET /api/v1/ops/health sem varrer as mensagens entregues.
     */
    public function up(): void
    {
        Schema::table('outbox_webhooks', function (Blueprint $table): void {
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::table('outbox_webhooks', function (Blueprint $table): void {
            $table->dropIndex(['status']);
        });
    }
};
