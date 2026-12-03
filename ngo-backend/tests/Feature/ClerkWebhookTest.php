<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Svix\Webhook;
use Tests\TestCase;

class ClerkWebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_rejects_an_invalid_signature(): void
    {
        config(['services.clerk.webhook_secret' => $this->webhookSecret()]);

        $response = $this->call(
            'POST',
            '/api/v1/webhooks/clerk',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_SVIX_ID' => 'msg_invalid',
                'HTTP_SVIX_TIMESTAMP' => (string) time(),
                'HTTP_SVIX_SIGNATURE' => 'v1,invalid',
            ],
            '{"type":"user.updated","data":{"id":"user_test"}}'
        );

        $response->assertBadRequest()->assertJsonPath('code', 'INVALID_WEBHOOK');
        $this->assertDatabaseCount('clerk_webhook_events', 0);
    }

    public function test_membership_webhook_is_idempotent_and_records_success_status(): void
    {
        $organization = Organization::factory()->create([
            'clerk_organization_id' => 'org_webhook_test',
        ]);
        $payload = [
            'type' => 'organizationMembership.created',
            'data' => [
                'id' => 'orgmem_webhook_test',
                'role' => 'org:member',
                'organization' => ['id' => 'org_webhook_test'],
                'public_user_data' => [
                    'user_id' => 'user_webhook_test',
                    'first_name' => 'Webhook',
                    'last_name' => 'Member',
                ],
            ],
        ];

        $firstResponse = $this->signedRequest('msg_membership_test', $payload);
        $secondResponse = $this->signedRequest('msg_membership_test', $payload);

        $firstResponse->assertOk()->assertJsonPath('duplicate', false);
        $secondResponse->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $organization->id,
            'clerk_membership_id' => 'orgmem_webhook_test',
            'application_role' => 'member',
            'status' => 'active',
        ]);
        $this->assertDatabaseHas('clerk_webhook_events', [
            'event_id' => 'msg_membership_test',
            'status' => 'processed',
            'attempts' => 1,
        ]);
    }

    public function test_failed_webhook_is_recorded_and_can_be_retried(): void
    {
        $payload = [
            'type' => 'organizationMembership.created',
            'data' => [
                'id' => 'orgmem_retry_test',
                'role' => 'org:member',
                'organization' => ['id' => 'org_retry_test'],
                'public_user_data' => ['user_id' => 'user_retry_test'],
            ],
        ];

        $this->signedRequest('msg_retry_test', $payload)
            ->assertStatus(500)
            ->assertJsonPath('code', 'SYNC_RETRY_REQUIRED');
        $this->assertDatabaseHas('clerk_webhook_events', [
            'event_id' => 'msg_retry_test',
            'status' => 'failed',
            'attempts' => 1,
        ]);

        Organization::factory()->create(['clerk_organization_id' => 'org_retry_test']);
        $this->signedRequest('msg_retry_test', $payload)
            ->assertOk()
            ->assertJsonPath('duplicate', false);
        $this->assertDatabaseHas('clerk_webhook_events', [
            'event_id' => 'msg_retry_test',
            'status' => 'processed',
            'attempts' => 2,
        ]);
    }

    public function test_user_update_does_not_reactivate_a_locally_disabled_account(): void
    {
        $user = User::factory()->create([
            'clerk_user_id' => 'user_inactive_test',
            'status' => 'inactive',
        ]);

        $this->signedRequest('msg_user_update_test', [
            'type' => 'user.updated',
            'data' => [
                'id' => 'user_inactive_test',
                'first_name' => 'Updated',
                'last_name' => 'Name',
                'banned' => false,
                'email_addresses' => [],
                'phone_numbers' => [],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'status' => 'inactive',
        ]);
    }

    public function test_clerk_role_downgrade_removes_local_admin_privileges(): void
    {
        $organization = Organization::factory()->create([
            'clerk_organization_id' => 'org_role_test',
        ]);
        $user = User::factory()->create([
            'clerk_user_id' => 'user_role_test',
            'status' => 'active',
        ]);
        OrganizationMembership::factory()->create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'clerk_membership_id' => 'orgmem_role_test',
            'clerk_role' => 'org:admin',
            'application_role' => 'owner',
        ]);

        $this->signedRequest('msg_role_downgrade_test', [
            'type' => 'organizationMembership.updated',
            'data' => [
                'id' => 'orgmem_role_test',
                'role' => 'org:member',
                'organization' => ['id' => 'org_role_test'],
                'public_user_data' => ['user_id' => 'user_role_test'],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'clerk_role' => 'org:member',
            'application_role' => 'member',
            'status' => 'active',
        ]);
    }

    public function test_membership_update_preserves_separately_assigned_application_role(): void
    {
        $organization = Organization::factory()->create([
            'clerk_organization_id' => 'org_local_role_test',
        ]);
        $user = User::factory()->create([
            'clerk_user_id' => 'user_local_role_test',
            'status' => 'active',
        ]);
        OrganizationMembership::factory()->create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'clerk_membership_id' => 'orgmem_local_role_test',
            'clerk_role' => 'org:member',
            'application_role' => 'manager',
        ]);

        $this->signedRequest('msg_local_role_test', [
            'type' => 'organizationMembership.updated',
            'data' => [
                'id' => 'orgmem_local_role_test',
                'role' => 'org:member',
                'organization' => ['id' => 'org_local_role_test'],
                'public_user_data' => ['user_id' => 'user_local_role_test'],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'application_role' => 'manager',
            'status' => 'active',
        ]);
    }

    public function test_membership_removal_revokes_local_access(): void
    {
        $organization = Organization::factory()->create([
            'clerk_organization_id' => 'org_removed_test',
        ]);
        $user = User::factory()->create([
            'clerk_user_id' => 'user_removed_test',
            'status' => 'active',
        ]);
        OrganizationMembership::factory()->create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'clerk_membership_id' => 'orgmem_removed_test',
            'clerk_role' => 'org:member',
            'application_role' => 'staff',
        ]);

        $this->signedRequest('msg_membership_removed_test', [
            'type' => 'organizationMembership.deleted',
            'data' => [
                'id' => 'orgmem_removed_test',
                'role' => 'org:member',
                'organization' => ['id' => 'org_removed_test'],
                'public_user_data' => ['user_id' => 'user_removed_test'],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'status' => 'revoked',
        ]);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function signedRequest(string $eventId, array $event): TestResponse
    {
        $payload = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $secret = $this->webhookSecret();
        config(['services.clerk.webhook_secret' => $secret]);
        $signature = (new Webhook($secret))->sign($eventId, $timestamp, $payload);

        return $this->call(
            'POST',
            '/api/v1/webhooks/clerk',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_SVIX_ID' => $eventId,
                'HTTP_SVIX_TIMESTAMP' => $timestamp,
                'HTTP_SVIX_SIGNATURE' => $signature,
            ],
            $payload
        );
    }

    private function webhookSecret(): string
    {
        return 'whsec_dGVzdC1vbmx5LXNlY3JldA==';
    }
}
