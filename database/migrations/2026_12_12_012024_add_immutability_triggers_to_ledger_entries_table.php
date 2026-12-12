<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION ledger_entries_immutable() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'Ledger entries are immutable.';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER ledger_entries_prevent_update BEFORE UPDATE ON ledger_entries
                    FOR EACH ROW EXECUTE FUNCTION ledger_entries_immutable();
                CREATE TRIGGER ledger_entries_prevent_delete BEFORE DELETE ON ledger_entries
                    FOR EACH ROW EXECUTE FUNCTION ledger_entries_immutable();
                -- TRUNCATE não dispara triggers de linha no PostgreSQL.
                CREATE TRIGGER ledger_entries_prevent_truncate BEFORE TRUNCATE ON ledger_entries
                    FOR EACH STATEMENT EXECUTE FUNCTION ledger_entries_immutable();
                SQL),
            'sqlite' => DB::unprepared(<<<'SQL'
                CREATE TRIGGER ledger_entries_prevent_update BEFORE UPDATE ON ledger_entries
                BEGIN
                    SELECT RAISE(ABORT, 'Ledger entries are immutable.');
                END;
                CREATE TRIGGER ledger_entries_prevent_delete BEFORE DELETE ON ledger_entries
                BEGIN
                    SELECT RAISE(ABORT, 'Ledger entries are immutable.');
                END;
                SQL),
            default => null, // Outros drivers: imutabilidade apenas na camada Eloquent.
        };
    }

    public function down(): void
    {
        match (DB::getDriverName()) {
            'pgsql' => DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS ledger_entries_prevent_truncate ON ledger_entries;
                DROP TRIGGER IF EXISTS ledger_entries_prevent_delete ON ledger_entries;
                DROP TRIGGER IF EXISTS ledger_entries_prevent_update ON ledger_entries;
                DROP FUNCTION IF EXISTS ledger_entries_immutable();
                SQL),
            'sqlite' => DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS ledger_entries_prevent_delete;
                DROP TRIGGER IF EXISTS ledger_entries_prevent_update;
                SQL),
            default => null,
        };
    }
};
