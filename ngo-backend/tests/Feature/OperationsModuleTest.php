<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Disbursement;
use App\Models\FinancingApplication;
use App\Models\FinancingContract;
use App\Models\JournalEntry;
use App\Models\Loan;
use App\Models\MurabahaProcurement;
use App\Models\RecoveryActivity;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationsModuleTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $branch;

    protected User $admin;

    protected User $manager;

    protected User $staff;

    protected User $otherStaff;

    protected Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create(['code' => 'BR-OPS', 'name' => 'Ops Branch', 'address' => 'A', 'phone' => '1', 'status' => 'active']);
        $mk = fn (string $role, string $phone) => User::create([
            'name' => ucfirst($role), 'phone' => $phone, 'password' => bcrypt('x'),
            'branch_id' => $this->branch->id, 'role' => $role, 'status' => 'active',
        ]);
        $this->admin = $mk('admin', '01700000001');
        $this->manager = $mk('manager', '01700000002');
        $this->staff = $mk('staff', '01700000003');
        $this->otherStaff = User::create([
            'name' => 'Other', 'phone' => '01700000004', 'password' => bcrypt('x'),
            'branch_id' => $this->branch->id, 'role' => 'staff', 'status' => 'active',
        ]);

        $this->customer = Customer::create([
            'customer_code' => 'CUS-OPS-1', 'name' => 'Ops Customer', 'phone' => '01700000009',
            'nid' => 'NID-OPS', 'address' => 'Addr', 'branch_id' => $this->branch->id,
            'staff_id' => $this->staff->id, 'kyc_status' => 'verified', 'status' => 'active',
        ]);
    }

    private function approvedApplication(array $overrides = []): FinancingApplication
    {
        return FinancingApplication::create(array_merge([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'reference' => 'FA-'.uniqid(),
            'product' => 'murabaha',
            'customer_type' => 'individual',
            'requested_amount' => 100000,
            'currency_code' => 'BDT',
            'product_payload' => ['estimated_purchase_cost' => 100000],
            'status' => 'approved',
            'created_by' => $this->staff->id,
            'decided_by' => $this->manager->id,
            'decided_at' => now(),
        ], $overrides));
    }

    private function requestPayload(FinancingApplication $app, array $overrides = []): array
    {
        return array_merge([
            'financing_application_id' => $app->id,
            'principal_amount' => 100000,
            'profit_amount' => 10000,
            'total_payable_amount' => 110000,
            'number_of_installments' => 10,
            'frequency' => 'weekly',
            'start_date' => '2026-12-01',
            'payment_channel' => 'cash',
        ], $overrides);
    }

    /**
     * Walk a purchased murabaha contract through ownership verification and
     * sale execution — the genuine lifecycle's final steps.
     */
    private function completeMurabahaSale(FinancingContract $contract): void
    {
        MurabahaProcurement::where('financing_contract_id', $contract->id)
            ->update([
                'ownership_evidence' => ['title' => ['path' => 'sandbox/title.pdf']],
                'possession_evidence' => ['delivery' => ['path' => 'sandbox/delivery.pdf']],
            ]);
        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$contract->id}/murabaha/verify-ownership")->assertOk();
        $this->actingAs($this->admin)->postJson("/api/v1/contracts/{$contract->id}/murabaha/execute-sale")->assertOk();
    }

    public function test_disbursement_lifecycle_creates_loan_schedule_and_gl(): void
    {
        $app = $this->approvedApplication();

        $response = $this->actingAs($this->staff)->postJson('/api/v1/disbursements', $this->requestPayload($app));
        $response->assertCreated()->assertJsonPath('data.status', 'pending_verification');
        $disbursementId = $response->json('data.id');

        $contract = FinancingContract::where('financing_application_id', $app->id)->firstOrFail();
        $this->assertSame('pending_disbursement', $contract->status);
        $this->assertSame('murabaha', $contract->product);

        // Staff cannot authorize at all (checker role required).
        $this->actingAs($this->staff)->postJson("/api/v1/disbursements/{$disbursementId}/authorize")
            ->assertForbidden();

        // A manager who requested cannot authorize their own request.
        $selfId = $this->actingAs($this->manager)->postJson('/api/v1/disbursements', $this->requestPayload(
            $this->approvedApplication(['reference' => 'FA-SELF-1'])
        ))->assertCreated()->json('data.id');
        $this->actingAs($this->manager)->postJson("/api/v1/disbursements/{$selfId}/authorize")
            ->assertStatus(422);

        // Checker authorizes, then executes.
        $this->actingAs($this->manager)->postJson("/api/v1/disbursements/{$disbursementId}/authorize")
            ->assertOk()->assertJsonPath('data.status', 'authorized');

        $this->actingAs($this->manager)->postJson("/api/v1/disbursements/{$disbursementId}/execute")
            ->assertOk()->assertJsonPath('data.status', 'completed');

        // Genuine murabaha: execution settles the supplier — the receivable
        // only exists after ownership verification and sale execution.
        $contract->refresh();
        $this->assertSame('purchased', $contract->status);
        $this->assertNull($contract->loan_id);

        $this->completeMurabahaSale($contract);

        $contract->refresh();
        $this->assertSame('active', $contract->status);
        $this->assertNotNull($contract->loan_id);

        $loan = Loan::findOrFail($contract->loan_id);
        $this->assertSame('active', $loan->status);
        $this->assertSame('murabaha', $loan->product);
        $this->assertSame($contract->id, $loan->financing_contract_id);
        $this->assertSame(10, $loan->installments()->count());
        $this->assertSame('110000.00', (string) $loan->cached_outstanding);

        $this->assertTrue(
            JournalEntry::where('event', 'murabaha_sale_cost')->where('source_id', $loan->id)->exists()
        );

        // Duplicate request for the same application is rejected.
        $this->actingAs($this->staff)->postJson('/api/v1/disbursements', $this->requestPayload($app))
            ->assertStatus(422);
    }

    public function test_disbursement_request_rejects_cross_branch_actor(): void
    {
        $otherBranch = Branch::create(['code' => 'BR-OPS2', 'name' => 'Other Branch', 'address' => 'B', 'phone' => '2', 'status' => 'active']);
        $outsideStaff = User::create([
            'name' => 'Outsider', 'phone' => '01700000011', 'password' => bcrypt('x'),
            'branch_id' => $otherBranch->id, 'role' => 'staff', 'status' => 'active',
        ]);

        $app = $this->approvedApplication();

        $this->actingAs($outsideStaff)->postJson('/api/v1/disbursements', $this->requestPayload($app))
            ->assertStatus(422);
        $this->assertSame(0, FinancingContract::count());
        $this->assertSame(0, Disbursement::count());
    }

    public function test_disbursement_rejects_unapproved_application(): void
    {
        $app = $this->approvedApplication(['status' => 'under_review']);

        $this->actingAs($this->staff)->postJson('/api/v1/disbursements', $this->requestPayload($app))
            ->assertStatus(422);
    }

    public function test_disbursement_rejects_mismatched_totals(): void
    {
        $app = $this->approvedApplication();

        $this->actingAs($this->staff)->postJson('/api/v1/disbursements', $this->requestPayload($app, [
            'total_payable_amount' => 999999,
        ]))->assertStatus(422);
    }

    public function test_completed_disbursement_cannot_execute_twice(): void
    {
        $app = $this->approvedApplication();
        $id = $this->actingAs($this->staff)->postJson('/api/v1/disbursements', $this->requestPayload($app))->json('data.id');
        $this->actingAs($this->manager)->postJson("/api/v1/disbursements/{$id}/authorize");
        $this->actingAs($this->manager)->postJson("/api/v1/disbursements/{$id}/execute")->assertOk();

        // Replay returns the completed record without duplicating anything.
        $this->actingAs($this->manager)->postJson("/api/v1/disbursements/{$id}/execute")->assertOk();

        $contract = FinancingContract::where('financing_application_id', $app->id)->firstOrFail();
        $this->completeMurabahaSale($contract);
        $this->assertSame(1, Loan::whereNotNull('financing_contract_id')->count());
    }

    public function test_ijara_contract_generates_rental_schedule_without_loan(): void
    {
        $app = $this->approvedApplication([
            'product' => 'ijara',
            'product_payload' => [
                'estimated_acquisition_cost' => 120000,
                'lease_duration_months' => 12,
                'rental_frequency' => 'monthly',
            ],
        ]);

        $id = $this->actingAs($this->staff)->postJson('/api/v1/disbursements', $this->requestPayload($app, [
            'principal_amount' => 120000,
            'profit_amount' => 12000,
            'total_payable_amount' => 132000,
            'number_of_installments' => null,
            'frequency' => null,
        ]))->assertCreated()->json('data.id');

        $this->actingAs($this->manager)->postJson("/api/v1/disbursements/{$id}/authorize")->assertOk();
        $this->actingAs($this->manager)->postJson("/api/v1/disbursements/{$id}/execute")->assertOk();

        $contract = FinancingContract::where('financing_application_id', $app->id)->firstOrFail();
        $this->assertSame('active', $contract->status);
        $this->assertNull($contract->loan_id);
        $this->assertCount(12, $contract->contract_terms['schedule']);
        $this->assertSame('11000.00', $contract->contract_terms['schedule'][0]['amount']);
    }

    public function test_arrears_aging_and_recovery_activities(): void
    {
        $app = $this->approvedApplication();
        $id = $this->actingAs($this->staff)->postJson('/api/v1/disbursements', $this->requestPayload($app))->json('data.id');
        $this->actingAs($this->manager)->postJson("/api/v1/disbursements/{$id}/authorize");
        $this->actingAs($this->manager)->postJson("/api/v1/disbursements/{$id}/execute");

        $this->completeMurabahaSale(FinancingContract::where('financing_application_id', $app->id)->firstOrFail());

        $loan = Loan::whereNotNull('financing_contract_id')->firstOrFail();
        $installment = $loan->installments()->orderBy('installment_number')->firstOrFail();
        $installment->update(['due_date' => Carbon::now('Asia/Dhaka')->subDays(45)->toDateString()]);

        $arrears = $this->actingAs($this->staff)->getJson('/api/v1/arrears')->assertOk()->json('data');
        $this->assertNotEmpty($arrears);
        $row = collect($arrears)->firstWhere('installmentId', $installment->id);
        $this->assertSame('31-60', $row['agingBucket']);
        $this->assertSame(45, $row['daysOverdue']);

        $summary = $this->actingAs($this->staff)->getJson('/api/v1/arrears/summary')->assertOk()->json('data');
        $this->assertSame(1, $summary['overdueInstallments']);
        $this->assertSame('31-60', collect($summary['aging'])->keys()->first(fn ($k) => $summary['aging'][$k]['count'] === 1));

        $this->actingAs($this->staff)->postJson("/api/v1/loans/{$loan->id}/recovery-activities", [
            'type' => 'promise_to_pay',
            'notes' => 'Customer promised to pay Friday',
            'promised_amount' => 11000,
            'promised_date' => Carbon::now('Asia/Dhaka')->addDays(3)->toDateString(),
            'follow_up_at' => Carbon::now('Asia/Dhaka')->addDays(3)->toDateString(),
        ])->assertCreated();

        $activities = $this->actingAs($this->staff)->getJson("/api/v1/loans/{$loan->id}/recovery-activities")->assertOk()->json('data');
        $this->assertCount(1, $activities);
        $this->assertSame('promise_to_pay', $activities[0]['type']);
        $this->assertSame(1, RecoveryActivity::count());
    }

    public function test_schedules_endpoint_lists_contract_installments(): void
    {
        $app = $this->approvedApplication();
        $id = $this->actingAs($this->staff)->postJson('/api/v1/disbursements', $this->requestPayload($app))->json('data.id');
        $this->actingAs($this->manager)->postJson("/api/v1/disbursements/{$id}/authorize");
        $this->actingAs($this->manager)->postJson("/api/v1/disbursements/{$id}/execute");

        $this->completeMurabahaSale(FinancingContract::where('financing_application_id', $app->id)->firstOrFail());

        $data = $this->actingAs($this->staff)->getJson('/api/v1/schedules?product=murabaha')->assertOk()->json('data');
        $this->assertCount(10, $data);
        $this->assertSame('murabaha', $data[0]['product']);
        $this->assertNotNull($data[0]['contractReference']);

        $summary = $this->actingAs($this->staff)->getJson('/api/v1/schedules/summary')->assertOk()->json('data');
        $this->assertSame(10, $summary['totalInstallments']);
    }

    public function test_customer_cannot_access_operations_endpoints(): void
    {
        $customerUser = User::create([
            'name' => 'Member', 'phone' => '01700000010', 'password' => bcrypt('x'),
            'branch_id' => null, 'role' => 'customer', 'status' => 'active',
        ]);
        $this->customer->update(['user_id' => $customerUser->id]);

        $this->actingAs($customerUser)->getJson('/api/v1/disbursements')->assertForbidden();
        $this->actingAs($customerUser)->getJson('/api/v1/arrears')->assertForbidden();
        $this->actingAs($customerUser)->getJson('/api/v1/schedules')->assertForbidden();
    }
}
