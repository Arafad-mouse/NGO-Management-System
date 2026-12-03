<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Guarantor;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Support\OrganizationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuarantorApiRouteTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_organization_user_can_reach_guarantor_directory(): void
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

        $this->actingAs($user)
            ->getJson('/api/v1/guarantors')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data', []);
    }

    public function test_guarantor_directory_does_not_return_another_organizations_profiles(): void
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
        $otherOrganization = Organization::factory()->create();
        app(OrganizationContext::class)->set(
            $otherOrganization,
            new OrganizationMembership(['organization_id' => $otherOrganization->id, 'user_id' => $user->id])
        );
        $branch = Branch::create([
            'code' => 'OTHER-ORG',
            'name' => 'Other organization',
            'address' => 'Private',
            'phone' => '100',
            'status' => 'active',
        ]);
        Guarantor::create([
            'branch_id' => $branch->id,
            'reference' => 'GTR-OTHERORG',
            'full_name' => 'Private Guarantor',
            'phone' => '+252634000000',
            'status' => 'verified',
            'payload' => [],
            'created_by' => $user->id,
        ]);

        $this->actingAs($user)
            ->getJson('/api/v1/guarantors')
            ->assertOk()
            ->assertJsonPath('data', []);
    }
}
