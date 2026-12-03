<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Collection;
use App\Models\Customer;
use App\Models\FxRate;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\Loan;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\ReversalRequest;
use App\Models\SavingsAccount;
use App\Models\SavingsTransaction;
use App\Models\User;
use App\Services\LoanScheduleGenerator;
use App\Services\PostingService;
use App\Services\ProcessCollectionService;
use App\Support\OrganizationContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class JournalPostingTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $manager;

    protected User $staff;

    protected Branch $branch;

    protected Customer $customer;

    protected SavingsAccount $savingsAccount;

    protected Loan $loan;

    protected ProcessCollectionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(ProcessCollectionService::class);

        $this->branch = Branch::create([
            'code' => 'BR-GL', 'name' => 'GL Branch', 'address' => 'A', 'phone' => '1', 'status' => 'active',
        ]);
        $this->admin = User::create([
            'name' => 'Admin', 'phone' => '01711000001', 'password' => bcrypt('x'),
            'branch_id' => $this->branch->id, 'role' => 'admin', 'status' => 'active',
        ]);
        $this->manager = User::create([
            'name' => 'Manager', 'phone' => '01711000002', 'password' => bcrypt('x'),
            'branch_id' => $this->branch->id, 'role' => 'manager', 'status' => 'active',
        ]);
        $this->staff = User::create([
            'name' => 'Staff', 'phone' => '01711000003', 'password' => bcrypt('x'),
            'branch_id' => $this->branch->id, 'role' => 'staff', 'status' => 'active',
        ]);
        $organization = Organization::where('is_legacy', true)->firstOrFail();
        $membership = OrganizationMembership::create([
            'organization_id' => $organization->id,
            'user_id' => $this->staff->id,
            'branch_id' => $this->branch->id,
            'application_role' => 'staff',
            'status' => 'active',
        ]);
        app(OrganizationContext::class)->set($organization, $membership);
        $this->customer = Customer::create([
            'customer_code' => 'CUS-GL-01', 'name' => 'Borrower', 'phone' => '01711999999',
            'nid' => '1234567890123', 'address' => 'Village',
            'branch_id' => $this->branch->id, 'staff_id' => $this->staff->id, 'status' => 'active',
        ]);
        $this->savingsAccount = SavingsAccount::create([
            'customer_id' => $this->customer->id, 'branch_id' => $this->branch->id,
            'account_number' => 'SAV-GL-01', 'cached_balance' => '5000.00',
            'monthly_contribution' => '800.00', 'status' => 'active',
        ]);

        // Loan already disbursed: principal 50,000 + charge 5,000 = 55,000 payable.
        $this->loan = Loan::create([
            'loan_number' => 'LN-GL-01', 'customer_id' => $this->customer->id,
            'branch_id' => $this->branch->id, 'staff_id' => $this->staff->id,
            'principal_amount' => '50000.00', 'service_charge_amount' => '5000.00',
            'total_payable_amount' => '55000.00', 'installment_amount' => '1100.00',
            'number_of_installments' => 50, 'frequency' => 'weekly',
            'start_date' => Carbon::now('Asia/Dhaka')->format('Y-m-d'),
            'end_date' => Carbon::now('Asia/Dhaka')->addWeeks(50)->format('Y-m-d'),
            'disbursed_at' => Carbon::now('Asia/Dhaka'),
            'cached_outstanding' => '55000.00', 'cached_total_paid' => '0.00',
            'cached_charge_recognized' => '0.00',
            'status' => 'active', 'created_by' => $this->admin->id,
        ]);
        LoanScheduleGenerator::generate($this->loan);
    }

    private function makeCollection(array $overrides = []): Collection
    {
        return $this->service->execute(array_merge([
            'customer_id' => $this->customer->id,
            'loan_id' => $this->loan->id,
            'installment_id' => $this->loan->installments()->first()->id,
            'loan_amount' => '1100.00',
            'savings_amount' => '200.00',
            'payment_method' => 'cash',
            'idempotency_key' => 'GL-'.uniqid(),
        ], $overrides), $this->staff);
    }

    public function test_collection_posts_balanced_journals_per_event(): void
    {
        $collection = $this->makeCollection();

        $journals = JournalEntry::where('source_type', Collection::class)
            ->where('source_id', $collection->id)->with('lines')->get();

        $this->assertEquals(
            [PostingService::EVENT_LOAN_REPAYMENT, PostingService::EVENT_SAVINGS_DEPOSIT, PostingService::EVENT_SERVICE_CHARGE_RECOGNITION],
            $journals->pluck('event')->sort()->values()->all()
        );

        foreach ($journals as $je) {
            $this->assertEquals('posted', $je->status);
            $this->assertEquals('SLSH', $je->currency);
            $this->assertEquals('1.00000000', (string) $je->fx_rate);
            $this->assertEquals(
                (string) $je->lines->sum('debit'),
                (string) $je->lines->sum('credit')
            );
        }

        // Repayment leg credits Loans Receivable 1100.
        $repayment = $journals->firstWhere('event', PostingService::EVENT_LOAN_REPAYMENT);
        $creditLine = $repayment->lines->firstWhere('credit', '>', 0);
        $this->assertEquals('1100', GlAccount::find($creditLine->account_id)->code);

        // Recognition: 1100 * (5000/55000) = 100 charge portion.
        $recognition = $journals->firstWhere('event', PostingService::EVENT_SERVICE_CHARGE_RECOGNITION);
        $this->assertEquals('100.00', number_format((float) $recognition->lines->sum('debit'), 2, '.', ''));
        $this->loan->refresh();
        $this->assertEquals('100.00', (string) $this->loan->cached_charge_recognized);
    }

    public function test_post_event_is_idempotent_per_source_and_event(): void
    {
        $collection = $this->makeCollection();
        $count = JournalEntry::count();

        $again = PostingService::postEvent(
            PostingService::EVENT_LOAN_REPAYMENT, Collection::class, $collection->id, '1100.00',
            ['payment_type' => 'cash', 'branch_id' => $this->branch->id, 'actor' => $this->staff]
        );

        $this->assertEquals(JournalEntry::count(), $count);
        $this->assertEquals(PostingService::EVENT_LOAN_REPAYMENT, $again->event);
    }

    public function test_loan_creation_posts_disbursement_and_charge_journals(): void
    {
        $customer2 = Customer::create([
            'customer_code' => 'CUS-GL-02', 'name' => 'Second', 'phone' => '01711888888',
            'nid' => '9876543210987', 'address' => 'Village',
            'branch_id' => $this->branch->id, 'staff_id' => $this->staff->id, 'status' => 'active',
        ]);

        $this->actingAs($this->admin)->postJson('/api/v1/loans', [
            'customer_id' => $customer2->id,
            'principal_amount' => 20000,
            'service_charge_pct' => 10,
        ])->assertStatus(201);

        $loan = Loan::where('customer_id', $customer2->id)->first();
        $events = JournalEntry::where('source_type', Loan::class)->where('source_id', $loan->id)
            ->pluck('event')->sort()->values()->all();

        $this->assertEquals(
            [PostingService::EVENT_LOAN_DISBURSEMENT, PostingService::EVENT_SERVICE_CHARGE_AT_DISBURSEMENT],
            $events
        );
    }

    public function test_savings_deposit_and_withdrawal_post_journals(): void
    {
        $this->actingAs($this->staff)->postJson("/api/v1/savings/{$this->savingsAccount->id}/deposit", ['amount' => 500])->assertOk();
        $this->actingAs($this->staff)->postJson("/api/v1/savings/{$this->savingsAccount->id}/withdraw", ['amount' => 300])->assertOk();

        $journals = JournalEntry::where('source_type', SavingsTransaction::class)->pluck('event')->sort()->values()->all();
        $this->assertEquals([PostingService::EVENT_SAVINGS_DEPOSIT, PostingService::EVENT_SAVINGS_WITHDRAWAL], $journals);
    }

    public function test_unbalanced_manual_journal_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PostingService::postManual([
            ['account_id' => GlAccount::byCode('1010')->id, 'debit' => '100', 'credit' => '0'],
            ['account_id' => GlAccount::byCode('1100')->id, 'debit' => '0', 'credit' => '50'],
        ], ['actor' => $this->admin]);
    }

    public function test_missing_mapping_and_non_postable_account_are_rejected(): void
    {
        try {
            PostingService::postEvent('nonexistent_event', 'x', 1, '10', []);
            $this->fail('expected exception');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('No GL account mapping', $e->getMessage());
        }

        try {
            PostingService::postManual([
                ['account_id' => GlAccount::byCode('1000')->id, 'debit' => '10', 'credit' => '0'], // header, not postable
                ['account_id' => GlAccount::byCode('2010')->id, 'debit' => '0', 'credit' => '10'],
            ], ['actor' => $this->admin]);
            $this->fail('expected exception');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('not postable', $e->getMessage());
        }
    }

    public function test_fx_snapshot_stored_and_base_amounts_computed(): void
    {
        // No USD rate -> rejected.
        try {
            PostingService::postManual([
                ['account_id' => GlAccount::byCode('1010')->id, 'debit' => '100', 'credit' => '0'],
                ['account_id' => GlAccount::byCode('1100')->id, 'debit' => '0', 'credit' => '100'],
            ], ['currency' => 'USD', 'actor' => $this->admin]);
            $this->fail('expected exception');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('No FX rate', $e->getMessage());
        }

        FxRate::create([
            'from_ccy' => 'USD', 'to_ccy' => 'SLSH', 'rate' => '570', 'rate_date' => Carbon::now()->format('Y-m-d'),
        ]);

        $je = PostingService::postManual([
            ['account_id' => GlAccount::byCode('1010')->id, 'debit' => '100', 'credit' => '0'],
            ['account_id' => GlAccount::byCode('1100')->id, 'debit' => '0', 'credit' => '100'],
        ], ['currency' => 'USD', 'actor' => $this->admin]);

        $this->assertEquals('USD', $je->currency);
        $this->assertEquals('570.00000000', (string) $je->fx_rate);
        $this->assertEquals('57000.00', number_format((float) $je->lines()->sum('base_debit'), 2, '.', ''));

        // Line-level provenance: currency and rate frozen on every line.
        foreach ($je->lines as $line) {
            $this->assertEquals('USD', $line->currency);
            $this->assertEquals('570.00000000', (string) $line->fx_rate);
        }
    }

    public function test_fx_conversion_preserves_4dp_precision_and_rounds_half_up(): void
    {
        FxRate::create([
            'from_ccy' => 'USD', 'to_ccy' => 'SLSH', 'rate' => '573.45678901', 'rate_date' => Carbon::now()->format('Y-m-d'),
        ]);

        $je = PostingService::postManual([
            ['account_id' => GlAccount::byCode('1010')->id, 'debit' => '33.33', 'credit' => '0'],
            ['account_id' => GlAccount::byCode('1100')->id, 'debit' => '0', 'credit' => '33.33'],
        ], ['currency' => 'USD', 'actor' => $this->admin]);

        // 33.33 x 573.45678901 = 19113.31477770... -> half-up at 4dp = 19113.3148 (lost at 2dp).
        $line = $je->lines()->where('debit', '>', 0)->first();
        $this->assertEquals('19113.3148', (string) $line->base_debit);

        $raw = \DB::table('journal_lines')->where('id', $line->id)->first();
        $this->assertEquals('33.3300', $raw->debit);
        $this->assertEquals('19113.3148', $raw->base_debit);

        // Journal stays balanced in functional currency within the 0.005 tolerance.
        $sums = \DB::table('journal_lines')->where('journal_entry_id', $je->id)
            ->selectRaw('COALESCE(SUM(base_debit),0) as bd, COALESCE(SUM(base_credit),0) as bc')->first();
        $this->assertEquals(0, bccomp((string) $sums->bd, (string) $sums->bc, 4));
    }

    public function test_no_open_period_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No open accounting period');
        PostingService::postManual([
            ['account_id' => GlAccount::byCode('1010')->id, 'debit' => '10', 'credit' => '0'],
            ['account_id' => GlAccount::byCode('1100')->id, 'debit' => '0', 'credit' => '10'],
        ], ['entry_date' => '2030-06-15', 'actor' => $this->admin]);
    }

    public function test_collection_reversal_maker_checker_and_balance_restore(): void
    {
        $collection = $this->makeCollection();
        $installment = $this->loan->installments()->first();

        // Staff requests reversal.
        $this->actingAs($this->staff)->postJson("/api/v1/collections/{$collection->id}/reverse", [
            'reason' => 'Entered against wrong member',
        ])->assertStatus(201);
        $req = ReversalRequest::firstOrFail();
        $this->assertEquals('pending', $req->status);

        // Duplicate pending request rejected.
        $this->actingAs($this->staff)->postJson("/api/v1/collections/{$collection->id}/reverse", [
            'reason' => 'again',
        ])->assertStatus(422);

        // Staff cannot review; requester cannot self-approve (make manager the requester path too).
        $this->actingAs($this->staff)->postJson("/api/v1/reversal-requests/{$req->id}/approve")->assertStatus(403);

        // Manager (different user) approves.
        $this->actingAs($this->manager)->postJson("/api/v1/reversal-requests/{$req->id}/approve")->assertOk();

        $collection->refresh();
        $this->assertEquals('reversed', $collection->status);
        $this->loan->refresh();
        $this->assertEquals('55000.00', (string) $this->loan->cached_outstanding);
        $this->assertEquals('0.00', (string) $this->loan->cached_total_paid);
        $this->assertEquals('0.00', (string) $this->loan->cached_charge_recognized);
        $this->savingsAccount->refresh();
        $this->assertEquals('5000.00', (string) $this->savingsAccount->cached_balance);

        $installment->refresh();
        $this->assertEquals('pending', $installment->status);
        $this->assertEquals('0.00', $installment->paid_amount);

        // Original journals reversed with mirrors.
        $journals = JournalEntry::where('source_type', Collection::class)->where('source_id', $collection->id)->get();
        foreach ($journals as $je) {
            $this->assertEquals('reversed', $je->status);
            $mirror = JournalEntry::where('source_type', 'journal_reversal')->where('source_id', $je->id)->first();
            $this->assertNotNull($mirror);
            $this->assertEquals('posted', $mirror->status);
            $this->assertEquals(
                (string) $mirror->lines->sum('debit'),
                (string) $mirror->lines->sum('credit')
            );
        }

        // Reversal request itself cannot be approved twice.
        $this->actingAs($this->admin)->postJson("/api/v1/reversal-requests/{$req->id}/approve")->assertStatus(422);
    }

    public function test_requester_cannot_self_approve(): void
    {
        $collection = $this->makeCollection();
        $this->actingAs($this->manager)->postJson("/api/v1/collections/{$collection->id}/reverse", [
            'reason' => 'Mistake',
        ])->assertStatus(201);

        $req = ReversalRequest::firstOrFail();
        $this->actingAs($this->manager)->postJson("/api/v1/reversal-requests/{$req->id}/approve")
            ->assertStatus(403)
            ->assertJson(['code' => 'MAKER_EQUALS_CHECKER']);

        $this->actingAs($this->admin)->postJson("/api/v1/reversal-requests/{$req->id}/approve")->assertOk();
        $this->assertEquals('reversed', $collection->refresh()->status);
    }

    public function test_reversal_blocked_when_savings_already_withdrawn(): void
    {
        $collection = $this->makeCollection(['loan_amount' => '0.00', 'savings_amount' => '4500.00', 'loan_id' => null, 'installment_id' => null]);

        // Withdraw nearly everything, then attempt reversal.
        $this->actingAs($this->staff)->postJson("/api/v1/savings/{$this->savingsAccount->id}/withdraw", ['amount' => 9000])->assertOk();

        $this->actingAs($this->staff)->postJson("/api/v1/collections/{$collection->id}/reverse", ['reason' => 'x'])->assertStatus(201);
        $req = ReversalRequest::firstOrFail();

        $this->actingAs($this->admin)->postJson("/api/v1/reversal-requests/{$req->id}/approve")
            ->assertStatus(422);

        $this->assertEquals('completed', $collection->refresh()->status);
        $this->assertEquals('pending', $req->refresh()->status);
    }

    public function test_trial_balance_is_zero_sum(): void
    {
        $this->makeCollection();
        $this->actingAs($this->staff)->postJson("/api/v1/savings/{$this->savingsAccount->id}/deposit", ['amount' => 500])->assertOk();

        $response = $this->actingAs($this->admin)->getJson('/api/v1/reports/trial-balance');
        $response->assertOk();
        $totals = $response->json('data.totals');
        $this->assertEquals($totals['debit'], $totals['credit']);
        $this->assertGreaterThan(0, (float) $totals['debit']);
    }
}
