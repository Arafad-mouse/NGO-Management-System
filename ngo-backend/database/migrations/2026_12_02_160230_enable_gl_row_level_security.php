<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PostgreSQL Row-Level Security for the GL tables — the production isolation gate.
 *
 * Design:
 * - Tenant context travels in the `app.tenant_id` GUC: session-level for reads
 *   (set whenever OrganizationContext resolves), transaction-local via
 *   set_config(..., true) at every transaction begin so pooled connections
 *   can never leak a tenant across checkouts.
 * - No bypass mechanism in the policy itself: a settable bypass GUC would be
 *   self-escalation. Console/migration roles bypass via the BYPASSRLS role
 *   attribute or superuser status, never through anything the app role can do.
 * - FORCE RLS makes even the table owner subject to policies — ownership is
 *   not a bypass. The app connects as the restricted `easy_mfi_app` role in
 *   production; the migration role needs the BYPASSRLS attribute.
 * - journal_lines gains a denormalized organization_id so its policy needs no
 *   join back to journal_entries.
 *
 * Unset/NULL tenant context matches nothing — fail closed.
 */
return new class extends Migration
{
    private array $tables = [
        'journals',
        'chart_of_accounts',
        'accounting_periods',
        'journal_entries',
        'journal_lines',
        'account_mappings',
        'gl_account_balances',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('journal_lines', 'organization_id')) {
            Schema::table('journal_lines', function (Blueprint $table) {
                $table->foreignId('organization_id')->nullable()->after('journal_entry_id');
            });
        }
        DB::statement(<<<'SQL'
            UPDATE journal_lines SET organization_id = (
                SELECT organization_id FROM journal_entries WHERE journal_entries.id = journal_lines.journal_entry_id
            )
        SQL);
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement('ALTER TABLE journal_lines ALTER COLUMN organization_id SET NOT NULL');

        // Restricted application role — idempotent. Password comes from the
        // environment in real deployments; the default is dev-only.
        $password = str_replace("'", "''", env('RLS_APP_DB_PASSWORD', 'easy_mfi_app_dev'));
        DB::statement(<<<'SQL'
            DO $$
            BEGIN
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'easy_mfi_app') THEN
                    CREATE ROLE easy_mfi_app LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION;
                END IF;
            END
            $$;
        SQL);
        DB::statement("ALTER ROLE easy_mfi_app WITH LOGIN PASSWORD '{$password}'");
        DB::statement('GRANT USAGE ON SCHEMA public TO easy_mfi_app');

        foreach ($this->tables as $table) {
            DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO easy_mfi_app");
            DB::statement("GRANT USAGE, SELECT ON SEQUENCE {$table}_id_seq TO easy_mfi_app");
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("DROP POLICY IF EXISTS tenant_isolation ON {$table}");
            DB::statement(<<<SQL
                CREATE POLICY tenant_isolation ON {$table}
                USING (organization_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)
                WITH CHECK (organization_id = NULLIF(current_setting('app.tenant_id', true), '')::bigint)
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            foreach ($this->tables as $table) {
                DB::statement("DROP POLICY IF EXISTS tenant_isolation ON {$table}");
                DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
                DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
            }
        }
        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropColumn('organization_id');
        });
    }
};
