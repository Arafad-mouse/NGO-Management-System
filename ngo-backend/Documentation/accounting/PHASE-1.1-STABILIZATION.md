# Phase 1.1 — GL Stabilization and Regression Closure

## Readiness

**Repository test readiness: verified for the current test matrix. Production readiness: not approved.**

The Phase 1 accounting architecture remains in place. The reported regressions are resolved, bounded multi-process PostgreSQL tests now exercise the ledger's locking paths, and both full suites pass on their intended backends. Production approval remains blocked on the separate RLS/DB-role decision, production-snapshot migration review, backup verification, and a broader load/operations review.

No production database was accessed, no production migration was run, and no deployment occurred.

## Failure investigation and classification

The prior run reported **22 failures, 7 errors, and 3 PostgreSQL-only skips**. The runner output had repeated failures from shared root causes; the classification below groups by root cause rather than treating each repeated assertion as a separate defect.

| Classification | Affected tests / symptom | Root cause and resolution |
| --- | --- | --- |
| Pre-existing tenant regression; genuine application defect | Authorization, financial API, journal posting, and NGO API tests returned 403 or lost branch scope | The organization backfill created active memberships without copying `users.branch_id`. Since the user accessor prefers the membership value, those users appeared unassigned. Added a forward-only additive backfill in `2026_11_30_062103_backfill_legacy_membership_branch_assignments.php`; test-only context creation also copies the raw branch ID. |
| Test-infrastructure issue | Sanctum-backed feature tests failed organization context checks | The test-only legacy membership fallback ran after the Sanctum branch and was unreachable for those test requests. The fallback now runs first only in `testing`; production organization and membership checks are unchanged. |
| Test-infrastructure issue | `FinancialInvariantsTest` FI-01 and FI-06 reported 55,000/0 instead of 53,900/500 | These tests called tenant-scoped balance services directly without setting the organization context. Their setup now creates and sets a matching legacy membership; financial assertions were not weakened. |
| Test-infrastructure issue | Seven Clerk auth/webhook errors failed inserting `users.role` | `UserFactory` did not satisfy the schema's required role. The factory now defaults to `staff`; explicit role states still override it. |
| Pre-existing genuine application defect | Manager staff update raised a `TypeError` after its request reached the controller | Eloquent eager-load callbacks received a `HasMany` relation while three callbacks required `Builder`. Their parameter type now accepts Laravel's `Relation` interface; branch and role assertions remain intact. |
| Pre-existing genuine application/security defect | `ClerkOrganizationAuthTest::test_clerk_identity_is_not_linked_to_a_legacy_user_by_email_alone` failed | The Clerk guard linked an identity to an existing local user using email alone. That linking path is removed; existing users are linked by Clerk ID or the explicit demo-link process, not an email match. |
| Test-infrastructure issue | Demo-link dry-run/apply tests encountered multiple legacy institutions | The fixture created a second `is_legacy` organization, while the command correctly requires exactly one WE-INVEST legacy target. The fixture now renames/reuses the migration-created legacy organization. |
| Test-infrastructure issue | KYC draft/submit test reached validation and missed `financial.customerType` and `financial.product` | Updated the stale test payload to the current public request contract; validation requirements were not relaxed. |
| Phase 1 regression | None confirmed | The failed requests were blocked before ledger posting or traced to fixtures and tenancy behavior already present before Phase 1. The focused Phase 1 provisioning and PostgreSQL integrity tests continued to pass. |

All previously failing outcomes now pass. Three original SQLite skips were PostgreSQL-trigger tests and pass on PostgreSQL. The five new concurrency tests intentionally skip on SQLite because SQLite cannot establish the required PostgreSQL lock behavior.

## Verification results

Executed against the normal in-memory SQLite test database and a disposable PostgreSQL 16.15 container bound to loopback only (`127.0.0.1:55434`, database `easy_mfi_phase11`):

| Command / suite | Result |
| --- | --- |
| `php artisan test --compact` (SQLite) | 79 tests: 71 passed, 8 PostgreSQL-only skips, 343 assertions |
| Full suite on PostgreSQL 16 | 79 passed, 360 assertions |
| `AccountingProvisioningTest` on PostgreSQL | 10 passed, 26 assertions |
| `PostgresAccountingConcurrencyTest` on PostgreSQL | 5 passed, 24 assertions |

The eight SQLite skips are the three PostgreSQL trigger/constraint tests and the five process-concurrency tests. The PostgreSQL-only tests exercised the live immutability and deferred-balance triggers, tenant foreign keys, and multi-connection behavior. The isolated database was used only for tests.

## PostgreSQL concurrency evidence

The concurrency suite starts separate PHP worker processes. Each boots a fresh Laravel application and opens an independent PostgreSQL connection; fixture creation and assertions run on the parent connection.

