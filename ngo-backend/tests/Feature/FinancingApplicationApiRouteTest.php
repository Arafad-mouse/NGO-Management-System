<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\FinancingApplication;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Support\OrganizationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancingApplicationApiRouteTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->branch = Branch::create([
            'code' => 'FA-BR',
            'name' => 'Financing branch',
            'address' => 'Main',
            'phone' => '100',
            'status' => 'active',
        ]);
        $staff = User::factory()->create(['role' => 'staff', 'status' => 'active']);
        $this->customer = Customer::create([
            'customer_code' => 'CUS-FA',
            'name' => 'Financing Customer',
            'phone' => '+252634000010',
            'nid' => 'FA-NID',
            'address' => 'Branch',
            'branch_id' => $this->branch->id,
            'staff_id' => $staff->id,
            'status' => 'active',
            'kyc_status' => 'verified',
            'customer_type' => 'individual',
        ]);
    }

    public function test_application_lifecycle_with_maker_checker(): void
    {
        $creator = $this->organizationUser();
        $reviewer = $this->organizationUser();

        $created = $this->actingAs($creator)->postJson('/api/v1/financing-applications', $this->payload());
        $created->assertCreated()->assertJsonPath('data.status', 'draft');
        $id = $created->json('data.id');

        $this->actingAs($creator)
            ->postJson("/api/v1/financing-applications/{$id}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', 'submitted');

        $this->actingAs($reviewer)
            ->postJson("/api/v1/financing-applications/{$id}/decision", ['action' => 'start_review'])
            ->assertOk()
            ->assertJsonPath('data.status', 'under_review');

        $this->actingAs($creator)
            ->postJson("/api/v1/financing-applications/{$id}/decision", ['action' => 'approve'])
            ->assertForbidden();

        $this->actingAs($reviewer)
            ->postJson("/api/v1/financing-applications/{$id}/decision", ['action' => 'approve', 'notes' => 'Approved'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertSame(4, FinancingApplication::withoutGlobalScopes()->find($id)->decisions()->count());
    }

    public function test_submission_is_blocked_until_customer_kyc_is_verified(): void
    {
        $creator = $this->organizationUser();
        $this->customer->update(['kyc_status' => 'pending_verification']);

        $id = $this->actingAs($creator)->postJson('/api/v1/financing-applications', $this->payload())->json('data.id');

        $this->actingAs($creator)
            ->postJson("/api/v1/financing-applications/{$id}/submit")
            ->assertStatus(422);
    }

    public function test_product_payload_is_validated_per_product(): void
    {
        $creator = $this->organizationUser();
        $payload = $this->payload();
        unset($payload['product_payload']['supplier']);

        $this->actingAs($creator)
            ->postJson('/api/v1/financing-applications', $payload)
            ->assertStatus(422);
    }

    public function test_register_does_not_return_another_organizations_applications(): void
    {
        $user = $this->organizationUser();
        $otherOrganization = Organization::factory()->create();
        app(OrganizationContext::class)->set(
            $otherOrganization,
            new OrganizationMembership(['organization_id' => $otherOrganization->id, 'user_id' => $user->id])
        );

        $this->actingAs($user)
            ->getJson('/api/v1/financing-applications')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    private function payload(): array
    {
        return [
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'product' => 'murabaha',
            'requested_amount' => 5000,
            'currency_code' => 'USD',
            'product_payload' => [
                'murabaha_category' => 'asset',
                'description' => 'Delivery vehicle',
                'supplier' => 'Hargeisa Motors',
                'estimated_purchase_cost' => 4500,
                'intended_use' => 'Business deliveries',
            ],
        ];
    }

    private function organizationUser(): User
    {
        $legacyOrganization = Organization::where('is_legacy', true)->firstOrFail();
        $legacyOrganization->update([
            'primary_currency' => 'USD',
            'supported_currencies' => ['USD'],
        ]);
        $user = User::factory()->create([
            'role' => 'admin',
            'status' => 'active',
        ]);
        OrganizationMembership::create([
            'organization_id' => $legacyOrganization->id,
            'user_id' => $user->id,
            'application_role' => 'admin',
            'status' => 'active',
        ]);

        return $user;
    }
}
