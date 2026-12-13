<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PostgreSQL: converte ledger_entries em tabela particionada por mês (RANGE em created_at).
 * Outros drivers (SQLite nos testes) mantêm a tabela comum, com o mesmo esquema visível para a aplicação.
 *
 * - A PK passa a ser (id, created_at); id continua vindo da mesma sequence.
 * - UNIQUE global em idempotency_key é impossível numa tabela particionada por created_at: a unicidade fica
 *   em ledger_entry_idempotency_keys, alimentada por trigger na mesma transação (violação = SQLSTATE 23505).
 * - Triggers de UPDATE/DELETE no pai valem para todas as partições; TRUNCATE precisa de trigger em cada uma.
 * - ledger_entries_default só recebe linhas se faltar a partição do mês (finance:ensure-ledger-partitions).
 */
return new class extends Migration
{
    private const string COLUMNS = 'id, wallet_id, reference_id, idempotency_key, type, amount_cents, balance_after_cents, description, created_at, entry_hash, key_version';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE ledger_entries RENAME TO ledger_entries_legacy;
            ALTER TABLE ledger_entries_legacy RENAME CONSTRAINT ledger_entries_pkey TO ledger_entries_legacy_pkey;

            CREATE TABLE ledger_entries (
                id bigint NOT NULL DEFAULT nextval('ledger_entries_id_seq'),
                wallet_id bigint NOT NULL,
                reference_id uuid NOT NULL,
                idempotency_key varchar(64) NOT NULL,
                type varchar(10) NOT NULL,
                amount_cents bigint NOT NULL,
                balance_after_cents bigint NOT NULL,
                description varchar(255) NOT NULL,
                created_at timestamp(0) without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
                entry_hash char(64) NULL,
                key_version smallint NOT NULL DEFAULT 1,
                CONSTRAINT ledger_entries_pkey PRIMARY KEY (id, created_at)
            ) PARTITION BY RANGE (created_at);

            CREATE TABLE ledger_entries_default PARTITION OF ledger_entries DEFAULT;
            SQL);

        $oldest = DB::scalar('SELECT min(created_at) FROM ledger_entries_legacy');
        $now = CarbonImmutable::now()->startOfMonth();
        $month = is_string($oldest) ? CarbonImmutable::parse($oldest)->startOfMonth() : $now;
        for (; $month->lessThanOrEqualTo($now->addMonths(2)); $month = $month->addMonth()) {
            $this->createMonthlyPartition($month);
        }

        // created_at nulo (não deveria existir: o Eloquent sempre preenche) vira o instante da migração.
        $columns = self::COLUMNS;
        $select = str_replace('created_at', 'COALESCE(created_at, CURRENT_TIMESTAMP)', $columns);
        DB::unprepared(<<<SQL
            INSERT INTO ledger_entries ({$columns}) SELECT {$select} FROM ledger_entries_legacy ORDER BY id;
            ALTER SEQUENCE ledger_entries_id_seq OWNED BY ledger_entries.id;
            DROP TABLE ledger_entries_legacy;

            ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_wallet_id_foreign
                FOREIGN KEY (wallet_id) REFERENCES wallets (id);
            CREATE INDEX ledger_entries_reference_id_index ON ledger_entries (reference_id);
            CREATE INDEX ledger_entries_idempotency_key_index ON ledger_entries (idempotency_key);
            CREATE INDEX ledger_entries_wallet_reconciliation_index ON ledger_entries (wallet_id, type, amount_cents);
            CREATE INDEX ledger_entries_wallet_statement_index ON ledger_entries (wallet_id, id);

            CREATE TABLE ledger_entry_idempotency_keys (
                idempotency_key varchar(64) NOT NULL,
                CONSTRAINT ledger_entry_idempotency_keys_pkey PRIMARY KEY (idempotency_key)
            );
            INSERT INTO ledger_entry_idempotency_keys (idempotency_key) SELECT idempotency_key FROM ledger_entries;

            CREATE OR REPLACE FUNCTION ledger_entries_claim_idempotency_key() RETURNS trigger AS $$
            BEGIN
                INSERT INTO ledger_entry_idempotency_keys (idempotency_key) VALUES (NEW.idempotency_key);
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER ledger_entries_claim_idempotency_key BEFORE INSERT ON ledger_entries
                FOR EACH ROW EXECUTE FUNCTION ledger_entries_claim_idempotency_key();
            CREATE TRIGGER ledger_entries_prevent_update BEFORE UPDATE ON ledger_entries
                FOR EACH ROW EXECUTE FUNCTION ledger_entries_immutable();
            CREATE TRIGGER ledger_entries_prevent_delete BEFORE DELETE ON ledger_entries
                FOR EACH ROW EXECUTE FUNCTION ledger_entries_immutable();
            CREATE TRIGGER ledger_entries_prevent_truncate BEFORE TRUNCATE ON ledger_entries
                FOR EACH STATEMENT EXECUTE FUNCTION ledger_entries_immutable();
            CREATE TRIGGER ledger_entries_default_prevent_truncate BEFORE TRUNCATE ON ledger_entries_default
                FOR EACH STATEMENT EXECUTE FUNCTION ledger_entries_immutable();

            CREATE TRIGGER ledger_entry_idempotency_keys_prevent_update BEFORE UPDATE ON ledger_entry_idempotency_keys
                FOR EACH ROW EXECUTE FUNCTION ledger_entries_immutable();
            CREATE TRIGGER ledger_entry_idempotency_keys_prevent_delete BEFORE DELETE ON ledger_entry_idempotency_keys
                FOR EACH ROW EXECUTE FUNCTION ledger_entries_immutable();
            CREATE TRIGGER ledger_entry_idempotency_keys_prevent_truncate BEFORE TRUNCATE ON ledger_entry_idempotency_keys
                FOR EACH STATEMENT EXECUTE FUNCTION ledger_entries_immutable();
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $columns = self::COLUMNS;
        DB::unprepared(<<<SQL
            ALTER TABLE ledger_entries RENAME TO ledger_entries_partitioned;
            ALTER TABLE ledger_entries_partitioned RENAME CONSTRAINT ledger_entries_pkey TO ledger_entries_partitioned_pkey;
            ALTER TABLE ledger_entries_partitioned RENAME CONSTRAINT ledger_entries_wallet_id_foreign TO ledger_entries_partitioned_wallet_id_foreign;
            ALTER INDEX ledger_entries_reference_id_index RENAME TO ledger_entries_partitioned_reference_id_index;
            ALTER INDEX ledger_entries_wallet_reconciliation_index RENAME TO ledger_entries_partitioned_reconciliation_index;
            ALTER INDEX ledger_entries_wallet_statement_index RENAME TO ledger_entries_partitioned_statement_index;

            CREATE TABLE ledger_entries (
                id bigint NOT NULL DEFAULT nextval('ledger_entries_id_seq'),
                wallet_id bigint NOT NULL,
                reference_id uuid NOT NULL,
                idempotency_key varchar(64) NOT NULL,
                type varchar(10) NOT NULL,
                amount_cents bigint NOT NULL,
                balance_after_cents bigint NOT NULL,
                description varchar(255) NOT NULL,
                created_at timestamp(0) without time zone NULL,
                entry_hash char(64) NULL,
                key_version smallint NOT NULL DEFAULT 1,
                CONSTRAINT ledger_entries_pkey PRIMARY KEY (id),
                CONSTRAINT ledger_entries_idempotency_key_unique UNIQUE (idempotency_key),
                CONSTRAINT ledger_entries_wallet_id_foreign FOREIGN KEY (wallet_id) REFERENCES wallets (id)
            );
            INSERT INTO ledger_entries ({$columns}) SELECT {$columns} FROM ledger_entries_partitioned ORDER BY id;
            ALTER SEQUENCE ledger_entries_id_seq OWNED BY ledger_entries.id;
            DROP TABLE ledger_entries_partitioned CASCADE;
            DROP TABLE ledger_entry_idempotency_keys;
            DROP FUNCTION ledger_entries_claim_idempotency_key();

            CREATE INDEX ledger_entries_reference_id_index ON ledger_entries (reference_id);
            CREATE INDEX ledger_entries_wallet_reconciliation_index ON ledger_entries (wallet_id, type, amount_cents);
            CREATE INDEX ledger_entries_wallet_statement_index ON ledger_entries (wallet_id, id);
            CREATE TRIGGER ledger_entries_prevent_update BEFORE UPDATE ON ledger_entries
                FOR EACH ROW EXECUTE FUNCTION ledger_entries_immutable();
            CREATE TRIGGER ledger_entries_prevent_delete BEFORE DELETE ON ledger_entries
                FOR EACH ROW EXECUTE FUNCTION ledger_entries_immutable();
            CREATE TRIGGER ledger_entries_prevent_truncate BEFORE TRUNCATE ON ledger_entries
                FOR EACH STATEMENT EXECUTE FUNCTION ledger_entries_immutable();
            SQL);
    }

    private function createMonthlyPartition(CarbonImmutable $month): void
    {
        $name = 'ledger_entries_'.$month->format('\yY\mm');
        $from = $month->format('Y-m-d H:i:s');
        $to = $month->addMonth()->format('Y-m-d H:i:s');

        DB::unprepared(<<<SQL
            CREATE TABLE {$name} PARTITION OF ledger_entries FOR VALUES FROM ('{$from}') TO ('{$to}');
            CREATE TRIGGER {$name}_prevent_truncate BEFORE TRUNCATE ON {$name}
                FOR EACH STATEMENT EXECUTE FUNCTION ledger_entries_immutable();
            SQL);
    }
};
