<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerRegistration;
use App\Models\Disbursement;
use App\Models\FinancingContract;
use App\Models\Loan;
use App\Models\SavingsAccount;
use App\Models\User;
use App\Services\LoanScheduleGenerator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NgoApiFeatureTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $staff;

    protected Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'code' => 'BR-DHAKA',
            'name' => 'Dhaka Main Branch',
            'address' => 'Dhanmondi, Dhaka',
            'phone' => '01711000000',
            'status' => 'active',
        ]);

        $this->admin = User::create([
            'name' => 'Nurul Islam',
            'email' => 'admin@asha.org',
            'phone' => '01711000001',
            'password' => bcrypt('password123'),
            'branch_id' => $this->branch->id,
            'role' => 'admin',
            'staff_code' => 'STF-001',
            'status' => 'active',
        ]);

        $this->staff = User::create([
            'name' => 'Kamal Hossain',
            'email' => 'kamal@asha.org',
            'phone' => '01711000002',
            'password' => bcrypt('password123'),
            'branch_id' => $this->branch->id,
            'role' => 'staff',
            'staff_code' => 'STF-002',
            'status' => 'active',
        ]);
    }

    public function test_user_can_login_and_receive_token(): void
    {
        $response = $this->postJson('/api/v1/auth/login', [
            'phone' => '01711000001',
            'password' => 'password123',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'token',
                    'user' => ['id', 'name', 'phone', 'role', 'branchId'],
                ],
            ]);
    }

    public function test_legacy_customer_create_route_requires_the_kyc_registration_workflow(): void
    {
        $response = $this->actingAs($this->admin)->postJson('/api/v1/customers', [
            'name' => 'Amina Khatun',
            'name_bn' => 'Amina Khatun',
            'phone' => '01799887766',
            'nid' => '19951234567890123',
            'address' => 'Rayerbazar, Dhaka',
            'branch_id' => $this->branch->id,
            'staff_id' => $this->staff->id,
        ]);

        $response->assertStatus(422)->assertJson(['code' => 'KYC_REGISTRATION_REQUIRED']);
        $this->assertDatabaseMissing('customers', ['phone' => '01799887766']);
    }

    public function test_kyc_draft_is_encrypted_and_verified_submission_creates_no_savings_account(): void
    {
        Storage::fake('local');
        $payload = [
            'personal' => ['fullName' => 'Hodan Ahmed', 'phone' => '+252634123456', 'somaliName' => 'Hodan'],
            'address' => ['country' => 'Somalia / Somaliland', 'region' => 'Maroodi Jeex', 'district' => 'Hargeisa'],
            'identity' => ['type' => 'none', 'number' => '', 'alternativeMethod' => 'Community reference'],
            'financial' => [
                'customerType' => 'individual',
                'employmentStatus' => 'self-employed',
                'occupation' => 'Shop owner',
                'purpose' => 'Inventory / Stock',
                'product' => 'Murabaha',
            ],
            'guarantors' => [[
                'fullName' => 'Fadumo Ali',
                'relationship' => 'Sister',
                'phone' => '+252634123457',
                'consent' => true,
            ]],
            'consent' => ['accurate' => true, 'dataProcessing' => true],
            'branchId' => (string) $this->branch->id,
            'staffId' => (string) $this->staff->id,
        ];

        $draft = $this->actingAs($this->staff)->postJson('/api/v1/customer-registrations', ['payload' => $payload])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->json('data');

        $storedPayload = DB::table('customer_registrations')->where('id', $draft['id'])->value('payload');
        $this->assertStringNotContainsString('Hodan Ahmed', $storedPayload);

        $front = UploadedFile::fake()->image('front.png');
        $this->actingAs($this->staff)->post("/api/v1/customer-registrations/{$draft['id']}/documents", [
            'key' => 'identityFront',
            'file' => $front,
        ])->assertOk()->assertJsonMissingPath('data.path');
        $registration = CustomerRegistration::findOrFail($draft['id']);
        $documentPath = $registration->documents['identityFront']['path'];
        $encryptedDocument = Storage::disk('local')->get($documentPath);
        $this->assertNotSame(file_get_contents($front->getRealPath()), $encryptedDocument);
        $this->assertSame(file_get_contents($front->getRealPath()), Crypt::decryptString($encryptedDocument));
        $guarantor = $registration->guarantors()->firstOrFail();
        $this->assertSame('pending_verification', $guarantor->status);

        $this->actingAs($this->staff)->postJson("/api/v1/customer-registrations/{$draft['id']}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_verification');
        $this->assertDatabaseMissing('customers', ['phone' => '+252634123456']);

        $this->actingAs($this->admin)->postJson(
            "/api/v1/customer-registrations/{$draft['id']}/guarantors/{$guarantor->id}/review",
            ['status' => 'verified']
        )->assertOk()->assertJsonPath('data.status', 'verified');

        $this->actingAs($this->admin)->postJson("/api/v1/customer-registrations/{$draft['id']}/review", [
            'status' => 'verified',
        ])->assertOk()->assertJsonPath('data.status', 'verified');

        $customer = Customer::where('phone', '+252634123456')->firstOrFail();
        $this->assertSame('verified', $customer->kyc_status);
        $this->assertNull($customer->nid);
        $this->assertNull($customer->savingsAccount);
        $this->actingAs($this->admin)->getJson("/api/v1/customer-registrations/{$draft['id']}/documents/identityFront")->assertOk();
    }

    public function test_loan_disbursement_creates_50_week_schedule(): void
    {
        $customer = Customer::create([
            'customer_code' => 'CUS-2001',
            'name' => 'Borrower 1',
            'phone' => '01788776655',
            'nid' => '1990123456789',
            'address' => 'Dhaka',
            'branch_id' => $this->branch->id,
            'staff_id' => $this->staff->id,
            'status' => 'active',
        ]);

        SavingsAccount::create([
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'account_number' => 'SAV-2001',
            'cached_balance' => '0.00',
            'monthly_contribution' => '800.00',
            'status' => 'active',
        ]);

        $response = $this->actingAs($this->admin)->postJson('/api/v1/loans', [
            'customer_id' => $customer->id,
            'principal_amount' => 50000,
            'service_charge_pct' => 10,
            'duration_weeks' => 50,
            'start_date' => Carbon::now('Asia/Dhaka')->format('Y-m-d'),
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'data' => [
                    'principal' => '50000.00',
                    'serviceCharge' => '5000.00',
                    'totalPayable' => '55000.00',
                    'outstanding' => '55000.00',
                    'durationWeeks' => 50,
                ],
            ]);

        $loan = Loan::where('customer_id', $customer->id)->first();
        $this->assertEquals(50, $loan->installments()->count());
    }

    public function test_full_combined_collection_api_flow(): void
    {
        $customer = Customer::create([
            'customer_code' => 'CUS-3001',
            'name' => 'Rahima Begum',
            'phone' => '01712345678',
            'nid' => '1987123456789',
            'address' => 'Dhaka',
            'branch_id' => $this->branch->id,
            'staff_id' => $this->staff->id,
            'status' => 'active',
        ]);

        $savingsAccount = SavingsAccount::create([
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'account_number' => 'SAV-3001',
            'cached_balance' => '1000.00',
            'monthly_contribution' => '800.00',
            'status' => 'active',
        ]);

        $loan = Loan::create([
            'loan_number' => 'LN-2026-3001',
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'staff_id' => $this->staff->id,
            'principal_amount' => '50000.00',
            'service_charge_amount' => '5000.00',
            'total_payable_amount' => '55000.00',
            'installment_amount' => '1100.00',
            'number_of_installments' => 50,
            'frequency' => 'weekly',
            'start_date' => Carbon::now('Asia/Dhaka')->format('Y-m-d'),
            'end_date' => Carbon::now('Asia/Dhaka')->addWeeks(50)->format('Y-m-d'),
            'disbursed_at' => Carbon::now('Asia/Dhaka'),
            'cached_outstanding' => '55000.00',
            'cached_total_paid' => '0.00',
            'status' => 'active',
            'created_by' => $this->admin->id,
        ]);

        $installments = LoanScheduleGenerator::generate($loan);
        $firstInstallment = $installments[0];

        // Process collection via API
        $response = $this->actingAs($this->staff)->postJson('/api/v1/collections', [
            'customer_id' => $customer->id,
            'loan_id' => $loan->id,
            'installment_id' => $firstInstallment->id,
            'loan_amount' => '1100.00',
            'savings_amount' => '200.00',
            'payment_method' => 'cash',
            'idempotency_key' => 'HTTP-TEST-RECEIPT-01',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'loanAmount' => '1100.00',
                    'savingsAmount' => '200.00',
                    'totalAmount' => '1300.00',
                    'loanBalanceBefore' => '55000.00',
                    'loanBalanceAfter' => '53900.00',
                    'savingsBalanceBefore' => '1000.00',
                    'savingsBalanceAfter' => '1200.00',
                ],
            ]);

        $collectionId = $response->json('data.id');

        // Test Receipt View API
        $receiptResponse = $this->actingAs($this->staff)->getJson("/api/v1/collections/{$collectionId}/receipt");
        $receiptResponse->assertStatus(200)
            ->assertJsonStructure([
                'success',
                'data' => [
                    'organization' => ['name', 'registrationNo', 'helpline'],
                    'receipt' => ['receiptNo', 'customerName', 'totalAmount', 'loanBalanceAfter', 'savingsBalanceAfter'],
                ],
            ]);
    }

    public function test_reports_api_endpoints(): void
    {
        $response = $this->actingAs($this->admin)->getJson('/api/v1/reports/daily-collection');
        $response->assertStatus(200)->assertJsonStructure(['success', 'data' => ['records', 'summary']]);

        $response2 = $this->actingAs($this->admin)->getJson('/api/v1/reports/loan-portfolio');
        $response2->assertStatus(200)->assertJsonStructure(['success', 'data' => ['records', 'summary']]);

        $response3 = $this->actingAs($this->admin)->getJson('/api/v1/reports/savings');
        $response3->assertStatus(200)->assertJsonStructure(['success', 'data' => ['records', 'summary']]);

        $response4 = $this->actingAs($this->admin)->getJson('/api/v1/reports/branch-audit');
        $response4->assertStatus(200)->assertJsonStructure(['success', 'data']);
    }

    public function test_loan_disbursement_emits_contract_and_disbursement_records(): void
    {
        $customer = Customer::create([
            'customer_code' => 'CUS-2002',
            'name' => 'Borrower 2',
            'phone' => '01788776656',
            'nid' => '1990123456790',
            'address' => 'Dhaka',
            'branch_id' => $this->branch->id,
            'staff_id' => $this->staff->id,
            'status' => 'active',
        ]);

        SavingsAccount::create([
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'account_number' => 'SAV-2002',
            'cached_balance' => '0.00',
            'monthly_contribution' => '800.00',
            'status' => 'active',
        ]);

        $this->actingAs($this->admin)->postJson('/api/v1/loans', [
            'customer_id' => $customer->id,
            'principal_amount' => 30000,
            'service_charge_pct' => 10,
            'duration_weeks' => 50,
            'start_date' => Carbon::now('Asia/Dhaka')->format('Y-m-d'),
        ])->assertStatus(201);

        $loan = Loan::where('customer_id', $customer->id)->firstOrFail();
        $this->assertSame('conventional_loan', $loan->product);

        $contract = FinancingContract::where('loan_id', $loan->id)->firstOrFail();
        $this->assertSame('conventional_loan', $contract->product);
        $this->assertSame('active', $contract->status);
        $this->assertSame('30000.00', (string) $contract->principal_amount);

        $disbursement = Disbursement::where('financing_contract_id', $contract->id)->firstOrFail();
        $this->assertSame('completed', $disbursement->status);
        $this->assertSame('30000.00', (string) $disbursement->amount);
        $this->assertSame('loan-'.$loan->id, $disbursement->idempotency_key);
    }

    public function test_mark_overdue_command_flags_past_due_installments_and_loan(): void
    {
        $customer = Customer::create([
            'customer_code' => 'CUS-2003',
            'name' => 'Borrower 3',
            'phone' => '01788776657',
            'nid' => '1990123456791',
            'address' => 'Dhaka',
            'branch_id' => $this->branch->id,
            'staff_id' => $this->staff->id,
            'status' => 'active',
        ]);

        $loan = Loan::create([
            'loan_number' => 'LN-TEST-OD-1',
            'customer_id' => $customer->id,
            'branch_id' => $this->branch->id,
            'staff_id' => $this->staff->id,
            'principal_amount' => '10000.00',
            'service_charge_amount' => '1000.00',
            'total_payable_amount' => '11000.00',
            'installment_amount' => '220.00',
            'number_of_installments' => 50,
            'frequency' => 'weekly',
            'start_date' => Carbon::now('Asia/Dhaka')->subWeeks(60)->toDateString(),
            'end_date' => Carbon::now('Asia/Dhaka')->subWeeks(10)->toDateString(),
            'disbursed_at' => Carbon::now('Asia/Dhaka')->subWeeks(60),
            'cached_outstanding' => '11000.00',
            'cached_total_paid' => '0.00',
            'status' => 'active',
            'created_by' => $this->admin->id,
        ]);

        LoanScheduleGenerator::generate($loan);
        $this->assertGreaterThan(0, $loan->installments()->where('due_date', '<', Carbon::now('Asia/Dhaka')->toDateString())->count());

        $this->artisan('loans:mark-overdue')->assertSuccessful();

        $this->assertSame('overdue', $loan->fresh()->status);
        $this->assertGreaterThan(0, $loan->installments()->where('status', 'overdue')->count());
        $this->assertSame(0, $loan->installments()->whereIn('status', ['pending', 'partial'])->where('due_date', '<', Carbon::now('Asia/Dhaka')->toDateString())->count());
    }
}
