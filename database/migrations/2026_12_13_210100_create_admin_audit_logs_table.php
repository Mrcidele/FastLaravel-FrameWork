<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_audit_logs', function (Blueprint $table): void {
            $table->id();
            // Sem FK: o registro de auditoria sobrevive ao usuário (e um ON DELETE SET NULL seria um UPDATE barrado).
            $table->unsignedBigInteger('actor_user_id')->nullable()->index();
            $table->string('action', 100);
            $table->string('method', 10);
            $table->string('path', 255);
            $table->string('ip_address', 45)->nullable();
            $table->char('trace_id', 32)->nullable();
            $table->char('payload_hash', 64);
            $table->unsignedSmallInteger('status_code');
            $table->timestamp('created_at')->useCurrent()->index();
        });

        match (DB::getDriverName()) {
            'pgsql' => DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION admin_audit_logs_immutable() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'Admin audit logs are immutable.';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER admin_audit_logs_prevent_update BEFORE UPDATE ON admin_audit_logs
                    FOR EACH ROW EXECUTE FUNCTION admin_audit_logs_immutable();
                CREATE TRIGGER admin_audit_logs_prevent_delete BEFORE DELETE ON admin_audit_logs
                    FOR EACH ROW EXECUTE FUNCTION admin_audit_logs_immutable();
                CREATE TRIGGER admin_audit_logs_prevent_truncate BEFORE TRUNCATE ON admin_audit_logs
                    FOR EACH STATEMENT EXECUTE FUNCTION admin_audit_logs_immutable();
                SQL),
            // SQLite não tem TRUNCATE; DELETE sem WHERE dispara o trigger de DELETE.
            'sqlite' => DB::unprepared(<<<'SQL'
                CREATE TRIGGER admin_audit_logs_prevent_update BEFORE UPDATE ON admin_audit_logs
                BEGIN
                    SELECT RAISE(ABORT, 'Admin audit logs are immutable.');
                END;
                CREATE TRIGGER admin_audit_logs_prevent_delete BEFORE DELETE ON admin_audit_logs
                BEGIN
                    SELECT RAISE(ABORT, 'Admin audit logs are immutable.');
                END;
                SQL),
            default => null, // Outros drivers: imutabilidade apenas na camada Eloquent.
        };
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TABLE IF EXISTS admin_audit_logs; DROP FUNCTION IF EXISTS admin_audit_logs_immutable();');

            return;
        }

        Schema::dropIfExists('admin_audit_logs');
    }
};
