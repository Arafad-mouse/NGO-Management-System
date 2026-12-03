<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Support\OrganizationContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Production-gate proof: PostgreSQL RLS isolates tenant GL data at database
 * level. Assertions run through the restricted `easy_mfi_app` role — the
 * production application posture. The default test role is a superuser in
 * local dev, and superusers bypass RLS unconditionally, so it proves nothing.
 */
class PostgresRlsIsolationTest extends TestCase
{
    // No RefreshDatabase: isolation is proven across two separate database
    // connections, and uncommitted fixtures would be invisible to the second
    // one. Fixtures are committed and cleaned up manually in tearDown.
    private int $orgA;

    private int $orgB;

    private Connection $rls;

    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('RLS is PostgreSQL-only.');
        }

        // No RefreshDatabase (its per-test transactions would hide committed
        // fixtures from the second connection), so migrate and seed once here.
        if (! self::$migrated) {
            Artisan::call('migrate:fresh', ['--force' => true]);
            Artisan::call('db:seed', ['--force' => true]);
            self::$migrated = true;
        }

        config(['database.connections.pgsql_restricted' => array_merge(
            config('database.connections.pgsql'),
            ['username' => 'easy_mfi_app', 'password' => env('RLS_APP_DB_PASSWORD', 'easy_mfi_app_dev')]
        )]);
        DB::purge('pgsql_restricted');
        $this->rls = DB::connection('pgsql_restricted');

        // Seed fixtures as superuser (bypasses RLS — migration/console posture).
        $this->orgA = Organization::where('is_legacy', true)->firstOrFail()->id;
        $this->orgB = Organization::create(['name' => 'Org B', 'is_legacy' => false])->id;

        foreach ([$this->orgA, $this->orgB] as $org) {
            $period = DB::table('accounting_periods')->insertGetId([
                'organization_id' => $org, 'name' => 'FY-RLS-'.$org,
                'start_date' => '2020-01-01', 'end_date' => '2020-12-31', 'status' => 'open',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $journalId = DB::table('journals')->insertGetId([
                'organization_id' => $org, 'code' => 'GJ-'.$org, 'name' => 'General', 'type' => 'general',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $id = DB::table('journal_entries')->insertGetId([
                'organization_id' => $org, 'period_id' => $period, 'journal_id' => $journalId,
                'entry_date' => '2020-06-01', 'memo' => 'rls-test', 'event' => 'rls.test',
                'journal_number' => 'RLS-'.$org, 'status' => 'draft', 'currency' => 'SLSH',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->rls->disconnect();
            DB::purge('pgsql_restricted');
            // Manual fixture cleanup, children first. Org A rows use the same
            // distinctive marker event and are removed the same way.
            foreach ([$this->orgA, $this->orgB] as $org) {
                DB::table('journal_entries')->where('organization_id', $org)->where('event', 'rls.test')->delete();
                DB::table('journals')->where('organization_id', $org)->where('code', 'GJ-'.$org)->delete();
                DB::table('accounting_periods')->where('organization_id', $org)->where('name', 'FY-RLS-'.$org)->delete();
            }
            DB::table('organizations')->where('id', $this->orgB)->delete();
        }
        parent::tearDown();
    }

    private function asTenant(int $orgId): void
    {
        $this->rls->statement('SELECT set_config(?, ?, false)', ['app.tenant_id', (string) $orgId]);
    }

    public function test_unset_tenant_context_fails_closed(): void
    {
        $this->assertSame(0, $this->rls->table('journal_entries')->count());
        $this->assertSame(0, $this->rls->table('chart_of_accounts')->count());
        $this->assertSame(0, $this->rls->table('accounting_periods')->count());
        $this->assertSame(0, $this->rls->table('gl_account_balances')->count());
        $this->assertSame(0, $this->rls->table('journals')->count());
    }

    public function test_tenant_sees_only_own_rows(): void
    {
        $this->asTenant($this->orgA);
        $rows = $this->rls->table('journal_entries')->pluck('organization_id')->unique()->sort()->values();
        $this->assertEquals([$this->orgA], $rows->all());
        $periods = $this->rls->table('accounting_periods')->pluck('organization_id')->unique();
        $this->assertEquals([$this->orgA], $periods->values()->all());

        $this->asTenant($this->orgB);
        $rows = $this->rls->table('journal_entries')->pluck('organization_id')->unique()->sort()->values();
        $this->assertEquals([$this->orgB], $rows->all());
    }

    public function test_cross_tenant_insert_rejected_by_with_check(): void
    {
        $this->asTenant($this->orgA);
        $periodId = $this->rls->table('accounting_periods')->value('id');
        $journalId = $this->rls->table('journals')->value('id');

        try {
            $this->rls->table('journal_entries')->insert([
                'organization_id' => $this->orgB, 'period_id' => $periodId, 'journal_id' => $journalId,
                'entry_date' => '2020-06-01', 'memo' => 'evil', 'event' => 'rls.evil',
                'journal_number' => 'EVIL-1', 'status' => 'posting', 'currency' => 'SLSH',
            ]);
            $this->fail('cross-tenant insert was not rejected');
        } catch (QueryException $e) {
            $this->assertStringContainsString('row-level security', $e->getMessage());
        }
    }

    public function test_cross_tenant_update_and_delete_invisible(): void
    {
        $this->asTenant($this->orgA);
        // Org B's row is invisible: update/delete by its id affects zero rows.
        $orgBEntry = DB::table('journal_entries')->where('organization_id', $this->orgB)->value('id');
        $this->assertSame(0, $this->rls->table('journal_entries')->where('id', $orgBEntry)->update(['memo' => 'hijack']));
        $this->assertSame(0, $this->rls->table('journal_entries')->where('id', $orgBEntry)->delete());
    }

    public function test_restricted_role_cannot_disable_rls_or_policies(): void
    {
        foreach ([
            'ALTER TABLE journal_entries DISABLE ROW LEVEL SECURITY',
            'DROP POLICY tenant_isolation ON journal_entries',
        ] as $sql) {
            try {
                $this->rls->statement($sql);
                $this->fail("restricted role executed: {$sql}");
            } catch (QueryException) {
            }
        }
    }

    public function test_non_gl_tables_isolated(): void
    {
        foreach (['customers', 'loans', 'savings_accounts', 'branches', 'organization_memberships'] as $table) {
            $this->assertSame(0, $this->rls->table($table)->count(), "{$table} visible without tenant");
        }

        $this->asTenant($this->orgA);
        foreach (['customers', 'loans', 'branches'] as $table) {
            $orgs = $this->rls->table($table)->pluck('organization_id')->unique();
            $this->assertTrue($orgs->every(fn ($o) => $o === $this->orgA), "{$table} leaked another tenant");
        }
    }

    public function test_restricted_role_insert_uses_sequences(): void
    {
        // Proves sequence grants: an INSERT as the app role allocates ids.
        $this->asTenant($this->orgA);
        $id = $this->rls->table('branches')->insertGetId([
            'organization_id' => $this->orgA, 'code' => 'RLS-BR', 'name' => 'RLS Branch',
            'address' => 'X', 'phone' => '1',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertGreaterThan(0, $id);
        DB::table('branches')->where('id', $id)->delete();
    }

    public function test_pooled_connection_interleaving_no_leak(): void
    {
        // Simulates a pooled connection serving interleaved tenant work: each
        // transaction pins its own local context, session context between
        // transactions never widens visibility.
        $this->asTenant($this->orgA);

        $this->rls->beginTransaction();
        $this->rls->statement('SELECT set_config(?, ?, true)', ['app.tenant_id', (string) $this->orgB]);
        $inTxn = $this->rls->table('journal_entries')->pluck('organization_id')->unique()->sort()->values()->all();
        $this->rls->commit();
        $this->assertEquals([$this->orgB], $inTxn);

        // After commit the local setting evaporates; the pool handing this
        // connection to tenant A's next request sees A's session context.
        $afterCommit = $this->rls->table('journal_entries')->pluck('organization_id')->unique()->sort()->values()->all();
        $this->assertEquals([$this->orgA], $afterCommit);

        // The TransactionBeginning listener re-pins context from the application
        // singleton at every begin. With no resolved context (this test), a
        // transaction fails closed even when the session GUC names a tenant —
        // a stolen pooled connection can never widen visibility on its own.
        $this->rls->beginTransaction();
        $noOverride = $this->rls->table('journal_entries')->count();
        $this->rls->rollBack();
        $this->assertSame(0, $noOverride);
    }

    public function test_transaction_auto_pins_singleton_tenant(): void
    {
        // The real request flow: the app resolves organization context once,
        // and every transaction pins it transaction-locally with no manual SQL.
        $org = Organization::findOrFail($this->orgA);
        $membership = new OrganizationMembership([
            'organization_id' => $org->id, 'application_role' => 'admin', 'status' => 'active',
        ]);
        app(OrganizationContext::class)->set($org, $membership);
        $this->rls->statement('SELECT set_config(?, ?, false)', ['app.tenant_id', (string) $this->orgA]);

        $this->rls->beginTransaction();
        $rows = $this->rls->table('journal_entries')->pluck('organization_id')->unique()->sort()->values()->all();
        $this->rls->rollBack();
        $this->assertEquals([$this->orgA], $rows);
    }

    public function test_transaction_local_context_overrides_session(): void
    {
        $this->asTenant($this->orgA);
        $this->rls->beginTransaction();
        $this->rls->statement('SELECT set_config(?, ?, true)', ['app.tenant_id', (string) $this->orgB]);
        $rows = $this->rls->table('journal_entries')->pluck('organization_id')->unique();
        $this->assertEquals([$this->orgB], $rows->values()->all());
        $this->rls->rollBack();

        // After rollback the transaction-local setting is gone; session context rules again.
        $rows = $this->rls->table('journal_entries')->pluck('organization_id')->unique();
        $this->assertEquals([$this->orgA], $rows->values()->all());
    }
}
