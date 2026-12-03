<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Collection;
use App\Models\Customer;
use App\Models\Loan;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\SavingsAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $branchA;

    protected Branch $branchB;

    protected User $admin;

    protected User $manager;

    protected User $staffA;

    protected User $staffB;

    protected User $customerUser;

    protected Customer $customerA;

    protected Customer $customerB;

    protected SavingsAccount $savingsA;

    protected SavingsAccount $savingsB;

    protected Loan $loanA;

    protected Loan $loanB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchA = Branch::create(['code' => 'BR-A', 'name' => 'Branch A', 'address' => 'Addr A', 'phone' => '01', 'status' => 'active']);
        $this->branchB = Branch::create(['code' => 'BR-B', 'name' => 'Branch B', 'address' => 'Addr B', 'phone' => '02', 'status' => 'active']);

        $mkUser = fn (string $role, ?int $branchId, string $phone, string $name) => User::create([
            'name' => $name, 'email' => null, 'phone' => $phone, 'password' => bcrypt('password'),
            'branch_id' => $branchId, 'role' => $role, 'status' => 'active',
        ]);

        $this->admin = $mkUser('admin', $this->branchA->id, '0111', 'Admin');
        $this->manager = $mkUser('manager', $this->branchB->id, '0122', 'Manager B');
        $this->staffA = $mkUser('staff', $this->branchA->id, '0133', 'Staff A');
        $this->staffB = $mkUser('staff', $this->branchB->id, '0144', 'Staff B');
        $this->customerUser = $mkUser('customer', null, '0155', 'Member One');
        $organization = Organization::where('is_legacy', true)->firstOrFail();
        foreach ([
            [$this->admin, 'owner', $this->branchA->id],
            [$this->manager, 'manager', $this->branchB->id],
            [$this->staffA, 'staff', $this->branchA->id],
            [$this->staffB, 'staff', $this->branchB->id],
            [$this->customerUser, 'customer', null],
        ] as [$user, $applicationRole, $branchId]) {
            OrganizationMembership::create([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'application_role' => $applicationRole,
                'branch_id' => $branchId,
                'status' => 'active',
            ]);
        }

        $this->customerA = Customer::create([
            'customer_code' => 'CUS-A1', 'name' => 'Member One', 'phone' => '0155', 'nid' => 'NID-A1',
            'address' => 'Addr', 'branch_id' => $this->branchA->id, 'staff_id' => $this->staffA->id,
            'user_id' => $this->customerUser->id, 'status' => 'active',
        ]);

        $this->customerB = Customer::create([
            'customer_code' => 'CUS-B1', 'name' => 'Member Two', 'phone' => '0166', 'nid' => 'NID-B1',
            'address' => 'Addr', 'branch_id' => $this->branchB->id, 'staff_id' => $this->staffB->id,
            'status' => 'active',
        ]);

        $mkSavings = fn (Customer $c, string $code) => SavingsAccount::create([
            'customer_id' => $c->id, 'branch_id' => $c->branch_id, 'account_number' => $code,
            'cached_balance' => 1000.00, 'status' => 'active',
        ]);

        $this->savingsA = $mkSavings($this->customerA, 'SAV-A1');
        $this->savingsB = $mkSavings($this->customerB, 'SAV-B1');

        $mkLoan = fn (Customer $c, User $staff, string $num) => Loan::create([
            'loan_number' => $num, 'customer_id' => $c->id, 'branch_id' => $c->branch_id,
            'staff_id' => $staff->id, 'principal_amount' => 10000, 'service_charge_amount' => 1000,
            'total_payable_amount' => 11000, 'installment_amount' => 220, 'number_of_installments' => 50,
            'frequency' => 'weekly', 'start_date' => '2026-01-01', 'end_date' => '2026-12-01',
            'cached_outstanding' => 11000, 'cached_total_paid' => 0, 'status' => 'active',
        ]);

        $this->customerC = Customer::create([
            'customer_code' => 'CUS-C1', 'name' => 'Member Three', 'phone' => '0177', 'nid' => 'NID-C1',
            'address' => 'Addr', 'branch_id' => $this->branchB->id, 'staff_id' => $this->staffB->id,
            'status' => 'active',
        ]);

        $this->loanA = $mkLoan($this->customerA, $this->staffA, 'LN-TEST-A');
        $this->loanB = $mkLoan($this->customerB, $this->staffB, 'LN-TEST-B');

        $this->collectionA = Collection::create([
            'receipt_number' => 'COL-TEST-A1', 'customer_id' => $this->customerA->id,
            'branch_id' => $this->branchA->id, 'staff_id' => $this->staffA->id,
            'total_amount' => 100.00, 'payment_method' => 'cash',
            'collection_date' => '2026-01-02', 'status' => 'completed',
        ]);
    }

    // ---------- customer role: all writes forbidden ----------

    public function test_customer_role_cannot_perform_any_write_operations(): void
    {
        $u = $this->customerUser;

        $this->actingAs($u)->postJson('/api/v1/loans', ['customer_id' => $this->customerA->id, 'principal_amount' => 5000])->assertForbidden();
        $this->actingAs($u)->postJson('/api/v1/collections', ['customer_id' => $this->customerA->id, 'savings_amount' => 100])->assertForbidden();
        $this->actingAs($u)->postJson("/api/v1/savings/{$this->savingsA->id}/deposit", ['amount' => 100])->assertForbidden();
        $this->actingAs($u)->postJson("/api/v1/savings/{$this->savingsA->id}/withdraw", ['amount' => 100])->assertForbidden();
        $this->actingAs($u)->postJson('/api/v1/customers', [])->assertForbidden();
        $this->actingAs($u)->putJson("/api/v1/customers/{$this->customerA->id}", ['name' => 'X'])->assertForbidden();
        $this->actingAs($u)->postJson('/api/v1/branches', [])->assertForbidden();
        $this->actingAs($u)->postJson('/api/v1/staff', [])->assertForbidden();
        $this->actingAs($u)->putJson('/api/v1/settings', ['name' => 'X'])->assertForbidden();
    }

    public function test_customer_role_cannot_see_org_wide_data(): void
    {
        $u = $this->customerUser;

        $this->actingAs($u)->getJson('/api/v1/dashboard/summary')->assertForbidden();
        $this->actingAs($u)->getJson('/api/v1/reports/loan-portfolio')->assertForbidden();
        $this->actingAs($u)->getJson('/api/v1/installments/due')->assertForbidden();
        $this->actingAs($u)->getJson('/api/v1/staff')->assertForbidden();
        $this->actingAs($u)->getJson('/api/v1/branches')->assertForbidden();
    }

    // ---------- customer role: reads scoped to own records ----------

    public function test_customer_reads_only_own_records(): void
    {
        $u = $this->customerUser;

        // Index lists contain only own records
        $loans = $this->actingAs($u)->getJson('/api/v1/loans')->assertOk()->json('data');
        $this->assertCount(1, $loans);

        $customers = $this->actingAs($u)->getJson('/api/v1/customers')->assertOk()->json('data');
        $this->assertCount(1, $customers);

        $savings = $this->actingAs($u)->getJson('/api/v1/savings')->assertOk()->json('data');
        $this->assertCount(1, $savings);

        // Own record detail allowed
        $this->actingAs($u)->getJson("/api/v1/loans/{$this->loanA->id}")->assertOk();
        $this->actingAs($u)->getJson("/api/v1/loans/{$this->loanA->id}/schedule")->assertOk();
        $this->actingAs($u)->getJson("/api/v1/customers/{$this->customerA->id}")->assertOk();
        $this->actingAs($u)->getJson("/api/v1/savings/{$this->savingsA->id}")->assertOk();

        // Other member's records denied
        $this->actingAs($u)->getJson("/api/v1/loans/{$this->loanB->id}")->assertForbidden();
        $this->actingAs($u)->getJson("/api/v1/customers/{$this->customerB->id}")->assertForbidden();
        $this->actingAs($u)->getJson("/api/v1/savings/{$this->savingsB->id}")->assertForbidden();
    }

    // ---------- staff: branch isolation ----------

    public function test_staff_cannot_touch_other_branch(): void
    {
        $u = $this->staffB;

        $this->actingAs($u)->postJson('/api/v1/loans', ['customer_id' => $this->customerA->id, 'principal_amount' => 5000])->assertForbidden();
        $this->actingAs($u)->postJson('/api/v1/collections', ['customer_id' => $this->customerA->id, 'savings_amount' => 100])->assertForbidden();
        $this->actingAs($u)->postJson("/api/v1/savings/{$this->savingsA->id}/deposit", ['amount' => 100])->assertForbidden();
        $this->actingAs($u)->getJson("/api/v1/customers/{$this->customerA->id}")->assertForbidden();
        $this->actingAs($u)->getJson("/api/v1/loans/{$this->loanA->id}")->assertForbidden();
        $this->actingAs($u)->getJson("/api/v1/collections/{$this->collectionA->id}/receipt")->assertForbidden();

        // Index lists exclude other-branch rows (branch B holds customers B and C)
        $loans = $this->actingAs($u)->getJson('/api/v1/loans')->assertOk()->json('data');
        $this->assertCount(1, $loans);

        $customers = $this->actingAs($u)->getJson('/api/v1/customers')->assertOk()->json('data');
        $this->assertCount(2, $customers);
        $this->assertNotContains($this->customerA->id, array_column($customers, 'id'));
    }

    public function test_staff_can_operate_within_own_branch(): void
    {
        $u = $this->staffA;

        $this->actingAs($u)->getJson("/api/v1/customers/{$this->customerA->id}")->assertOk();
        $this->actingAs($u)->getJson("/api/v1/loans/{$this->loanA->id}")->assertOk();
        $this->actingAs($u)->getJson("/api/v1/savings/{$this->savingsA->id}")->assertOk();
        $this->actingAs($u)->getJson('/api/v1/dashboard/summary')->assertOk();
    }

    // ---------- role gating: manager vs admin ----------

    public function test_manager_cannot_manage_admin_resources(): void
    {
        $this->actingAs($this->manager)->postJson('/api/v1/branches', [
            'code' => 'BR-C', 'name' => 'C', 'address' => 'X', 'phone' => '03',
        ])->assertForbidden();

        $this->actingAs($this->manager)->putJson('/api/v1/settings', ['name' => 'X'])->assertForbidden();
    }

    public function test_manager_cannot_escalate_to_admin(): void
    {
        $this->actingAs($this->manager)->postJson('/api/v1/staff', [
            'name' => 'New Admin', 'phone' => '0199', 'password' => 'secret123', 'role' => 'admin',
        ])->assertForbidden();
    }

    public function test_manager_manages_own_branch_staff(): void
    {
        $this->actingAs($this->manager)->putJson("/api/v1/staff/{$this->staffB->id}", [
            'name' => 'Staff B Renamed',
        ])->assertOk();

        // Cross-branch staff update denied
        $this->actingAs($this->manager)->putJson("/api/v1/staff/{$this->staffA->id}", [
            'name' => 'Hijack',
        ])->assertForbidden();
    }

    // ---------- audit coverage ----------

    public function test_writes_produce_audit_log_rows(): void
    {
        // loan creation must be audited (was missing before Phase 0)
        $this->actingAs($this->staffA)->postJson('/api/v1/loans', [
            'customer_id' => $this->customerC->id, // staffA is branch A, customerC is branch B -> forbidden
            'principal_amount' => 5000,
        ])->assertForbidden();

        $this->assertDatabaseCount('audit_logs', 0); // failed request writes nothing

        $this->actingAs($this->admin)->postJson('/api/v1/loans', [
            'customer_id' => $this->customerC->id,
            'principal_amount' => 5000,
        ])->assertCreated();

        $this->assertDatabaseHas('audit_logs', ['action' => 'loan.created']);

        $this->actingAs($this->admin)->putJson("/api/v1/customers/{$this->customerA->id}", [
            'name' => 'Renamed',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', ['action' => 'customer.updated']);
    }

    // ---------- sequences ----------

    public function test_loan_numbers_are_unique_under_sequence_service(): void
    {
        $this->actingAs($this->admin)->postJson('/api/v1/loans', [
            'customer_id' => $this->customerC->id, 'principal_amount' => 5000,
        ])->assertCreated();

        $first = Loan::orderBy('id', 'desc')->value('loan_number');
        $this->assertNotEquals('LN-TEST-B', $first);
        $this->assertDatabaseCount('loans', 3);
    }
}
