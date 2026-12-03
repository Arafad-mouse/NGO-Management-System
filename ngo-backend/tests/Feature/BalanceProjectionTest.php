<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\GlAccount;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\PostingService;
use App\Support\OrganizationContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BalanceProjectionTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'code' => 'BR-BP', 'name' => 'Projection Branch', 'address' => 'A', 'phone' => '1', 'status' => 'active',
        ]);
        $this->admin = User::create([
            'name' => 'Admin', 'phone' => '01711000041', 'password' => bcrypt('x'),
            'branch_id' => $this->branch->id, 'role' => 'admin', 'status' => 'active',
        ]);
        $organization = Organization::where('is_legacy', true)->firstOrFail();
        app(OrganizationContext::class)->set($organization, OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $this->admin->id,
            'branch_id' => $this->branch->id,
            'application_role' => 'admin',
            'status' => 'active',
        ]));
    }

    private function lines(string $amount): array
    {
        return [
            ['account_id' => GlAccount::byCode('1010')->id, 'debit' => $amount, 'credit' => '0'],
            ['account_id' => GlAccount::byCode('4010')->id, 'debit' => '0', 'credit' => $amount],
        ];
    }

    private function balanceFor(int $accountId, ?int $periodId = null)
    {
        $periodId ??= AccountingPeriod::where('status', 'open')->whereDate('start_date', '<=', now())->whereDate('end_date', '>=', now())->firstOrFail()->id;

        return DB::table('gl_account_balances')
            ->where('account_id', $accountId)
            ->where('period_id', $periodId)
            ->where('currency', 'SLSH')
            ->whereNull('branch_id')
            ->first();
    }

    public function test_machine_posting_updates_projection_in_same_transaction(): void
    {
        PostingService::postManual($this->lines('400'), ['actor' => $this->admin]);

        $cash = $this->balanceFor(GlAccount::byCode('1010')->id);
        $this->assertNotNull($cash);
        $this->assertEquals('400.0000', $cash->period_debit);
        $this->assertEquals('400.0000', $cash->period_base_debit);
        $this->assertEquals('400.0000', $cash->closing_base_debit);
        $this->assertEquals('0.0000', $cash->opening_base_debit);

        $income = $this->balanceFor(GlAccount::byCode('4010')->id);
        $this->assertEquals('400.0000', $income->period_credit);
    }

    public function test_repeated_postings_accumulate(): void
    {
        PostingService::postManual($this->lines('400'), ['actor' => $this->admin, 'source_type' => 'a', 'source_id' => 1]);
        PostingService::postManual($this->lines('250.5'), ['actor' => $this->admin, 'source_type' => 'a', 'source_id' => 2]);

        $cash = $this->balanceFor(GlAccount::byCode('1010')->id);
        $this->assertEquals('650.5000', $cash->period_debit);
        $this->assertEquals('650.5000', $cash->closing_base_debit);
    }

    public function test_manual_journal_updates_projection_at_approval_not_at_draft(): void
    {
        $je = PostingService::createDraft($this->lines('300'), ['actor' => $this->admin]);
        $this->assertNull($this->balanceFor(GlAccount::byCode('1010')->id));

        PostingService::submitDraft($je, $this->admin);
        $this->assertNull($this->balanceFor(GlAccount::byCode('1010')->id));

        $checker = User::create([
            'name' => 'Checker2', 'phone' => '01711000042', 'password' => bcrypt('x'),
            'branch_id' => $this->branch->id, 'role' => 'admin', 'status' => 'active',
        ]);
        PostingService::approveAndPost($je, $checker);

        $cash = $this->balanceFor(GlAccount::byCode('1010')->id);
        $this->assertEquals('300.0000', $cash->period_debit);
    }

    public function test_carry_forward_opening_from_prior_period(): void
    {
        // Post into the current period.
        PostingService::postManual($this->lines('400'), ['actor' => $this->admin]);
        $currentPeriod = AccountingPeriod::where('status', 'open')->whereDate('start_date', '<=', now())->whereDate('end_date', '>=', now())->firstOrFail();

        // Create a later period after every seeded one and post into it.
        $maxEnd = AccountingPeriod::where('organization_id', $currentPeriod->organization_id)->max('end_date');
        $later = AccountingPeriod::create([
            'organization_id' => $currentPeriod->organization_id,
            'name' => 'FY-LATER',
            'start_date' => Carbon::parse($maxEnd)->addDay(),
            'end_date' => Carbon::parse($maxEnd)->addYear(),
            'status' => 'open',
        ]);
        PostingService::postManual($this->lines('100'), [
            'actor' => $this->admin,
            'entry_date' => $later->start_date->toDateString(),
        ]);

        $cash = $this->balanceFor(GlAccount::byCode('1010')->id, $later->id);
        // Opening carries the prior period's closing; movement adds on top.
        $this->assertEquals('400.0000', $cash->opening_base_debit);
        $this->assertEquals('100.0000', $cash->period_base_debit);
        $this->assertEquals('500.0000', $cash->closing_base_debit);
    }

    public function test_historical_projection_normalization_invariants(): void
    {
        // Post across two periods so carry-forward chains exist.
        PostingService::postManual($this->lines('400'), ['actor' => $this->admin]);
        $currentPeriod = AccountingPeriod::where('status', 'open')->whereDate('start_date', '<=', now())->whereDate('end_date', '>=', now())->firstOrFail();
        $maxEnd = AccountingPeriod::where('organization_id', $currentPeriod->organization_id)->max('end_date');
        $later = AccountingPeriod::create([
            'organization_id' => $currentPeriod->organization_id, 'name' => 'FY-NORM',
            'start_date' => Carbon::parse($maxEnd)->addDay(),
            'end_date' => Carbon::parse($maxEnd)->addYear(), 'status' => 'open',
        ]);
        PostingService::postManual($this->lines('100'), [
            'actor' => $this->admin, 'entry_date' => $later->start_date->toDateString(),
        ]);

        // Invariant 1: closing = opening + period movement on EVERY row (backfilled or live).
        $violations = DB::select(<<<'SQL'
            SELECT id FROM gl_account_balances
            WHERE closing_base_debit  <> opening_base_debit + period_base_debit
               OR closing_base_credit <> opening_base_credit + period_base_credit
        SQL);
        $this->assertCount(0, $violations, 'closing != opening + movement');

        // Invariant 2: for keys spanning consecutive periods, the later row's
        // opening equals the nearest earlier row's closing.
        $chainViolations = DB::select(<<<'SQL'
            SELECT later.id FROM gl_account_balances later
            JOIN accounting_periods lap ON lap.id = later.period_id
            WHERE EXISTS (
                SELECT 1 FROM gl_account_balances earlier
                JOIN accounting_periods eap ON eap.id = earlier.period_id
                WHERE earlier.organization_id = later.organization_id
                  AND earlier.account_id = later.account_id
                  AND earlier.currency = later.currency
                  AND earlier.branch_id IS NOT DISTINCT FROM later.branch_id
                  AND eap.start_date < lap.start_date
            )
            AND (
                SELECT e.closing_base_debit FROM gl_account_balances e
                JOIN accounting_periods ep ON ep.id = e.period_id
                WHERE e.organization_id = later.organization_id AND e.account_id = later.account_id
                  AND e.currency = later.currency AND e.branch_id IS NOT DISTINCT FROM later.branch_id
                  AND ep.start_date < lap.start_date
                ORDER BY ep.start_date DESC LIMIT 1
            ) IS DISTINCT FROM later.opening_base_debit
        SQL);
        $this->assertCount(0, $chainViolations, 'carry-forward chain broken');

        // Invariant 3: no projection row exists for unposted (draft) journals —
        // every row's movement is backed by posted/reversed lines.
        $orphans = DB::select(<<<'SQL'
            SELECT gab.id FROM gl_account_balances gab
            WHERE (gab.period_debit <> 0 OR gab.period_credit <> 0)
            AND NOT EXISTS (
                SELECT 1 FROM journal_lines jl
                JOIN journal_entries je ON je.id = jl.journal_entry_id
                WHERE je.period_id = gab.period_id AND jl.account_id = gab.account_id
                  AND je.status IN ('posted', 'reversed')
            )
        SQL);
        $this->assertCount(0, $orphans, 'projection movement without posted lines');
    }

    public function test_projection_matches_journal_lines_invariant(): void
    {
        PostingService::postManual($this->lines('777.25'), ['actor' => $this->admin]);

        $lines = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.status', 'posted')
            ->where('journal_lines.account_id', GlAccount::byCode('1010')->id)
            ->selectRaw('COALESCE(SUM(debit),0) as d')->first();

        $cash = $this->balanceFor(GlAccount::byCode('1010')->id);
        $this->assertEquals(0, bccomp((string) $lines->d, (string) $cash->period_debit, 4));
    }
}
