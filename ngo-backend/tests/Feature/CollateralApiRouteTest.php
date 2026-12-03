<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CollateralAsset;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Support\OrganizationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CollateralApiRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_organization_user_can_reach_collateral_register(): void
    {
        $user = $this->organizationUser();

        $this->actingAs($user)
            ->getJson('/api/v1/collaterals')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data', []);
    }

    public function test_collateral_register_does_not_return_another_organizations_assets(): void
    {
        $user = $this->organizationUser();
        $otherOrganization = Organization::factory()->create();
        app(OrganizationContext::class)->set(
            $otherOrganization,
            new OrganizationMembership(['organization_id' => $otherOrganization->id, 'user_id' => $user->id])
        );
        $branch = Branch::create([
            'code' => 'OTHER-COL',
            'name' => 'Other organization',
            'address' => 'Private',
            'phone' => '100',
            'status' => 'active',
        ]);
        $customer = Customer::create([
            'customer_code' => 'CUS-OTHER',
            'name' => 'Other Customer',
            'phone' => '+252634000001',
            'nid' => 'OTHERNID',
            'address' => 'Other branch',
            'branch_id' => $branch->id,
            'staff_id' => $user->id,
            'status' => 'active',
        ]);
        CollateralAsset::create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'reference' => 'COL-OTHERORG',
            'category' => 'vehicle',
            'name' => 'Private asset',
            'currency_code' => 'USD',
            'status' => 'available',
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->getJson('/api/v1/collaterals')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_verifying_a_valuation_does_not_supersede_itself(): void
    {
        $submitter = $this->organizationUser();
        $reviewer = $this->organizationUser();
        $branch = Branch::create([
            'code' => 'COL-REV',
            'name' => 'Review branch',
            'address' => 'Main',
            'phone' => '100',
            'status' => 'active',
        ]);
        $customer = Customer::create([
            'customer_code' => 'CUS-REV',
            'name' => 'Review Customer',
            'phone' => '+252634000002',
            'nid' => 'REVID',
            'address' => 'Branch',
            'branch_id' => $branch->id,
            'staff_id' => $submitter->id,
            'status' => 'active',
        ]);
        $asset = CollateralAsset::create([
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'reference' => 'COL-REV-1',
            'category' => 'vehicle',
            'name' => 'Review asset',
            'currency_code' => 'USD',
            'status' => 'pending_verification',
            'created_by' => $submitter->id,
            'submitted_by' => $submitter->id,
        ]);
        $valuation = $asset->valuations()->create([
            'organization_id' => $asset->organization_id,
            'branch_id' => $branch->id,
            'version' => 1,
            'currency_code' => 'USD',
            'estimated_value' => 8000,
            'market_value' => 7800,
            'assessed_value' => 7500,
            'valuation_date' => now()->toDateString(),
            'valuator_name' => 'Appraiser',
            'status' => 'pending_review',
            'submitted_by' => $submitter->id,
        ]);

        $this->actingAs($reviewer)
            ->postJson("/api/v1/collaterals/{$asset->id}/valuations/{$valuation->id}/review", ['status' => 'verified'])
            ->assertOk();

        $this->assertSame('verified', $valuation->fresh()->status);
        $this->assertSame('7500.00', $asset->fresh()->assessed_value);
    }

    private function organizationUser(): User
    {
        $user = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
        ]);
        $legacyOrganization = Organization::where('is_legacy', true)->firstOrFail();
        OrganizationMembership::create([
            'organization_id' => $legacyOrganization->id,
            'user_id' => $user->id,
            'application_role' => 'admin',
            'status' => 'active',
        ]);

        return $user;
    }
}
