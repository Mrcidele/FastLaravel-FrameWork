<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sub-carteiras (shards) de hot-wallets: mesmo usuário e moeda da principal, shard_index 1..N
     * (a principal fica com 0). Por isso a unicidade passa a ser (user_id, currency, shard_index).
     */
    public function up(): void
    {
        Schema::table('wallets', function (Blueprint $table): void {
            $table->foreignId('parent_wallet_id')->nullable()->constrained('wallets');
            $table->unsignedSmallInteger('shard_index')->default(0);
            $table->index('parent_wallet_id');
        });

        Schema::table('wallets', function (Blueprint $table): void {
            $table->unique(['user_id', 'currency', 'shard_index']);
        });

        Schema::table('wallets', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'currency']);
        });
    }

    /**
     * Falha se já houver shards (a unicidade antiga não os comporta).
     */
    public function down(): void
    {
        Schema::table('wallets', function (Blueprint $table): void {
            $table->unique(['user_id', 'currency']);
        });

        Schema::table('wallets', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'currency', 'shard_index']);
            $table->dropIndex(['parent_wallet_id']);
            $table->dropConstrainedForeignId('parent_wallet_id');
            $table->dropColumn('shard_index');
        });
    }
};
