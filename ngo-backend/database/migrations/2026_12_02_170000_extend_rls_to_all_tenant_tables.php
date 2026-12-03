<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Extends the GL row-level security pattern (see 2026_12_02_160230) to every
 * remaining tenant-owned table. Same policy: row visible/writable only when
 * organization_id matches the app.tenant_id GUC; unset context fails closed;
 * FORCE RLS so ownership is not a bypass. The superuser/migration roles bypass
 * via role attributes, never through anything the app role can set.
 */
return new class extends Migration
{
    private array $tables = [
        'audit_logs', 'branches', 'collateral_assets', 'collateral_documents',
        'collateral_pledges', 'collateral_valuations', 'collection_allocations',
        'collections', 'customer_registration_guarantors', 'customer_registrations',
        'customers', 'disbursements', 'financing_application_collaterals',
        'financing_application_decisions', 'financing_application_documents',
        'financing_application_guarantors', 'financing_applications',
        'financing_contracts', 'fx_rates', 'gl_checker_designations',
        'guarantee_approvals', 'guarantee_disputes', 'guarantee_releases',
        'guarantees', 'guarantor_assessments', 'guarantor_consents',
        'guarantor_documents', 'guarantors', 'loan_installments', 'loans',
        'org_settings', 'organization_memberships', 'recovery_activities',
        'reversal_requests', 'savings_accounts', 'savings_transactions',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($this->tables as $table) {
            DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO easy_mfi_app");
            if (DB::selectOne("SELECT 1 FROM pg_class WHERE relname = '{$table}_id_seq' AND relkind = 'S'")) {
                DB::statement("GRANT USAGE, SELECT ON SEQUENCE {$table}_id_seq TO easy_mfi_app");
            }
            // RLS filters on organization_id — make sure the scan is cheap.
            DB::statement("CREATE INDEX IF NOT EXISTS idx_{$table}_org ON {$table} (organization_id)");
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
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach ($this->tables as $table) {
            DB::statement("DROP POLICY IF EXISTS tenant_isolation ON {$table}");
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} DISABLE ROW LEVEL SECURITY");
        }
    }
};