- **Provisioning:** four workers provision the same new organization. The final tenant reaches `ready` with exactly one cloned account/mapping/journal set matching the template.
- **Posting and sequence allocation:** six workers post balanced journals concurrently. All receive distinct, contiguous `JV-2026-000001` through `JV-2026-000006` numbers; each posted entry is balanced.
- **Duplicate event idempotency:** four workers post the same loan-repayment source/event. All return the same journal ID and only one entry exists. PostgreSQL transaction-scoped advisory locking serializes the idempotency key.
- **Simultaneous reversals:** three workers reverse one posted journal. They return one compensating journal; the source is reversed once and posted lines remain balanced.
- **Rollback:** an injected caller failure after a valid journal is created rolls back the journal, lines, and sequence row together.

These are bounded concurrency checks (3–6 workers per operation), not throughput or long-duration stress tests. They verify correctness under overlapping independent connections, not production connection-pool saturation or worker crash recovery.

## Provisioning and currency safeguards

- Registration synchronization is exercised through the controller's organization synchronization seam; success is returned only after accounting readiness is `ready`, and the new organization's currency defaults to `SLSH`.
- Provisioning idempotency, one tenant-owned copy of accounts/mappings/journals, failure rollback, and retry recovery pass in `AccountingProvisioningTest`.
- Two organizations provisioned with `USD` and `SLSH` post with those independent functional currencies; both can allocate the same first journal number without collision, and their periods remain separately owned.
- A functional-currency update after journal activity returns `FUNCTIONAL_CURRENCY_LOCKED`; the existing transaction/base amounts remain byte-for-byte unchanged.
- The test suite continues to verify posting rejection for unready organizations, foreign accounts, no open period, and unsupported mappings. Manual posting also rejects a foreign journal or branch.
- Historical journal amounts, dates, event/source references, and journal numbers were not rewritten by this work.

## Tenant isolation assessment

| Resource | Application/database control reviewed |
| --- | --- |
| Accounts | Posting resolves by active `organization_id`; tenant code uniqueness and composite owner constraints prevent cross-tenant references. Cross-tenant account use is rejected. |
| Journals and numbers | Journal resolution is tenant-scoped; composite constraints bind entries to an organization-owned journal. Sequence keys include organization, journal, type, and year; independent and concurrent number allocation passes. |
| Periods | Posting selects an open period for the active organization and entry date. Period names are tenant-unique, and composite ownership constraints bind entries to the tenant period. |
| Mappings | Event/payment lookup is tenant-scoped. Composite foreign keys bind mapped debit/credit accounts and journal to the same organization; PostgreSQL rejects a foreign account update. |
| Branches | GL validation and posting reject foreign branch IDs. Legacy membership branch IDs are now backfilled from the existing user branch without changing transaction records. |
| Currency | The functional currency is organization-owned, references the shared supported-currency catalog, and cannot change once journal activity exists. Journal currency, FX rate, and base amounts remain historical snapshots. |
| Queries and writes | Clerk claims identify the organization; middleware requires an active membership; scoped `OrganizationContext`, tenant model scopes, explicit service filters, and composite keys provide layered checks. A shared/privileged database connection can still bypass application scopes. |

### PostgreSQL RLS decision

**Decision: defer RLS policy implementation; require a separate design and approval before production.**

The current request path does not establish a transaction-local tenant setting for every query, the repository does not prove the runtime database role is a non-owner/non-bypass role, and background jobs/commands use separate entry paths. Adding policies now could cause false denials or leave session state unsafe under connection reuse. Application scoping is not equivalent to RLS, so this remains an explicit defense-in-depth gap rather than a claim that database isolation is complete.

The separate implementation proposal should:

1. Verify production connection roles and use a non-owner application role without `BYPASSRLS`; retain a separate migration/administration role.
2. Set `app.organization_id` with `SET LOCAL` only after backend authentication and active-membership validation, within a guaranteed transaction lifecycle.
3. Cover all organization-owned tables and define explicit trusted paths for migrations, webhooks, scheduled jobs, exports, and support tooling. Missing context must fail closed.
4. Test cross-tenant SELECT/INSERT/UPDATE/DELETE denial, allowed same-tenant operations, absent context, forged client organization IDs, background-job context, role bypass behavior, rollback, and pooled-connection reuse on PostgreSQL.
5. Roll out first to an isolated staging snapshot, compare RLS results with existing application authorization, and provide a reviewed rollback plan.

Do not implement policies until those application and database-role prerequisites are confirmed.

## Remaining risks and readiness decision

- The PostgreSQL concurrency run is intentionally bounded and should be complemented by production-like load/connection-pool testing before launch.
- RLS has not been implemented. Confirm the deployed DB role and complete the separate RLS proposal/test review.
- The additive membership backfill was validated on disposable SQLite/PostgreSQL databases, not a production snapshot. Review row counts, branch referential integrity, backup/restore, and migration lock duration before any production change.
- The full suite passing is not production approval. No production data, deployment environment, credentials, backups, infrastructure permissions, or operational recovery paths were checked.
- Do not enable financial posting for live tenants until migration review, backup verification, RLS/role decision, accounting sign-off, and explicit deployment approval are complete.

**Final assessment:** Phase 1.1 regression closure and bounded PostgreSQL concurrency validation are complete for this repository state. Production readiness remains **blocked** pending the risks above.
