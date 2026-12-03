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
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 2 release-gate proofs: server-side enforcement of per-product
 * guarantor/collateral requirements at disbursement authorization.
 */
class ReleaseSecurityGateTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Customer $customer;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organization = Organization::where('is_legacy', true)->firstOrFail();
        $this->organization->update(['primary_currency' => 'USD', 'supported_currencies' => ['USD']]);
        $this->branch = Branch::create([
            'code' => 'RSG-BR', 'name' => 'Gate branch', 'address' => 'Main', 'phone' => '100', 'status' => 'active',
        ]);
        $staff = User::factory()->create(['role' => 'staff', 'status' => 'active']);
        $this->customer = Customer::create([
            'customer_code' => 'CUS-RSG', 'name' => 'Gate Customer', 'phone' => '+252634000020',
            'nid' => 'RSG-NID', 'address' => 'Branch', 'branch_id' => $this->branch->id,
            'staff_id' => $staff->id, 'status' => 'active', 'kyc_status' => 'verified', 'customer_type' => 'individual',
        ]);
    }

    // --- guarantor cases -------------------------------------------------

    public function test_release_authorized_with_accepted_verified_guarantor(): void
    {
        $this->configureProduct(['requires_guarantor' => true]);
        $disbursementId = $this->releaseReadyDisbursement();
        $this->attachGuarantor(state: 'verified', assessment: 'verified', link: 'accepted');

        $this->actingAs($this->organizationUser())
            ->postJson("/api/v1/disbursements/{$disbursementId}/authorize")
            ->assertOk()
            ->assertJsonPath('data.status', 'authorized');
    }

    public function test_release_blocked_without_any_guarantor(): void
    {
        $this->configureProduct(['requires_guarantor' => true]);
        $disbursementId = $this->releaseReadyDisbursement();

        $this->actingAs($this->organizationUser())
            ->postJson("/api/v1/disbursements/{$disbursementId}/authorize")
            ->assertStatus(422);
    }

    public function test_release_blocked_with_pending_or_rejected_guarantor_link(): void
    {
        $this->configureProduct(['requires_guarantor' => true]);

        foreach (['pending_review', 'rejected'] as $linkStatus) {
            $disbursementId = $this->releaseReadyDisbursement();
            $this->attachGuarantor(state: 'verified', assessment: 'verified', link: $linkStatus);

            $this->actingAs($this->organizationUser())
                ->postJson("/api/v1/disbursements/{$disbursementId}/authorize")
                ->assertStatus(422);
        }
    }

    public function test_release_blocked_when_guarantor_unverified_or_assessment_missing(): void
    {
        $this->configureProduct(['requires_guarantor' => true]);

        // accepted link, but guarantor itself never verified
        $disbursementId = $this->releaseReadyDisbursement();
        $this->attachGuarantor(state: 'pending_verification', assessment: 'verified', link: 'accepted');
        $this->actingAs($this->organizationUser())
            ->postJson("/api/v1/disbursements/{$disbursementId}/authorize")->assertStatus(422);

        // verified guarantor, but no verified assessment
        $disbursementId = $this->releaseReadyDisbursement();
        $this->attachGuarantor(state: 'verified', assessment: 'pending_review', link: 'accepted');
        $this->actingAs($this->organizationUser())
            ->postJson("/api/v1/disbursements/{$disbursementId}/authorize")->assertStatus(422);
    }

    public function test_cross_organization_guarantor_never_satisfies_the_gate(): void
    {
        $this->configureProduct(['requires_guarantor' => true]);
        $disbursementId = $this->releaseReadyDisbursement();

        // fabricate a link row pointing at another organization's verified guarantor
        $otherOrg = Organization::factory()->create();
        $foreign = $this->makeGuarantor((int) $otherOrg->id, 'verified', 'verified');
        FinancingApplicationGuarantor::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'financing_application_id' => $this->lastApplicationId,
            'guarantor_id' => $foreign->id,
            'status' => 'accepted',
        ]);

        $this->actingAs($this->organizationUser())
            ->postJson("/api/v1/disbursements/{$disbursementId}/authorize")
            ->assertStatus(422);
    }

    // --- collateral cases ------------------------------------------------

    public function test_release_authorized_with_accepted_verified_collateral(): void
    {
        $this->configureProduct(['requires_collateral' => true]);
        $disbursementId = $this->releaseReadyDisbursement();
        $this->attachCollateral(assetStatus: 'available', valuation: 'verified', lien: 'none', link: 'accepted');

        $this->actingAs($this->organizationUser())
            ->postJson("/api/v1/disbursements/{$disbursementId}/authorize")
            ->assertOk();
    }

    public function test_release_blocked_without_collateral(): void
    {
        $this->configureProduct(['requires_collateral' => true]);
        $disbursementId = $this->releaseReadyDisbursement();

        $this->actingAs($this->organizationUser())
            ->postJson("/api/v1/disbursements/{$disbursementId}/authorize")
            ->assertStatus(422);
    }

    public function test_release_blocked_with_pending_rejected_or_unvalued_collateral(): void
    {
        $this->configureProduct(['requires_collateral' => true]);

        // pending link
        $id = $this->releaseReadyDisbursement();
        $this->attachCollateral('available', 'verified', 'none', 'pending_review');
        $this->actingAs($this->organizationUser())->postJson("/api/v1/disbursements/{$id}/authorize")->assertStatus(422);

        // unverified valuation
        $id = $this->releaseReadyDisbursement();
        $this->attachCollateral('available', 'pending_review', 'none', 'accepted');
        $this->actingAs($this->organizationUser())->postJson("/api/v1/disbursements/{$id}/authorize")->assertStatus(422);

        // asset not available (still draft)
        $id = $this->releaseReadyDisbursement();
        $this->attachCollateral('draft', 'verified', 'none', 'accepted');
        $this->actingAs($this->organizationUser())->postJson("/api/v1/disbursements/{$id}/authorize")->assertStatus(422);
    }

    public function test_release_blocked_with_unresolved_disclosed_lien_but_passes_when_discharged(): void
    {
        $this->configureProduct(['requires_collateral' => true]);

        $id = $this->releaseReadyDisbursement();
        $this->attachCollateral('available', 'verified', 'disclosed', 'accepted');
        $this->actingAs($this->organizationUser())->postJson("/api/v1/disbursements/{$id}/authorize")->assertStatus(422);

        $id = $this->releaseReadyDisbursement();
        $this->attachCollateral('available', 'verified', 'discharged', 'accepted');
        $this->actingAs($this->organizationUser())->postJson("/api/v1/disbursements/{$id}/authorize")->assertOk();
    }

    // --- authorization hygiene -------------------------------------------

    public function test_maker_cannot_authorize_own_release_even_with_valid_security(): void
    {
        $this->configureProduct(['requires_guarantor' => true]);
        $maker = $this->organizationUser();
        $disbursementId = $this->releaseReadyDisbursement(requestedBy: $maker);
        $this->attachGuarantor('verified', 'verified', 'accepted');

        $this->actingAs($maker)
            ->postJson("/api/v1/disbursements/{$disbursementId}/authorize")
            ->assertStatus(422);
    }

    public function test_execute_rechecks_security_after_authorization(): void
    {
        $this->configureProduct(['requires_guarantor' => true]);
        $disbursementId = $this->releaseReadyDisbursement();
        $link = $this->attachGuarantor('verified', 'verified', 'accepted');

        $this->actingAs($this->organizationUser())
            ->postJson("/api/v1/disbursements/{$disbursementId}/authorize")->assertOk();

        // guarantor backing is revoked between authorization and execution
        $link->update(['status' => 'rejected']);

        $this->actingAs($this->organizationUser())
            ->postJson("/api/v1/disbursements/{$disbursementId}/execute")
            ->assertStatus(422);
    }

    public function test_product_without_security_requirements_authorizes_without_security(): void
    {
        // control proof: the gate is configuration-driven, not a universal hardcoded rule
        $this->configureProduct([]);
        $disbursementId = $this->releaseReadyDisbursement();

        $this->actingAs($this->organizationUser())
            ->postJson("/api/v1/disbursements/{$disbursementId}/authorize")
            ->assertOk();
    }

    public function test_release_blocked_when_guarantee_agreement_unsigned_or_missing(): void
    {
        $this->configureProduct(['requires_guarantor' => true]);

        // verified guarantor + accepted link — but no signed agreement at all
        $id = $this->releaseReadyDisbursement();
        $this->attachGuarantor('verified', 'verified', 'accepted', withAgreement: false);
        $this->actingAs($this->organizationUser())->postJson("/api/v1/disbursements/{$id}/authorize")->assertStatus(422);

        // agreement exists but still pending approval (unsigned)
        $id = $this->releaseReadyDisbursement();
        $this->attachGuarantor('verified', 'verified', 'accepted', agreementStatus: 'pending_approval');
        $this->actingAs($this->organizationUser())->postJson("/api/v1/disbursements/{$id}/authorize")->assertStatus(422);
    }

    public function test_release_blocked_when_collateral_not_pledged_to_this_contract(): void
    {
        $this->configureProduct(['requires_collateral' => true]);

        // perfect asset — but never pledged: it secures nothing
        $id = $this->releaseReadyDisbursement();
        $this->attachCollateral('available', 'verified', 'none', 'accepted', withPledge: false);
        $this->actingAs($this->organizationUser())->postJson("/api/v1/disbursements/{$id}/authorize")->assertStatus(422);
    }

    // --- fixtures ----------------------------------------------------------

    private int $lastApplicationId = 0;

    private ?string $lastContractReference = null;

    private function configureProduct(array $overrides): void
    {
        $settings = $this->organization->settings ?? [];
        data_set($settings, 'financing_products.products.murabaha', array_merge(['enabled' => true], $overrides));
        $this->organization->update(['settings' => $settings]);
    }

    private function organizationUser(): User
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

    /** Drive the real path: approved application -> disbursement request. Returns disbursement id. */
    private function releaseReadyDisbursement(?User $requestedBy = null): int
    {
        $actor = $requestedBy ?? $this->organizationUser();
        $application = FinancingApplication::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'reference' => 'FA-'.str_pad((string) random_int(1, 99999), 5, '0'),
            'product' => 'murabaha',
            'customer_type' => 'individual',
            'requested_amount' => 2000,
            'currency_code' => 'USD',
            'status' => 'approved',
            'product_payload' => ['murabaha_category' => 'asset', 'supplier' => 'Test Supplier'],
            'created_by' => $actor->id,
            'decided_by' => $actor->id,
        ]);
        $this->lastApplicationId = $application->id;

        $response = $this->actingAs($actor)->postJson('/api/v1/disbursements', [
            'financing_application_id' => $application->id,
            'principal_amount' => 2000,
            'profit_amount' => 240,
            'total_payable_amount' => 2240,
            'number_of_installments' => 12,
            'frequency' => 'monthly',
            'start_date' => now()->addWeek()->format('Y-m-d'),
        ]);
        $response->assertCreated();
        $this->lastContractReference = FinancingContract::where('financing_application_id', $application->id)->value('reference');

        return (int) $response->json('data.id');
    }

    private function attachGuarantor(string $state, string $assessment, string $link, bool $withAgreement = true, string $agreementStatus = 'approved'): FinancingApplicationGuarantor
    {
        $guarantor = $this->makeGuarantor((int) $this->organization->id, $state, $assessment);

        $linkModel = FinancingApplicationGuarantor::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'financing_application_id' => $this->lastApplicationId,
            'guarantor_id' => $guarantor->id,
            'status' => $link,
        ]);

        if ($withAgreement) {
            $creator = User::factory()->create();
            Guarantee::create([
                'organization_id' => $this->organization->id,
                'branch_id' => $this->branch->id,
                'reference' => 'GUA-'.str_pad((string) random_int(1, 99999), 5, '0'),
                'guarantor_id' => $guarantor->id,
                'customer_id' => $this->customer->id,
                'loan_id' => null,
                'contract_type' => 'financing_contract',
                'contract_id' => $this->lastContractReference,
                'relationship' => 'sibling',
                'proposed_amount' => 2240,
                'approved_amount' => 2240,
                'currency_code' => 'USD',
                'start_date' => now()->format('Y-m-d'),
                'expiry_date' => now()->addYear()->format('Y-m-d'),
                'status' => $agreementStatus,
                'proposed_by' => $creator->id,
                'approved_by' => $creator->id,
                'proposed_at' => now(),
                'approved_at' => now(),
            ]);
        }

        return $linkModel;
    }

    private function makeGuarantor(int $organizationId, string $state, string $assessmentStatus): Guarantor
    {
        $creator = User::factory()->create();
        $guarantor = Guarantor::create([
            'organization_id' => $organizationId,
            'branch_id' => $this->branch->id,
            'reference' => 'GTR-'.str_pad((string) random_int(1, 99999), 5, '0'),
            'full_name' => 'Test Guarantor',
            'phone' => '+2526340000'.random_int(10, 99),
            'status' => $state,
            'created_by' => $creator->id,
        ]);
        GuarantorAssessment::create([
            'organization_id' => $organizationId,
            'branch_id' => $this->branch->id,
            'guarantor_id' => $guarantor->id,
            'version' => 1,
            'currency_code' => 'USD',
            'payload' => ['monthly_income' => 1000],
            'status' => $assessmentStatus,
            'submitted_by' => $creator->id,
        ]);

        return $guarantor;
    }

    private function attachCollateral(string $assetStatus, string $valuation, string $lien, string $link, bool $withPledge = true): void
    {
        $creator = User::factory()->create();
        $asset = CollateralAsset::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'reference' => 'COL-'.str_pad((string) random_int(1, 99999), 5, '0'),
            'category' => 'machinery',
            'name' => 'Workshop lathe',
            'currency_code' => 'USD',
            'estimated_value' => 4000,
            'status' => $assetStatus,
            'lien_status' => $lien,
            'created_by' => $creator->id,
        ]);
        CollateralValuation::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'collateral_asset_id' => $asset->id,
            'version' => 1,
            'currency_code' => 'USD',
            'market_value' => 3800,
            'valuation_date' => now()->format('Y-m-d'),
            'status' => $valuation,
            'submitted_by' => $creator->id,
        ]);
        FinancingApplicationCollateral::create([
            'organization_id' => $this->organization->id,
            'branch_id' => $this->branch->id,
            'financing_application_id' => $this->lastApplicationId,
            'collateral_asset_id' => $asset->id,
            'status' => $link,
        ]);

        if ($withPledge) {
            CollateralPledge::create([
                'organization_id' => $this->organization->id,
                'branch_id' => $this->branch->id,
                'collateral_asset_id' => $asset->id,
                'customer_id' => $this->customer->id,
                'loan_id' => null,
                'contract_type' => 'financing_contract',
                'contract_id' => $this->lastContractReference,
                'financing_amount' => 2240,
                'collateral_value' => 3800,
                'currency_code' => 'USD',
                'pledged_at' => now()->format('Y-m-d'),
                'status' => 'pledged',
                'pledged_by' => $creator->id,
            ]);
        }
    }
}
