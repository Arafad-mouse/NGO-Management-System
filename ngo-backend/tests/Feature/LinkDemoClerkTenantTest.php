<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LinkDemoClerkTenantTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_defaults_to_a_dry_run(): void
    {
        $records = $this->seededTenant();

        $exitCode = Artisan::call('ngo:link-demo-clerk-tenant', $this->clerkIds());

        if (! $this->commandAllowsCurrentDatabase()) {
            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('Refusing to run', Artisan::output());
            $this->assertNull($records['organization']->fresh()->clerk_organization_id);

            return;
        }

        $this->assertSame(0, $exitCode);
        $this->assertNull($records['organization']->fresh()->clerk_organization_id);
        $this->assertNull($records['admin']->fresh()->clerk_user_id);
        $this->assertNull($records['customer']->fresh()->clerk_user_id);
        $this->assertNull($records['customerRecord']->fresh()->user_id);
    }

    public function test_apply_links_clerk_ids_and_membership_roles_without_moving_financial_data(): void
    {
        $records = $this->seededTenant();

        $exitCode = Artisan::call('ngo:link-demo-clerk-tenant', $this->clerkIds() + ['--apply' => true]);

        if (! $this->commandAllowsCurrentDatabase()) {
            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('Refusing to run', Artisan::output());
            $this->assertNull($records['organization']->fresh()->clerk_organization_id);

            return;
        }

        $this->assertSame(0, $exitCode);
        $this->assertSame('org_demo', $records['organization']->fresh()->clerk_organization_id);
        $this->assertSame('user_admin', $records['admin']->fresh()->clerk_user_id);
        $this->assertSame('user_staff', $records['staff']->fresh()->clerk_user_id);
        $this->assertSame('user_customer', $records['customer']->fresh()->clerk_user_id);
        $this->assertSame('rahima@gmail.com', $records['customer']->fresh()->email);
        $this->assertSame($records['customer']->id, $records['customerRecord']->fresh()->user_id);

        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $records['organization']->id,
            'user_id' => $records['admin']->id,
            'clerk_membership_id' => 'orgmem_admin',
            'clerk_role' => 'org:admin',
            'application_role' => 'owner',
            'branch_id' => $records['branch']->id,
        ]);
        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $records['organization']->id,
            'user_id' => $records['staff']->id,
            'clerk_membership_id' => 'orgmem_staff',
            'clerk_role' => 'org:member',
            'application_role' => 'staff',
            'branch_id' => $records['branch']->id,
        ]);
        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $records['organization']->id,
            'user_id' => $records['customer']->id,
            'clerk_membership_id' => 'orgmem_customer',
            'clerk_role' => 'org:member',
            'application_role' => 'customer',
            'branch_id' => $records['branch']->id,
        ]);

        $this->assertSame($records['organization']->id, $records['customerRecord']->fresh()->organization_id);
    }

    /**
     * @return array<string, mixed>
     */
    private function seededTenant(): array
    {
        $organization = Organization::where('is_legacy', true)->firstOrFail();
        $organization->update(['name' => 'WE-INVEST']);
        $branch = Branch::factory()->create();
        $admin = User::factory()->create([
            'name' => 'Nurul Islam (Executive Director)',
            'email' => 'admin@asha.org',
            'phone' => '01711-000001',
            'branch_id' => $branch->id,
            'role' => 'admin',
            'status' => 'active',
        ]);
        $staff = User::factory()->create([
            'name' => 'Kamal Hossain (Credit Officer)',
            'email' => 'kamal@asha.org',
            'phone' => '01711-000002',
            'branch_id' => $branch->id,
            'role' => 'staff',
            'status' => 'active',
        ]);
        $customer = User::factory()->create([
            'name' => 'Rahima Begum',
            'email' => null,
            'phone' => '01712-345678',
            'branch_id' => $branch->id,
            'role' => 'customer',
            'status' => 'active',
        ]);

        foreach ([$admin, $staff, $customer] as $user) {
            OrganizationMembership::factory()->create([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'branch_id' => null,
                'application_role' => $user->getRawOriginal('role'),
                'status' => 'active',
            ]);
        }

        $customerRecord = Customer::create([
            'customer_code' => 'CUS-1024',
            'name' => 'Rahima Begum',
            'phone' => '01712-345678',
            'nid' => 'TEST-NID',
            'address' => 'Test-only address',
            'branch_id' => $branch->id,
            'staff_id' => $staff->id,
            'status' => 'active',
        ]);

        return compact('organization', 'branch', 'admin', 'staff', 'customer', 'customerRecord');
    }

    /**
     * @return array<string, string>
     */
    private function clerkIds(): array
    {
        return [
            '--organization-id' => 'org_demo',
            '--admin-user-id' => 'user_admin',
            '--admin-membership-id' => 'orgmem_admin',
            '--staff-user-id' => 'user_staff',
            '--staff-membership-id' => 'orgmem_staff',
            '--customer-user-id' => 'user_customer',
            '--customer-membership-id' => 'orgmem_customer',
        ];
    }

    private function commandAllowsCurrentDatabase(): bool
    {
        return DB::getDriverName() === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:';
    }
}
