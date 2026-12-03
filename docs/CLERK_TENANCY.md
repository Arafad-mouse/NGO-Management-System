# Clerk and Tenant Foundation

## Source of truth

- Clerk authenticates users and owns organization identity and membership.
- Laravel verifies Clerk session tokens and enforces user status, local membership, application role, branch access, and tenant scope.
- PostgreSQL stores organization profiles, local membership permissions, and all operational records.
- Subscription plans, subscriptions, invoices, payment-provider integration, and entitlement enforcement are not implemented in this phase.

## Configuration

Set these values in the backend deployment environment and `VITE_CLERK_PUBLISHABLE_KEY` in the frontend environment. Do not commit secrets.

- `CLERK_SECRET_KEY` for Clerk-managed JWKS resolution and rotation. `CLERK_JWT_KEY` is a networkless fallback and must be rotated manually.
- `CLERK_ISSUER` as the exact `iss` value for the selected development instance.
- `CLERK_AUTHORIZED_PARTIES` as a comma-separated allowlist of frontend origins. Session tokens must contain a matching `azp`; missing and unlisted values are rejected.
- `CLERK_WEBHOOK_SECRET` for Svix signature verification.

The selected development application is Easy MFI System (`app_3MlumBIMHs2zMVSL8flC1Yu08Qj`). Its development keys are linked locally. Do not run `clerk init`, replace keys, or configure production as part of this development flow. The local allowed origin is `http://localhost:5173`.

Backend authentication fails closed until `CLERK_ISSUER` is set to the exact issuer URL shown in a Clerk development session token or instance configuration. This is a public identifier, not a secret. Keep the existing development API keys unchanged.

## API

- `POST /api/v1/organizations/synchronize`: requires a verified Clerk session with active `org_id` and `org_role=org:admin`; creates the local organization and owner membership synchronously.
- `GET /api/v1/organizations/current`: returns the active local organization.
- `PUT /api/v1/organizations/current`: updates validated institution profile fields for a local admin/owner.
- `POST /api/v1/webhooks/clerk`: verifies Svix headers against the raw request body, processes user/organization/membership events transactionally, and deduplicates by `svix-id`. Each event records `pending`, `processing`, `processed`, or `failed`, an attempt count, and a non-sensitive failure class.
- Operational routes require verified Clerk or transitional Sanctum authentication, an active local membership, and an organization context. Tenant-owned Eloquent models apply an organization scope.
- Staff list/detail/update queries are scoped through active or suspended memberships for the current organization. Clerk-authenticated staff invitations must be issued through Clerk; a signed webhook creates the local membership, and an owner can assign the Easy MFI application role.

## Migration notes

The additive migrations create a local organization and memberships for the existing single-tenant data, copy the current `org_settings` profile when available, and backfill `organization_id` on existing operational and ledger records. The fallback name is `Legacy institution`; it is not a WE-INVEST special case.

Review the target database and take a verified backup before applying migrations. The tenant backfill migration intentionally refuses rollback because removing tenant ownership after activation could expose or misattribute records. Existing global uniqueness constraints on business identifiers remain unchanged in this phase.

Sanctum login remains temporarily available for existing accounts. Sanctum requests are pinned to the migrated legacy organization; it is a migration bridge, not the intended long-term identity provider. A Clerk user-import/cutover command is still required to map every existing user and the legacy organization to Clerk IDs before Sanctum can be retired.

The `ngo:link-demo-clerk-tenant` command is narrower: it links only the visible admin, staff, and Rahima development personas to an existing legacy WE-INVEST tenant. It defaults to a dry run, refuses non-local database targets, and never moves KYC or financial records to Clerk. It does not replace the full legacy-user importer.

## Known limits

- The React sign-in/sign-up, organization creation/setup, session-token injection, and organization switcher are wired to Clerk when `VITE_CLERK_PUBLISHABLE_KEY` is present; legacy sign-in remains available during migration.
- A one-time importer for legacy user password hashes and the legacy organization is not included. Do not cut over existing users yet.
- Clerk's built-in `org:admin` / `org:member` roles gate and synchronize membership. Local application roles are separate; membership removals and downgrades revoke or reduce local access.
- The webhook endpoint is not registered in the Clerk Dashboard until an operator adds it and stores Clerk's actual signing secret in the ignored backend `.env`.
- PostgreSQL integration and real-browser registration/invitation tests still require an isolated development database and a user-controlled Clerk session. Do not create a test user or use production data for these checks.
- Raw SQL paths must continue to include explicit organization predicates; PostgreSQL row-level security is not configured.

## Development webhook setup

The endpoint is `https://<development-tunnel-host>/api/v1/webhooks/clerk`. For local Laravel development, start the backend on `127.0.0.1:8000`, then expose only this development environment through a temporary tunnel, for example:

```sh
cloudflared tunnel --url http://127.0.0.1:8000
```

In the selected Clerk development instance, add the returned HTTPS endpoint and subscribe to:

- `user.created`
- `user.updated`
- `organization.created`
- `organization.updated`
- `organizationMembership.created`
- `organizationMembership.updated`
- `organizationMembership.deleted`

Copy the signing secret generated by Clerk into the ignored backend environment as `CLERK_WEBHOOK_SECRET`; do not paste it into source, chat, or terminal output. Send a Dashboard test delivery and confirm a `processed` event row, then resend it and confirm the endpoint reports a duplicate without applying it twice. Stop the temporary tunnel after testing. Never tunnel a production app for development verification.

## Development acceptance checks

Use a dedicated, disposable PostgreSQL test database; the repository's default SQLite feature suite is blocked by a pre-existing PostgreSQL-only journal constraint migration. The test suite runs `migrate:fresh`, so never point it at a development or production database. The PHPUnit config retains SQLite as its default but permits process-level PostgreSQL overrides:

```sh
cd ngo-backend
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_DATABASE=easy_mfi_clerk_test \
DB_USERNAME="$DB_TEST_USER" DB_PASSWORD="$DB_TEST_PASSWORD" \
php artisan test --compact tests/Feature/ClerkOrganizationAuthTest.php tests/Feature/ClerkWebhookTest.php
```

In the browser, use a user-controlled development Clerk account to create two organizations, invite a second account, switch organizations, and remove its membership. Verify each user's `/api/v1/staff` and tenant-data results are limited to the selected organization, and that a removed member receives `403` on protected API routes.

For the three seeded development personas, first review the default dry run, then add `--apply` only when the backend is using the intended local PostgreSQL database:

```sh
php artisan ngo:link-demo-clerk-tenant \
  --organization-id=org_<clerk-org-id> \
  --admin-user-id=user_<clerk-admin-id> \
  --admin-membership-id=orgmem_<clerk-admin-membership-id> \
  --staff-user-id=user_<clerk-staff-id> \
  --staff-membership-id=orgmem_<clerk-staff-membership-id> \
  --customer-user-id=user_<clerk-customer-id> \
  --customer-membership-id=orgmem_<clerk-customer-membership-id>
```
