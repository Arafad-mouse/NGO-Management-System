<?php

namespace Tests\Feature;

use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Services\AccountingProvisioningService;
use App\Services\PostingService;
use App\Support\OrganizationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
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
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        DB::transaction(fn () => PostingService::postManual($lines));
    }

    public function test_provisioning_failure_is_fail_closed_and_retryable(): void
    {
        $organization = Organization::factory()->create(['primary_currency' => 'ZZZ']);
        $service = app(AccountingProvisioningService::class);

        try {
            $service->provision($organization);
            $this->fail('An unsupported functional currency must fail provisioning.');
        } catch (\RuntimeException) {
            $this->assertSame('failed', $organization->fresh()->accounting_status);
        }

        $organization->update(['primary_currency' => 'USD']);
        $service->provision($organization->fresh());

        $this->assertSame('ready', $organization->fresh()->accounting_status);
    }

    public function test_journal_numbers_and_periods_are_independent_per_organization(): void
    {
        $organizations = Organization::factory()->count(2)->create(['primary_currency' => 'USD']);
        $journalNumbers = [];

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

            $this->assertDatabaseHas('accounting_periods', [
                'organization_id' => $organization->id,
                'name' => 'FY-2026',
                'status' => 'open',
            ]);
        }

        $this->assertSame(['JV-2026-000001', 'JV-2026-000001'], $journalNumbers);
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
            DB::table('journal_entries')->where('id', $entry->id)->update(['memo' => 'tampered']);
            $this->fail('PostgreSQL must reject changes to a posted journal.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('journal_entries', [
                'id' => $entry->id,
                'memo' => 'tampered',
            ]);
        }

    }
}
