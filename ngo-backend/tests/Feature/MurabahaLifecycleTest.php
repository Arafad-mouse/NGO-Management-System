<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CollateralAsset;
use App\Models\CollateralPledge;
use App\Models\CollateralValuation;
use App\Models\Customer;
use App\Models\FinancingApplication;
use App\Models\FinancingApplicationCollateral;
use App\Models\FinancingApplicationGuarantor;
use App\Models\FinancingContract;
use App\Models\Guarantee;
use App\Models\Guarantor;
use App\Models\GuarantorAssessment;
use App\Models\JournalEntry;
use App\Models\MurabahaProcurement;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * End-to-end genuine Murabaha lifecycle: application -> security -> supplier
 * settlement -> ownership verification -> sale execution -> receivable + GL.
 */
class MurabahaLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organization = Organization::where('is_legacy', true)->firstOrFail();
        $this->organization->update(['primary_currency' => 'USD', 'supported_currencies' => ['USD']]);
        $this->branch = Branch::create([
            'code' => 'MLC-BR', 'name' => 'Lifecycle branch', 'address' => 'Main', 'phone' => '100', 'status' => 'active',
        ]);
    }

    public function test_aisha_complete_murabaha_journey_with_guarantor(): void
    {
        $this->configureProduct(['requires_guarantor' => true]);
        $aisha = $this->customer('Aisha', 'individual');

        // 1. approved application — $2,000 cost, $240 profit, $2,240 fixed selling price
        $application = $this->approvedApplication($aisha, 2000, 'Hargeisa Motors');

        // 2. disbursement request creates the contract shell and procurement record
        $maker = $this->orgUser();
        $disbursementId = $this->requestDisbursement($maker, $application, 2000, 240);
        $contract = FinancingContract::where('financing_application_id', $application->id)->firstOrFail();
        $procurement = MurabahaProcurement::where('financing_contract_id', $contract->id)->firstOrFail();
        $this->assertSame('pending', $procurement->status);
        $this->assertSame('Hargeisa Motors', $procurement->supplier_name);

        // 3. authorization blocked without security
        $checker = $this->orgUser();
        $this->actingAs($checker)->postJson("/api/v1/disbursements/{$disbursementId}/authorize")->assertStatus(422);

        // 4. guarantor chain: verified guarantor + accepted link + signed agreement
        $this->guarantorChain($application, $contract, $aisha);
        $this->actingAs($checker)->postJson("/api/v1/disbursements/{$disbursementId}/authorize")->assertOk();

        // 5. execution settles the SUPPLIER — no receivable exists yet
        $this->actingAs($checker)->postJson("/api/v1/disbursements/{$disbursementId}/execute")->assertOk();
        $procurement->refresh();
        $contract->refresh();
        $this->assertSame('purchased', $procurement->status);
        $this->assertSame('purchased', $contract->status);
        $this->assertNotNull($procurement->supplier_settled_at);
        $this->assertNull($contract->loan_id, 'no receivable may exist before the sale');
        $this->assertGlPosting('murabaha_asset_purchase', '2000.0000');

        // 6. sale blocked before ownership verification
        $this->actingAs($checker)->postJson("/api/v1/contracts/{$contract->id}/murabaha/execute-sale")->assertStatus(422);

        // 7. evidence + verification — verifier must differ from purchase recorder
        $procurement->update([
            'ownership_evidence' => ['title_transfer' => ['path' => 'sandbox/title.pdf']],
            'possession_evidence' => ['delivery_note' => ['path' => 'sandbox/delivery.pdf']],
        ]);
        // the purchase recorder cannot verify their own purchase
        $this->actingAs($checker)->postJson("/api/v1/contracts/{$contract->id}/murabaha/verify-ownership")->assertStatus(422);
        $verifier = $this->orgUser();
        $this->actingAs($verifier)->postJson("/api/v1/contracts/{$contract->id}/murabaha/verify-ownership")->assertOk();
        $this->assertSame('ownership_verified', $contract->refresh()->status);

        // 8. sale execution creates the receivable with cent-exact schedule
        $this->actingAs($verifier)->postJson("/api/v1/contracts/{$contract->id}/murabaha/execute-sale")->assertOk();
        $contract->refresh();
        $this->assertSame('active', $contract->status);
        $this->assertNotNull($contract->loan_id);

        $loan = $contract->loan;
        $this->assertSame('2240.00', (string) $loan->total_payable_amount);
        $installments = $loan->installments()->orderBy('installment_number')->get();
        $this->assertCount(12, $installments);
        $sum = '0';
        foreach ($installments as $row) {
            $sum = bcadd($sum, (string) $row->expected_amount, 2);
        }
        $this->assertSame('2240.00', $sum, 'instalments must sum exactly to the fixed selling price');
        $this->assertSame('186.67', (string) $installments->first()->expected_amount);
        $this->assertSame('186.63', (string) $installments->last()->expected_amount);

        // 9. sale accounting: receivable 2240 total, inventory out at cost, profit deferred
        $this->assertGlPosting('murabaha_sale_cost', '2000.0000');
        $this->assertGlPosting('murabaha_sale_profit', '240.0000');

        // 10. the frozen price is immutable — a second execution is impossible
        $this->actingAs($verifier)->postJson("/api/v1/contracts/{$contract->id}/murabaha/execute-sale")->assertStatus(422);
    }

    public function test_hamda_complete_murabaha_journey_with_collateral(): void
    {
        $this->configureProduct(['requires_collateral' => true]);
        $hamda = $this->customer('Hamda', 'business');
        $application = $this->approvedApplication($hamda, 3000, 'Mogadishu Equipment Ltd');

        $maker = $this->orgUser();
        $disbursementId = $this->requestDisbursement($maker, $application, 3000, 360);
        $contract = FinancingContract::where('financing_application_id', $application->id)->firstOrFail();

        // blocked: verified asset but no pledge to this contract
        $asset = $this->collateralChain($application, $contract, $hamda, pledge: false);
        $this->actingAs($this->orgUser())->postJson("/api/v1/disbursements/{$disbursementId}/authorize")->assertStatus(422);

        // pledged now — passes
        $this->pledge($asset, $contract, $hamda);
        $checker = $this->orgUser();
        $this->actingAs($checker)->postJson("/api/v1/disbursements/{$disbursementId}/authorize")->assertOk();
        $this->actingAs($checker)->postJson("/api/v1/disbursements/{$disbursementId}/execute")->assertOk();

        // exclusive pledge: the same asset cannot secure a second contract
        $other = $this->approvedApplication($hamda, 1500, 'Other Supplier');
        $otherMaker = $this->orgUser();
        $this->requestDisbursement($otherMaker, $other, 1500, 180);
        $otherContract = FinancingContract::where('financing_application_id', $other->id)->firstOrFail();
        $response = $this->actingAs($this->orgUser())->postJson("/api/v1/collaterals/{$asset->id}/pledges", [
            'financing_contract_id' => $otherContract->id,
        ]);
        $response->assertStatus(409);

        // walk to sale
        $procurement = MurabahaProcurement::where('financing_contract_id', $contract->id)->firstOrFail();
        $procurement->update([
            'ownership_evidence' => ['invoice' => ['path' => 'sandbox/invoice.pdf']],
            'possession_evidence' => ['warehouse' => ['path' => 'sandbox/warehouse.pdf']],
        ]);
        $verifier = $this->orgUser();
        $this->actingAs($verifier)->postJson("/api/v1/contracts/{$contract->id}/murabaha/verify-ownership")->assertOk();
        $this->actingAs($verifier)->postJson("/api/v1/contracts/{$contract->id}/murabaha/execute-sale")->assertOk();

        $loan = $contract->refresh()->loan;
        $installments = $loan->installments;
        $sum = '0';
        foreach ($installments as $row) {
            $sum = bcadd($sum, (string) $row->expected_amount, 2);
        }
        $this->assertSame('3360.00', $sum);
        $this->assertSame('280.00', (string) $installments->first()->expected_amount);
    }

    public function test_sale_blocked_when_ownership_evidence_missing(): void
    {
        $this->configureProduct([]);
        $customer = $this->customer('NoEvidence', 'individual');
        $application = $this->approvedApplication($customer, 1000, 'Supplier');
        $maker = $this->orgUser();
        $disbursementId = $this->requestDisbursement($maker, $application, 1000, 120);
        $contract = FinancingContract::where('financing_application_id', $application->id)->firstOrFail();
        $checker = $this->orgUser();
        $this->actingAs($checker)->postJson("/api/v1/disbursements/{$disbursementId}/authorize")->assertOk();
        $this->actingAs($checker)->postJson("/api/v1/disbursements/{$disbursementId}/execute")->assertOk();

        // no evidence uploaded at all — verification itself must refuse
        $verifier = $this->orgUser();
        $this->actingAs($verifier)->postJson("/api/v1/contracts/{$contract->id}/murabaha/verify-ownership")->assertStatus(422);
        $this->actingAs($verifier)->postJson("/api/v1/contracts/{$contract->id}/murabaha/execute-sale")->assertStatus(422);
        $this->assertNull($contract->refresh()->loan_id);
    }

    public function test_murabaha_collection_posts_to_murabaha_accounts_and_reduces_receivable(): void
    {
        $this->configureProduct([]);
        $customer = $this->customer('Collector', 'individual');
        $application = $this->approvedApplication($customer, 2000, 'Supplier');
        $maker = $this->orgUser();
        $disbursementId = $this->requestDisbursement($maker, $application, 2000, 240);
        $contract = FinancingContract::where('financing_application_id', $application->id)->firstOrFail();
        $checker = $this->orgUser();
        $this->actingAs($checker)->postJson("/api/v1/disbursements/{$disbursementId}/authorize")->assertOk();
        $this->actingAs($checker)->postJson("/api/v1/disbursements/{$disbursementId}/execute")->assertOk();

        $procurement = MurabahaProcurement::where('financing_contract_id', $contract->id)->firstOrFail();
        $procurement->update([
            'ownership_evidence' => ['title' => ['path' => 'sandbox/t.pdf']],
            'possession_evidence' => ['delivery' => ['path' => 'sandbox/d.pdf']],
        ]);
        $verifier = $this->orgUser();
        $this->actingAs($verifier)->postJson("/api/v1/contracts/{$contract->id}/murabaha/verify-ownership")->assertOk();
        $this->actingAs($verifier)->postJson("/api/v1/contracts/{$contract->id}/murabaha/execute-sale")->assertOk();

        $loan = $contract->refresh()->loan;
        $installment = $loan->installments()->orderBy('installment_number')->firstOrFail();

        // collect the first instalment — 186.67
        $staff = $this->orgUser();
        $this->actingAs($staff)->postJson('/api/v1/collections', [
            'customer_id' => $customer->id,
            'loan_id' => $loan->id,
            'installment_id' => $installment->id,
            'loan_amount' => 186.67,
            'payment_method' => 'cash',
            'idempotency_key' => 'test-coll-1',
        ])->assertOk();

        // receivable reduced, and the events are murabaha-specific — never the
        // conventional loan/ledger accounts
        $this->assertSame('2053.33', (string) $loan->fresh()->cached_outstanding);
        $this->assertNotNull(JournalEntry::where('event', 'murabaha_repayment')->first(), 'collection must post murabaha_repayment');
        $this->assertNotNull(JournalEntry::where('event', 'murabaha_profit_recognition')->first(), 'collection must recognize deferred murabaha profit');
        $this->assertNull(JournalEntry::where('event', 'loan_repayment')->first(), 'murabaha collections must not touch conventional loan accounts');

        // idempotency: a repeated callback posts nothing twice
        $journalCount = JournalEntry::count();
        $this->actingAs($staff)->postJson('/api/v1/collections', [
            'customer_id' => $customer->id,
            'loan_id' => $loan->id,
            'installment_id' => $installment->id,
            'loan_amount' => 186.67,
            'payment_method' => 'cash',
            'idempotency_key' => 'test-coll-1',
        ]);
        $this->assertSame($journalCount, JournalEntry::count());
    }

    // --- fixtures --------------------------------------------------------

    private function configureProduct(array $overrides): void
    {
        $settings = $this->organization->settings ?? [];
        data_set($settings, 'financing_products.products.murabaha', array_merge(['enabled' => true], $overrides));
        $this->organization->update(['settings' => $settings]);
    }

    private function orgUser(): User
    {
        $user = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        OrganizationMembership::create([
            'organization_id' => $this->organization->id,
            'user_id' => $user->id,
            'application_role' => 'admin',
            'status' => 'active',
        ]);

        return $user;
    }

    private function customer(string $name, string $type): Customer
    {
        $staff = User::factory()->create(['role' => 'staff', 'status' => 'active']);

        return Customer::create([
            'customer_code' => 'CUS-'.strtoupper(substr($name, 0, 4)).'-'.random_int(100, 999),
            'name' => $name, 'phone' => '+252634'.random_int(100000, 999999),
            'nid' => 'NID-'.$name.'-'.random_int(100, 999), 'address' => 'Hargeisa',
            'branch_id' => $this->branch->id, 'staff_id' => $staff->id,
            'status' => 'active', 'kyc_status' => 'verified', 'customer_type' => $type,
        ]);
    }

    private function approvedApplication(Customer $customer, int $cost, string $supplier): FinancingApplication
    {
        $creator = $this->orgUser();

        return FinancingApplication::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'reference' => 'FA-'.str_pad((string) random_int(1, 99999), 5, '0'),
            'product' => 'murabaha',
            'customer_type' => $customer->customer_type ?? 'individual',
            'requested_amount' => $cost,
            'currency_code' => 'USD',
            'status' => 'approved',
            'product_payload' => [
                'murabaha_category' => 'asset',
                'description' => 'Test asset',
                'supplier' => $supplier,
                'estimated_purchase_cost' => $cost,
                'intended_use' => 'Business use',
            ],
            'created_by' => $creator->id,
            'decided_by' => $creator->id,
            'decided_at' => now(),
        ]);
    }

    private function requestDisbursement(User $actor, FinancingApplication $application, int $cost, int $profit): int
    {
        $response = $this->actingAs($actor)->postJson('/api/v1/disbursements', [
            'financing_application_id' => $application->id,
            'principal_amount' => $cost,
            'profit_amount' => $profit,
            'total_payable_amount' => $cost + $profit,
            'number_of_installments' => 12,
            'frequency' => 'monthly',
            'start_date' => now()->addWeek()->format('Y-m-d'),
        ]);
        $response->assertCreated();

        return (int) $response->json('data.id');
    }

    private function guarantorChain(FinancingApplication $application, FinancingContract $contract, Customer $customer): void
    {
        $creator = $this->orgUser();
        $guarantor = Guarantor::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'reference' => 'GTR-'.random_int(10000, 99999),
            'full_name' => 'Aisha Guarantor',
            'phone' => '+252634'.random_int(100000, 999999),
            'status' => 'verified',
            'created_by' => $creator->id,
        ]);
        GuarantorAssessment::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'guarantor_id' => $guarantor->id,
            'version' => 1,
            'currency_code' => 'USD',
            'payload' => ['monthly_income' => 1500],
            'status' => 'verified',
            'submitted_by' => $creator->id,
        ]);
        FinancingApplicationGuarantor::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'financing_application_id' => $application->id,
            'guarantor_id' => $guarantor->id,
            'status' => 'accepted',
        ]);
        Guarantee::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'reference' => 'GUA-'.random_int(10000, 99999),
            'guarantor_id' => $guarantor->id,
            'customer_id' => $customer->id,
            'contract_type' => 'financing_contract',
            'contract_id' => $contract->reference,
            'relationship' => 'sibling',
            'proposed_amount' => 2240,
            'approved_amount' => 2240,
            'currency_code' => 'USD',
            'start_date' => now()->format('Y-m-d'),
            'expiry_date' => now()->addYear()->format('Y-m-d'),
            'status' => 'approved',
            'proposed_by' => $creator->id,
            'approved_by' => $creator->id,
            'proposed_at' => now(),
            'approved_at' => now(),
        ]);
    }

    private function collateralChain(FinancingApplication $application, FinancingContract $contract, Customer $customer, bool $pledge): CollateralAsset
    {
        $creator = $this->orgUser();
        $asset = CollateralAsset::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'customer_id' => $customer->id,
            'reference' => 'COL-'.random_int(10000, 99999),
            'category' => 'machinery',
            'name' => 'Workshop equipment',
            'currency_code' => 'USD',
            'estimated_value' => 4500,
            'assessed_value' => 4200,
            'status' => 'available',
            'lien_status' => 'none',
            'created_by' => $creator->id,
        ]);
        CollateralValuation::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'collateral_asset_id' => $asset->id,
            'version' => 1,
            'currency_code' => 'USD',
            'market_value' => 4200,
            'valuation_date' => now()->format('Y-m-d'),
            'status' => 'verified',
            'submitted_by' => $creator->id,
        ]);
        FinancingApplicationCollateral::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'financing_application_id' => $application->id,
            'collateral_asset_id' => $asset->id,
            'status' => 'accepted',
        ]);
        if ($pledge) {
            $this->pledge($asset, $contract, $customer);
        }

        return $asset;
    }

    private function pledge(CollateralAsset $asset, FinancingContract $contract, Customer $customer): void
    {
        CollateralPledge::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'collateral_asset_id' => $asset->id,
            'customer_id' => $customer->id,
            'contract_type' => 'financing_contract',
            'contract_id' => $contract->reference,
            'financing_amount' => $contract->total_payable_amount,
            'collateral_value' => $asset->assessed_value ?? $asset->estimated_value,
            'currency_code' => 'USD',
            'pledged_at' => now()->format('Y-m-d'),
            'status' => 'pledged',
            'pledged_by' => $this->orgUser()->id,
        ]);
        $asset->update(['status' => 'pledged']);
    }

    private function assertGlPosting(string $event, string $amount): void
    {
        $entry = JournalEntry::where('event', $event)->latest('id')->first();
        $this->assertNotNull($entry, "expected a posted journal for {$event}");
        $total = '0';
        foreach ($entry->lines->where('debit', '>', 0) as $line) {
            $total = bcadd($total, (string) $line->debit, 4);
        }
        $this->assertSame($amount, $total, "{$event} debit total mismatch");
    }
}
