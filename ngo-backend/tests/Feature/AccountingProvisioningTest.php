<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\OrganizationController;
use App\Models\Branch;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\AccountingProvisioningService;
use App\Services\PostingService;
use App\Support\OrganizationContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountingProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_provisioning_is_idempotent_and_uses_tenant_owned_accounts(): void
    {
        $legacy = Organization::where('is_legacy', true)->firstOrFail();
        $organization = Organization::factory()->create([
            'primary_currency' => 'USD',
        ]);
        $service = app(AccountingProvisioningService::class);

        $service->provision($organization);
        $firstAccountCount = GlAccount::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->count();
        $service->provision($organization->fresh());

        $tenantAccount = GlAccount::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->where('code', '1010')
            ->firstOrFail();
        $legacyAccount = GlAccount::withoutGlobalScopes()
            ->where('organization_id', $legacy->id)
            ->where('code', '1010')
            ->firstOrFail();

        $this->assertSame('ready', $organization->fresh()->accounting_status);
        $this->assertSame('USD', $organization->fresh()->primary_currency);
        $this->assertSame($firstAccountCount, GlAccount::withoutGlobalScopes()
            ->where('organization_id', $organization->id)->count());
        $this->assertNotSame($legacyAccount->id, $tenantAccount->id);
    }

    public function test_organization_synchronization_provisions_before_reporting_success(): void
    {
        $user = User::create([
            'name' => 'New MFI Owner',
            'email' => 'mfi-owner@example.test',
            'phone' => '700000001',
            'password' => bcrypt('test'),
            'role' => 'staff',
            'status' => 'active',
        ]);
        $request = Request::create('/api/v1/organizations/synchronize', 'POST', [
            'name' => 'New MFI',
        ]);
        $request->attributes->set('clerk_claims', (object) [
            'org_id' => 'org_phase1_sync',
            'org_role' => 'org:admin',
        ]);
        $request->setUserResolver(fn (): User => $user);

        $response = app(OrganizationController::class)->synchronize($request);
        $organization = Organization::where('clerk_organization_id', 'org_phase1_sync')->firstOrFail();

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('ready', $organization->accounting_status);
        $this->assertSame('SLSH', $organization->primary_currency);
        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'application_role' => 'owner',
            'status' => 'active',
        ]);
    }

    public function test_posting_rejects_unready_organizations_and_foreign_accounts(): void
    {
        $organization = Organization::factory()->create(['primary_currency' => 'USD']);
        $legacyOrganizationId = Organization::where('is_legacy', true)->value('id');
        $foreignAccountIds = GlAccount::withoutGlobalScopes()
            ->where('organization_id', $legacyOrganizationId)
            ->whereIn('code', ['1010', '1100'])
            ->orderBy('code')
            ->pluck('id')
            ->all();
        $context = app(OrganizationContext::class);
        $context->set($organization, new OrganizationMembership([
            'organization_id' => $organization->id,
            'user_id' => 1,
        ]));
        $lines = [
            ['account_id' => $foreignAccountIds[0], 'debit' => '10', 'credit' => '0'],
            ['account_id' => $foreignAccountIds[1], 'debit' => '0', 'credit' => '10'],
        ];

        try {
            PostingService::postManual($lines);
            $this->fail('Posting must reject an unready organization.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('not ready', $exception->getMessage());
        }

        app(AccountingProvisioningService::class)->provision($organization);
        $this->expectException(ModelNotFoundException::class);
        DB::transaction(fn () => PostingService::postManual($lines));
    }

    public function test_provisioning_failure_is_fail_closed_and_retryable(): void
    {
        $legacyOrganization = Organization::where('is_legacy', true)->firstOrFail();
        $legacyOrganization->update(['is_legacy' => false]);
        $organization = Organization::factory()->create(['primary_currency' => 'USD']);
        $service = app(AccountingProvisioningService::class);

        try {
            $service->provision($organization);
            $this->fail('Provisioning without a template must fail.');
        } catch (\RuntimeException) {
            $this->assertSame('failed', $organization->fresh()->accounting_status);
            $this->assertDatabaseMissing('journals', ['organization_id' => $organization->id]);
        }

        $legacyOrganization->update(['is_legacy' => true]);
        $service->provision($organization->fresh());

        $this->assertSame('ready', $organization->fresh()->accounting_status);
    }

    public function test_journal_numbers_and_periods_are_independent_per_organization(): void
    {
        $organizations = collect([
            Organization::factory()->create(['primary_currency' => 'USD']),
            Organization::factory()->create(['primary_currency' => 'SLSH']),
        ]);
        $journalNumbers = [];
        $journalCurrencies = [];

        foreach ($organizations as $organization) {
            app(AccountingProvisioningService::class)->provision($organization);
            app(OrganizationContext::class)->set($organization, new OrganizationMembership([
                'organization_id' => $organization->id,
                'user_id' => 1,
            ]));

            $accountIds = GlAccount::whereIn('code', ['1010', '1100'])->orderBy('code')->pluck('id');
            $entry = DB::transaction(fn (): JournalEntry => PostingService::postManual([
                ['account_id' => $accountIds[0], 'debit' => '10', 'credit' => '0'],
                ['account_id' => $accountIds[1], 'debit' => '0', 'credit' => '10'],
            ], ['entry_date' => '2026-06-15']));
            $journalNumbers[] = $entry->journal_number;
            $journalCurrencies[] = $entry->currency;

            $this->assertDatabaseHas('accounting_periods', [
                'organization_id' => $organization->id,
                'name' => 'FY-2026',
                'status' => 'open',
            ]);
        }

        $this->assertSame(['JV-2026-000001', 'JV-2026-000001'], $journalNumbers);
        $this->assertSame(['USD', 'SLSH'], $journalCurrencies);
    }

    public function test_functional_currency_is_locked_after_activity_without_rewriting_history(): void
    {
        $organization = Organization::factory()->create(['primary_currency' => 'USD']);
        app(AccountingProvisioningService::class)->provision($organization);
        $user = User::create([
            'name' => 'Currency Owner',
            'email' => 'currency-owner@example.test',
            'phone' => '700000002',
            'password' => bcrypt('test'),
            'role' => 'admin',
            'status' => 'active',
        ]);
        app(OrganizationContext::class)->set($organization, new OrganizationMembership([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'application_role' => 'owner',
        ]));
        $accountIds = GlAccount::withoutGlobalScopes()
            ->where('organization_id', $organization->id)
            ->whereIn('code', ['1010', '1100'])
            ->orderBy('code')
            ->pluck('id')
            ->all();
        $entry = DB::transaction(fn (): JournalEntry => PostingService::postManual([
            ['account_id' => $accountIds[0], 'debit' => '25', 'credit' => '0'],
            ['account_id' => $accountIds[1], 'debit' => '0', 'credit' => '25'],
        ], ['entry_date' => '2026-06-15']));
        $historicalAmounts = $entry->lines()
            ->orderBy('id')
            ->get(['debit', 'credit', 'base_debit', 'base_credit'])
            ->toArray();
        $request = Request::create('/api/v1/organizations/current', 'PUT', [
            'primary_currency' => 'SLSH',
        ]);
        $request->attributes->set('organization', $organization);
        $request->setUserResolver(fn (): User => $user);

        $response = app(OrganizationController::class)->update($request);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('FUNCTIONAL_CURRENCY_LOCKED', $response->getData(true)['code']);
        $this->assertSame('USD', $organization->fresh()->primary_currency);
        $this->assertSame(
            $historicalAmounts,
            $entry->lines()->orderBy('id')->get(['debit', 'credit', 'base_debit', 'base_credit'])->toArray()
        );
    }

    public function test_posting_rejects_foreign_journals_and_branches(): void
    {
        $first = Organization::factory()->create(['primary_currency' => 'USD']);
        $second = Organization::factory()->create(['primary_currency' => 'SLSH']);
        $service = app(AccountingProvisioningService::class);
        $service->provision($first);
        $service->provision($second);
        $context = app(OrganizationContext::class);
        $context->set($second, new OrganizationMembership([
            'organization_id' => $second->id,
            'user_id' => 1,
        ]));
        $foreignBranch = Branch::factory()->create();
        $foreignJournalId = (int) DB::table('journals')
            ->where('organization_id', $second->id)
            ->where('code', 'JV')
            ->value('id');
        $context->set($first, new OrganizationMembership([
            'organization_id' => $first->id,
            'user_id' => 1,
        ]));
        $accountIds = GlAccount::whereIn('code', ['1010', '1100'])
            ->orderBy('code')
            ->pluck('id')
            ->all();
        $lines = [
            ['account_id' => $accountIds[0], 'debit' => '5', 'credit' => '0'],
            ['account_id' => $accountIds[1], 'debit' => '0', 'credit' => '5'],
        ];

        try {
            DB::transaction(fn () => PostingService::postManual($lines, [
                'entry_date' => '2026-06-15',
                'journal_id' => $foreignJournalId,
            ]));
            $this->fail('A foreign journal must not be selected for posting.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('journal', strtolower($exception->getMessage()));
        }

        try {
            DB::transaction(fn () => PostingService::postManual($lines, [
                'entry_date' => '2026-06-15',
                'branch_id' => $foreignBranch->id,
            ]));
            $this->fail('A foreign branch must not be selected for posting.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('branch', strtolower($exception->getMessage()));
        }
    }

    public function test_posted_journals_are_immutable_in_postgresql(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL trigger verification requires a PostgreSQL test database.');
        }

        $organization = Organization::where('is_legacy', true)->firstOrFail();
        app(OrganizationContext::class)->set($organization, new OrganizationMembership([
            'organization_id' => $organization->id,
            'user_id' => 1,
        ]));
        $debit = GlAccount::where('code', '1010')->firstOrFail();
        $credit = GlAccount::where('code', '1100')->firstOrFail();
        $entry = DB::transaction(fn (): JournalEntry => PostingService::postManual([
            ['account_id' => $debit->id, 'debit' => '10', 'credit' => '0'],
            ['account_id' => $credit->id, 'debit' => '0', 'credit' => '10'],
        ]));

        try {
            DB::transaction(fn () => DB::table('journal_entries')
                ->where('id', $entry->id)
                ->update(['memo' => 'tampered']));
            $this->fail('PostgreSQL must reject changes to a posted journal.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('journal_entries', [
                'id' => $entry->id,
                'memo' => 'tampered',
            ]);
        }
    }

    public function test_unbalanced_journal_is_rejected_by_postgresql_constraint_trigger(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL trigger verification requires a PostgreSQL test database.');
        }

        $organization = Organization::where('is_legacy', true)->firstOrFail();
        app(OrganizationContext::class)->set($organization, new OrganizationMembership([
            'organization_id' => $organization->id,
            'user_id' => 1,
        ]));
        $journalId = DB::table('journals')
            ->where('organization_id', $organization->id)
            ->where('code', 'JV')
            ->value('id');
        $periodId = DB::table('accounting_periods')
            ->where('organization_id', $organization->id)
            ->where('name', 'FY-2026')
            ->value('id');
        $accountId = GlAccount::where('code', '1010')->value('id');

        try {
            DB::transaction(function () use ($organization, $journalId, $periodId, $accountId): void {
                $entry = JournalEntry::create([
                    'organization_id' => $organization->id,
                    'journal_id' => $journalId,
                    'journal_number' => 'JV-2026-999999',
                    'event' => 'manual',
                    'entry_date' => '2026-06-15',
                    'period_id' => $periodId,
                    'currency' => 'SLSH',
                    'fx_rate' => '1',
                    'status' => 'posting',
                ]);
                JournalLine::create([
                    'organization_id' => $organization->id,
                    'journal_entry_id' => $entry->id,
                    'account_id' => $accountId,
                    'debit' => '10',
                    'credit' => '0',
                    'base_debit' => '10',
                    'base_credit' => '0',
                ]);
                $entry->update(['status' => 'posted']);
                DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            });
            $this->fail('PostgreSQL must reject an unbalanced posted journal.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('journal_entries', [
                'journal_number' => 'JV-2026-999999',
            ]);
        }
    }

    public function test_postgresql_foreign_keys_reject_cross_tenant_account_mappings(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL ownership verification requires a PostgreSQL test database.');
        }

        $legacy = Organization::where('is_legacy', true)->firstOrFail();
        $tenant = Organization::factory()->create(['primary_currency' => 'USD']);
        app(AccountingProvisioningService::class)->provision($tenant);
        $foreignAccountId = GlAccount::withoutGlobalScopes()
            ->where('organization_id', $legacy->id)
            ->where('code', '1010')
            ->value('id');
        $mapping = DB::table('account_mappings')
            ->where('organization_id', $tenant->id)
            ->where('event', PostingService::EVENT_LOAN_DISBURSEMENT)
            ->where('payment_type', 'cash')
            ->first();

        try {
            DB::transaction(fn () => DB::table('account_mappings')
                ->where('id', $mapping->id)
                ->update(['debit_account_id' => $foreignAccountId]));
            $this->fail('PostgreSQL must reject a cross-tenant account reference.');
        } catch (QueryException) {
            $this->assertDatabaseHas('account_mappings', [
                'id' => $mapping->id,
                'debit_account_id' => $mapping->debit_account_id,
            ]);
        }
    }
}
