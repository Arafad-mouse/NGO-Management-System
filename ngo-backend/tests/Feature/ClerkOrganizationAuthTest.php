<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Support\OrganizationContext;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClerkOrganizationAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_rejects_requests_without_a_clerk_session(): void
    {
        config([
            'services.clerk.secret_key' => null,
            'services.clerk.jwt_key' => null,
        ]);

        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_tenant_scoped_models_only_return_the_active_organization_rows(): void
    {
        $firstOrganization = Organization::factory()->create();
        $secondOrganization = Organization::factory()->create();
        $firstMembership = new OrganizationMembership(['organization_id' => $firstOrganization->id, 'user_id' => 1]);
        $secondMembership = new OrganizationMembership(['organization_id' => $secondOrganization->id, 'user_id' => 2]);
        $context = app(OrganizationContext::class);

        $context->set($firstOrganization, $firstMembership);
        Branch::create([
            'code' => 'TENANT-A',
            'name' => 'Tenant A',
            'address' => 'A',
            'phone' => '100',
            'status' => 'active',
        ]);

        $context->set($secondOrganization, $secondMembership);
        Branch::create([
            'code' => 'TENANT-B',
            'name' => 'Tenant B',
            'address' => 'B',
            'phone' => '200',
            'status' => 'active',
        ]);

        $context->set($firstOrganization, $firstMembership);
        $this->assertSame(['TENANT-A'], Branch::pluck('code')->all());

        $context->set($secondOrganization, $secondMembership);
        $this->assertSame(['TENANT-B'], Branch::pluck('code')->all());
    }

    public function test_clerk_session_requires_the_expected_issuer_and_authorized_party(): void
    {
        $wrongIssuerToken = $this->signedSessionToken([
            'iss' => 'https://wrong.clerk.test',
        ]);

        $this->withToken($wrongIssuerToken)->getJson('/api/v1/auth/me')->assertUnauthorized();

        $missingAuthorizedPartyToken = $this->signedSessionToken([
            'azp' => null,
        ]);

        $this->withToken($missingAuthorizedPartyToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_clerk_session_rejects_expired_tokens(): void
    {
        $token = $this->signedSessionToken([
            'exp' => time() - 30,
        ]);

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_staff_endpoint_only_returns_members_of_the_active_organization(): void
    {
        $firstOrganization = Organization::factory()->create(['clerk_organization_id' => 'org_test_a']);
        $secondOrganization = Organization::factory()->create(['clerk_organization_id' => 'org_test_b']);
        $owner = User::factory()->create([
            'clerk_user_id' => 'user_test_owner',
            'role' => 'staff',
            'status' => 'active',
        ]);
        $firstStaff = User::factory()->create([
            'clerk_user_id' => 'user_test_a',
            'role' => 'staff',
            'status' => 'active',
        ]);
        $secondStaff = User::factory()->create([
            'clerk_user_id' => 'user_test_b',
            'role' => 'staff',
            'status' => 'active',
        ]);

        OrganizationMembership::factory()->create([
            'organization_id' => $firstOrganization->id,
            'user_id' => $owner->id,
            'clerk_role' => 'org:admin',
            'application_role' => 'owner',
        ]);
        OrganizationMembership::factory()->create([
            'organization_id' => $firstOrganization->id,
            'user_id' => $firstStaff->id,
            'clerk_role' => 'org:member',
            'application_role' => 'staff',
        ]);
        OrganizationMembership::factory()->create([
            'organization_id' => $secondOrganization->id,
            'user_id' => $secondStaff->id,
            'clerk_role' => 'org:member',
            'application_role' => 'staff',
        ]);

        $token = $this->signedSessionToken([
            'sub' => 'user_test_owner',
            'org_id' => 'org_test_a',
            'org_role' => 'org:admin',
        ]);

        $response = $this->withToken($token)->getJson('/api/v1/staff');

        $response->assertOk()
            ->assertJsonFragment(['id' => $owner->id])
            ->assertJsonFragment(['id' => $firstStaff->id, 'role' => 'staff'])
            ->assertJsonMissing(['id' => $secondStaff->id]);
    }

    public function test_revoked_membership_immediately_denies_organization_api_access(): void
    {
        $organization = Organization::factory()->create([
            'clerk_organization_id' => 'org_revoked_test',
        ]);
        $user = User::factory()->create([
            'clerk_user_id' => 'user_revoked_test',
            'status' => 'active',
        ]);
        OrganizationMembership::factory()->create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'status' => 'revoked',
        ]);
        $token = $this->signedSessionToken([
            'sub' => 'user_revoked_test',
            'org_id' => 'org_revoked_test',
            'org_role' => 'org:admin',
        ]);

        $this->withToken($token)
            ->getJson('/api/v1/auth/me')
            ->assertForbidden()
            ->assertJsonPath('code', 'ORGANIZATION_MEMBERSHIP_REQUIRED');

        $this->withToken($token)
            ->postJson('/api/v1/organizations/synchronize', ['name' => 'Revoked Test'])
            ->assertForbidden();
    }

    public function test_organization_sync_does_not_replace_an_existing_owner(): void
    {
        $organization = Organization::factory()->create([
            'clerk_organization_id' => 'org_owner_test',
        ]);
        $owner = User::factory()->create(['status' => 'active']);
        $admin = User::factory()->create([
            'clerk_user_id' => 'user_second_admin',
            'status' => 'active',
        ]);
        OrganizationMembership::factory()->create([
            'organization_id' => $organization->id,
            'user_id' => $owner->id,
            'application_role' => 'owner',
            'status' => 'active',
        ]);
        OrganizationMembership::factory()->create([
            'organization_id' => $organization->id,
            'user_id' => $admin->id,
            'clerk_role' => 'org:admin',
            'application_role' => 'admin',
            'status' => 'active',
        ]);
        $token = $this->signedSessionToken([
            'sub' => 'user_second_admin',
            'org_id' => 'org_owner_test',
            'org_role' => 'org:admin',
        ]);

        $this->withToken($token)
            ->postJson('/api/v1/organizations/synchronize', ['name' => 'Owner Test'])
            ->assertOk();

        $this->assertDatabaseHas('organization_memberships', [
            'organization_id' => $organization->id,
            'user_id' => $admin->id,
            'application_role' => 'admin',
        ]);
    }

    public function test_clerk_identity_is_not_linked_to_a_legacy_user_by_email_alone(): void
    {
        $legacyUser = User::factory()->create([
            'clerk_user_id' => null,
            'email' => 'legacy@example.test',
            'status' => 'active',
        ]);
        $token = $this->signedSessionToken([
            'sub' => 'user_new_clerk_identity',
            'email' => 'legacy@example.test',
            'org_id' => 'org_new_clerk_identity',
            'org_role' => 'org:admin',
        ]);

        $this->withToken($token)
            ->postJson('/api/v1/organizations/synchronize', ['name' => 'New Organization'])
            ->assertCreated();

        $this->assertDatabaseHas('users', [
            'id' => $legacyUser->id,
            'clerk_user_id' => null,
            'email' => 'legacy@example.test',
        ]);
        $this->assertDatabaseHas('users', [
            'clerk_user_id' => 'user_new_clerk_identity',
            'email' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function test_organization_sync_rejects_unauthenticated_requests(): void
    {
        config([
            'services.clerk.secret_key' => null,
            'services.clerk.jwt_key' => null,
        ]);

        $this->postJson('/api/v1/organizations/synchronize', ['name' => 'No Auth'])
            ->assertUnauthorized();
    }

    public function test_loopback_authorized_party_accepted_outside_production(): void
    {
        // Preview proxies and dev servers rotate loopback ports constantly —
        // pinning each in authorized_parties is whack-a-mole, so non-production
        // accepts any loopback origin even when it is not in the configured list.
        User::factory()->create(['clerk_user_id' => 'user_test', 'status' => 'active']);
        $token = $this->signedSessionToken([
            'sub' => 'user_test',
            'azp' => 'http://127.0.0.1:49969',
        ]);

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertSuccessful();
    }

    public function test_unknown_external_authorized_party_is_rejected(): void
    {
        User::factory()->create(['clerk_user_id' => 'user_test', 'status' => 'active']);
        $token = $this->signedSessionToken([
            'sub' => 'user_test',
            'azp' => 'https://attacker-controlled.example.com',
        ]);

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_organization_sync_provisions_membership_for_authenticated_admin(): void
    {
        $user = User::factory()->create(['clerk_user_id' => 'user_sync_new', 'status' => 'active']);
        $token = $this->signedSessionToken([
            'sub' => 'user_sync_new',
            'org_id' => 'org_sync_new',
            'org_role' => 'org:admin',
        ]);

        $response = $this->withToken($token)
            ->postJson('/api/v1/organizations/synchronize', ['name' => 'Sync Test Org']);

        $response->assertSuccessful();
        $this->assertDatabaseHas('organizations', ['clerk_organization_id' => 'org_sync_new']);
        $this->assertDatabaseHas('organization_memberships', [
            'user_id' => $user->id,
            'status' => 'active',
        ]);
    }

    public function test_loopback_authorized_party_rejected_in_production(): void
    {
        // Force the production environment: the dev loopback relaxation must be
        // completely disabled — neither unconfigured loopback nor external origins
        // may authenticate unless explicitly present in authorized_parties.
        $this->app['env'] = 'production';
        User::factory()->create(['clerk_user_id' => 'user_test', 'status' => 'active']);

        $loopbackToken = $this->signedSessionToken([
            'sub' => 'user_test',
            'azp' => 'http://127.0.0.1:49969',
        ]);
        $this->withToken($loopbackToken)->getJson('/api/v1/auth/me')->assertUnauthorized();

        $externalToken = $this->signedSessionToken([
            'sub' => 'user_test',
            'azp' => 'https://attacker-controlled.example.com',
        ]);
        $this->withToken($externalToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_configured_loopback_party_still_accepted_in_production(): void
    {
        // Control proof for the production test: an explicitly configured party
        // remains valid even in production — the rejection above is about the
        // relaxation being off, not about loopback itself being banned.
        $this->app['env'] = 'production';
        User::factory()->create(['clerk_user_id' => 'user_test', 'status' => 'active']);
        $token = $this->signedSessionToken(['sub' => 'user_test']); // default azp is the configured http://localhost:5173

        // 403 (not 401) is the proof: authentication passed the clerk guard,
        // then the organization middleware correctly denied the org-less token.
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertForbidden();
    }

    private function signedSessionToken(array $overrides = []): string
    {
        $privateKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        $this->assertNotFalse($privateKey);
        $this->assertTrue(openssl_pkey_export($privateKey, $privateKeyContents));
        $keyDetails = openssl_pkey_get_details($privateKey);
        $this->assertIsArray($keyDetails);

        config([
            'services.clerk.secret_key' => null,
            'services.clerk.jwt_key' => $keyDetails['key'],
            'services.clerk.issuer' => 'https://issuer.clerk.test',
            'services.clerk.authorized_parties' => ['http://localhost:5173'],
        ]);

        $claims = array_merge([
            'sub' => 'user_test',
            'iss' => 'https://issuer.clerk.test',
            'azp' => 'http://localhost:5173',
            'iat' => time() - 30,
            'exp' => time() + 300,
        ], $overrides);

        return JWT::encode($claims, $privateKeyContents, 'RS256');
    }
}
