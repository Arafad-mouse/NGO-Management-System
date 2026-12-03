<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerRegistrationReview;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KycReviewOperationsTest extends TestCase
{
    use RefreshDatabase;

    protected Branch $branch;

    protected User $admin;

    protected User $manager;

    protected User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Branch::create([
            'code' => 'BR-TEST', 'name' => 'Test Branch', 'address' => 'Addr', 'phone' => '01', 'status' => 'active',
        ]);

        $mkUser = fn (string $role, string $phone) => User::create([
            'name' => ucfirst($role), 'phone' => $phone, 'password' => bcrypt('password'),
            'branch_id' => $this->branch->id, 'role' => $role, 'status' => 'active',
        ]);

        $this->admin = $mkUser('admin', '0301');
        $this->manager = $mkUser('manager', '0302');
        $this->staff = $mkUser('staff', '0303');

        $organization = Organization::where('is_legacy', true)->firstOrFail();
        foreach ([[$this->admin, 'owner'], [$this->manager, 'manager'], [$this->staff, 'staff']] as [$user, $applicationRole]) {
            OrganizationMembership::create([
                'organization_id' => $organization->id,
                'user_id' => $user->id,
                'application_role' => $applicationRole,
                'branch_id' => $this->branch->id,
                'status' => 'active',
            ]);
        }
    }

    private function registrationPayload(string $phone = '+252634000001'): array
    {
        return [
            'personal' => ['fullName' => 'Amina Test', 'phone' => $phone],
            'address' => ['country' => 'Somalia / Somaliland', 'region' => 'Maroodi Jeex', 'district' => 'Hargeisa'],
            'identity' => ['type' => 'none', 'number' => '', 'alternativeMethod' => 'Community reference'],
            'financial' => [
                'customerType' => 'individual',
                'employmentStatus' => 'self-employed',
                'occupation' => 'Trader',
                'purpose' => 'Inventory / Stock',
                'product' => 'Murabaha',
            ],
            'consent' => ['accurate' => true, 'dataProcessing' => true],
            'branchId' => (string) $this->branch->id,
            'staffId' => (string) $this->staff->id,
        ];
    }

    private function submitRegistration(string $phone = '+252634000001'): array
    {
        $draft = $this->actingAs($this->staff)->postJson('/api/v1/customer-registrations', [
            'payload' => $this->registrationPayload($phone),
        ])->assertCreated()->json('data');
        $this->actingAs($this->staff)->postJson("/api/v1/customer-registrations/{$draft['id']}/submit")
            ->assertOk()->assertJsonPath('data.status', 'pending_verification');

        return $draft;
    }

    public function test_review_decision_is_recorded_in_immutable_history(): void
    {
        $draft = $this->submitRegistration();

        $this->actingAs($this->manager)->postJson("/api/v1/customer-registrations/{$draft['id']}/review", [
            'status' => 'requires_additional_information',
            'reviewNotes' => 'ID photo is unreadable.',
        ])->assertOk();

        $review = CustomerRegistrationReview::where('customer_registration_id', $draft['id'])->firstOrFail();
        $this->assertSame('pending_verification', $review->from_status);
        $this->assertSame('requires_additional_information', $review->to_status);
        $this->assertSame('ID photo is unreadable.', $review->review_notes);
        $this->assertSame($this->manager->id, $review->reviewed_by);

        $detail = $this->actingAs($this->manager)->getJson("/api/v1/customer-registrations/{$draft['id']}")
            ->assertOk()->json('data');
        $this->assertCount(1, $detail['reviews']);
        $this->assertSame('requires_additional_information', $detail['reviews'][0]['to_status']);
    }

    public function test_registering_officer_cannot_review_own_case(): void
    {
        $draft = $this->submitRegistration();

        $this->actingAs($this->staff)->postJson("/api/v1/customer-registrations/{$draft['id']}/review", [
            'status' => 'verified',
        ])->assertForbidden();
    }

    public function test_duplicate_phone_in_same_organization_blocks_verification(): void
    {
        Customer::create([
            'customer_code' => 'CUS-EXIST', 'name' => 'Existing', 'phone' => '+252634000001',
            'nid' => null, 'address' => 'Addr', 'branch_id' => $this->branch->id,
            'staff_id' => $this->staff->id, 'status' => 'active',
        ]);

        $draft = $this->submitRegistration('+252634000001');
        $this->actingAs($this->admin)->postJson("/api/v1/customer-registrations/{$draft['id']}/review", [
            'status' => 'verified',
        ])->assertUnprocessable();
    }

    public function test_database_rejects_duplicate_phone_within_organization_but_allows_across_organizations(): void
    {
        $legacy = Organization::where('is_legacy', true)->firstOrFail();
        $other = Organization::create([
            'name' => 'Second MFI', 'status' => 'active', 'onboarding_status' => 'completed',
        ]);

        $create = function (int $organizationId): Customer {
            $customer = new Customer([
                'customer_code' => 'CUS-'.uniqid(), 'name' => 'Dup', 'phone' => '+252634999999',
                'nid' => null, 'address' => 'Addr', 'branch_id' => $this->branch->id,
                'staff_id' => $this->staff->id, 'status' => 'active',
            ]);
            $customer->organization_id = $organizationId;
            $customer->save();

            return $customer;
        };

        $create($legacy->id);

        // Same phone in a different tenant is legal.
        $create($other->id);
        $this->assertSame(2, Customer::withoutGlobalScopes()->where('phone', '+252634999999')->count());

        // Same phone in the same tenant violates the unique index.
        $this->expectException(QueryException::class);
        $duplicate = new Customer([
            'customer_code' => 'CUS-DUP', 'name' => 'Dup 2', 'phone' => '+252634999999',
            'nid' => null, 'address' => 'Addr', 'branch_id' => $this->branch->id,
            'staff_id' => $this->staff->id, 'status' => 'active',
        ]);
        $duplicate->organization_id = $legacy->id;
        $duplicate->save();
    }

    public function test_nid_is_masked_for_staff_but_visible_to_reviewers(): void
    {
        $customer = Customer::create([
            'customer_code' => 'CUS-NID', 'name' => 'Nid Holder', 'phone' => '+252634111111',
            'nid' => '1234567890123', 'address' => 'Addr', 'branch_id' => $this->branch->id,
            'staff_id' => $this->staff->id, 'status' => 'active',
        ]);

        $staffView = $this->actingAs($this->staff)->getJson("/api/v1/customers/{$customer->id}")
            ->assertOk()->json('data');
        $this->assertSame('**********123', $staffView['nid']);

        $managerView = $this->actingAs($this->manager)->getJson("/api/v1/customers/{$customer->id}")
            ->assertOk()->json('data');
        $this->assertSame('1234567890123', $managerView['nid']);
    }

    public function test_registration_queue_filters_by_status(): void
    {
        $this->submitRegistration('+252634000001');
        $this->submitRegistration('+252634000002');

        $pending = $this->actingAs($this->manager)->getJson('/api/v1/customer-registrations?status=pending_verification')
            ->assertOk()->json('data');
        $this->assertCount(2, $pending);
        $this->assertSame('Test Branch', $pending[0]['branch_name']);

        $drafts = $this->actingAs($this->manager)->getJson('/api/v1/customer-registrations?status=draft')
            ->assertOk()->json('data');
        $this->assertCount(0, $drafts);
    }
}
