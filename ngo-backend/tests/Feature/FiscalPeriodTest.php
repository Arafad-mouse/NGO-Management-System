<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\Branch;
use App\Models\GlAccount;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Services\FiscalPeriodService;
use App\Services\PostingService;
use App\Support\OrganizationContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class FiscalPeriodTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $branch = Branch::create([
            'code' => 'BR-FP', 'name' => 'Period Branch', 'address' => 'A', 'phone' => '1', 'status' => 'active',
        ]);
        $this->admin = User::create([
            'name' => 'Admin', 'phone' => '01711000031', 'password' => bcrypt('x'),
            'branch_id' => $branch->id, 'role' => 'admin', 'status' => 'active',
        ]);
        $organization = Organization::where('is_legacy', true)->firstOrFail();
        app(OrganizationContext::class)->set($organization, OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $this->admin->id,
            'branch_id' => $branch->id,
            'application_role' => 'admin',
            'status' => 'active',
        ]));
    }

    private function currentPeriod(): AccountingPeriod
    {
        return AccountingPeriod::where('status', 'open')
            ->whereDate('start_date', '<=', now())
            ->whereDate('end_date', '>=', now())
            ->firstOrFail();
    }

    public function test_clean_period_closes_and_reports_ready(): void
    {
        $period = $this->currentPeriod();

        $this->assertSame([], FiscalPeriodService::closeReadiness($period));

        $closed = FiscalPeriodService::close($period, $this->admin);
        $this->assertEquals('closed', $closed->status);
        $this->assertNotNull($closed->closed_at);
    }

    public function test_unposted_journals_block_closing(): void
    {
        $period = $this->currentPeriod();

        $draft = PostingService::createDraft([
            ['account_id' => GlAccount::byCode('1010')->id, 'debit' => '50', 'credit' => '0'],
            ['account_id' => GlAccount::byCode('4010')->id, 'debit' => '0', 'credit' => '50'],
        ], ['actor' => $this->admin]);

        $blockers = FiscalPeriodService::closeReadiness($period);
        $this->assertNotEmpty($blockers);
        $this->assertEquals('unposted_journals', $blockers[0]['blocker']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('close blocked');
        FiscalPeriodService::close($period, $this->admin);
    }

    public function test_posting_into_closed_period_is_rejected(): void
    {
        $period = $this->currentPeriod();
        FiscalPeriodService::close($period, $this->admin);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No open accounting period');
        PostingService::postManual([
            ['account_id' => GlAccount::byCode('1010')->id, 'debit' => '10', 'credit' => '0'],
            ['account_id' => GlAccount::byCode('4010')->id, 'debit' => '0', 'credit' => '10'],
        ], ['actor' => $this->admin]);
    }

    public function test_reopen_requires_closed_status_and_restores_posting(): void
    {
        $period = $this->currentPeriod();
        FiscalPeriodService::close($period, $this->admin);
        $reopened = FiscalPeriodService::reopen($period, $this->admin, 'Correction required');

        $this->assertEquals('open', $reopened->status);

        $je = PostingService::postManual([
            ['account_id' => GlAccount::byCode('1010')->id, 'debit' => '10', 'credit' => '0'],
            ['account_id' => GlAccount::byCode('4010')->id, 'debit' => '0', 'credit' => '10'],
        ], ['actor' => $this->admin]);
        $this->assertEquals('posted', $je->status);
    }

    public function test_locked_period_can_never_reopen(): void
    {
        $period = $this->currentPeriod();
        FiscalPeriodService::close($period, $this->admin);
        $locked = FiscalPeriodService::lock($period, $this->admin);
        $this->assertEquals('locked', $locked->status);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Locked periods cannot be reopened');
        FiscalPeriodService::reopen($period, $this->admin, 'attempt');
    }

    public function test_open_period_cannot_be_locked_directly(): void
    {
        $period = $this->currentPeriod();

        $this->expectException(InvalidArgumentException::class);
        FiscalPeriodService::lock($period, $this->admin);
    }

    public function test_overlapping_periods_are_rejected_on_postgres(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Exclusion constraint requires PostgreSQL.');
        }
        $period = $this->currentPeriod();

        $this->expectException(QueryException::class);
        DB::statement(
            "INSERT INTO accounting_periods (organization_id, name, start_date, end_date, status, created_at, updated_at)
             VALUES (?, 'OVERLAP', ?, ?, 'open', now(), now())",
            [$period->organization_id, $period->start_date->copy()->addMonth()->toDateString(), $period->end_date->toDateString()]
        );
    }
}
