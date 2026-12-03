# Phase 1 — Multi-Tenant General Ledger Foundation

## 1. Existing architecture

Easy MFI already has a central event-driven `PostingService` used by loan, collection, savings, manual GL, and reversal workflows. It posts balanced transaction-currency and functional-currency lines, snapshots FX rates, uses source/event idempotency, and creates compensating reversals. PostgreSQL migrations also define deferred balance triggers and posted-entry immutability.

Before this phase, GL rows had organization IDs but account codes, period names, mapping keys, and journal numbers were globally unique. Functional currency came from a global `currencies.is_functional` flag. Organization onboarding did not provision a tenant GL, and there was no journal configuration entity.

The implementation preserves the posting gateway and existing event rules. New tenants copy the current legacy organization's CoA, mappings, and period configuration; they do not share its account IDs.

## 2. Database constraint changes

Migration `2026_11_29_195202_strengthen_multi_tenant_accounting_foundation.php`:

- Replaces global account-code, period-name, event/payment-mapping, and journal-number uniqueness with organization-scoped composite indexes.
- Makes GL `organization_id` columns non-null after checking existing rows.
- Adds `journals`, plus `journal_id` on mappings and entries.
- Adds composite foreign keys preventing cross-organization account, journal, period, parent-account, reversal, branch, and journal-line references.
- Expands organization functional-currency storage to five characters (the existing `SLSH` currency is four).
- Backfills default journal associations and namespaced sequence high-water marks without changing posted amounts, dates, source references, or existing journal numbers.
- Checks candidate key collisions before adding tenant indexes. A collision aborts the migration with up to 20 conflicting key groups in the error text; migration changes run transactionally on PostgreSQL.

The earlier GL migration now installs its amount-XOR check only on PostgreSQL. SQLite cannot `ALTER TABLE ... ADD CONSTRAINT`; SQLite therefore remains a fast application-behavior test backend, not proof of the PostgreSQL database controls.

## 3. Provisioning architecture

`AccountingProvisioningService::provision()` is the single provisioning entry point. It locks the organization, then transactionally:

1. Validates or defaults the functional currency.
2. Creates the `JV`, `CASH`, `BANK`, and `MOB` journals.
3. Copies missing CoA rows while remapping each parent to that tenant's account ID.
4. Copies missing periods and event/payment mappings while remapping account IDs.
5. Associates existing tenant entries with the general journal and initializes journal sequence counters from existing numbers.
6. Ensures an open current-year period exists and validates the resulting environment before setting readiness to `ready`.

Existing tenant-specific accounts, periods, mappings, and journal numbers are retained. `insertOrIgnore` plus organization-scoped keys makes provisioning repeatable; a failure rolls back the entire accounting setup.

Organization synchronization and Clerk organization webhooks both invoke the service. The service is not called from loan, collection, savings, or reversal code; those flows continue using the shared `PostingService`.

## 4. Accounting readiness lifecycle

`organizations.accounting_status` supports `pending`, `provisioning`, `ready`, and `failed`.

- Newly inserted organizations default to `pending`.
- Provisioning writes `provisioning` inside the same transaction as the accounting setup; other transactions cannot observe a partially provisioned state.
- Successful validation commits `ready`.
- A failed attempt rolls back all accounting inserts and records `failed` outside the provisioning transaction. Onboarding/webhook retries may run provisioning again.
- `PostingService` rejects writes unless the trusted organization is active and ready. It also requires an open period covering the entry date.
- Missing request organization context fails closed in production. The legacy-organization fallback exists only in the test environment for existing direct-service tests.

## 5. Functional currency

`organizations.primary_currency` is now required, defaults to `SLSH`, and references the shared currency catalog. Existing organizations keep a valid configured value; previously unset organizations receive the current approved default, `SLSH`. The old global `currencies.is_functional` column remains for compatibility but is no longer used by posting.

An organization may select another catalog currency before its first journal entry. The API rejects changing it once any journal exists. Each journal continues storing transaction currency, the functional-currency FX rate snapshot, and base amounts; historical balances are not recalculated.

The catalog currently seeds `SLSH` and `USD`; additional supported currency codes must be added to `currencies` before tenants can select them. This phase does not implement FX revaluation.

## 6. Accounting periods

Periods remain annual, tenant-owned records. Provisioning copies the existing period configuration without changing existing periods, then creates an open calendar-year period if no open period covers today. Posting selects an open period belonging to the active organization and covering the entry date; a closed or foreign-organization period cannot be selected.

Period close/reopen permissions, lock dates, overlap administration, and close audit history remain Phase 3 work.

## 7. Journals and sequences

The phase introduces four default journals per organization:

- `JV` — general/manual and non-cash events.
- `CASH` — cash payments.
- `BANK` — bank payments.
- `MOB` — mobile-money payments.

Mappings determine the journal for event postings; manual entries default to `JV`, and reversals retain the original journal. Existing journal numbers are preserved. New numbers retain the existing `CODE-YYYY-NNNNNN` shape.

`SequenceService` remains the allocator. Journal counter keys include organization ID, journal ID, sequence type (`journal_number`), and year, so row locks serialize allocation without coupling tenants. Other operational sequences (loan/customer/receipt IDs) remain unchanged and are outside this accounting-sequence change.

## 8. PostgreSQL integrity tests

Phase 1.1 results and the original failure classifications are recorded in `PHASE-1.1-STABILIZATION.md`. Current validation against a disposable PostgreSQL 16 container (`easy_mfi_phase11`, loopback-only port `55434`):

- Full suite: 79 passed, 360 assertions.
- `AccountingProvisioningTest`: 10 passed, 26 assertions.
- `PostgresAccountingConcurrencyTest`: 5 passed, 24 assertions using separate PHP worker processes and PostgreSQL connections.
- The PostgreSQL tests exercise deferred balance enforcement, posted-journal immutability, cross-tenant mapping rejection, repeated/concurrent provisioning, concurrent numbering and posting, concurrent idempotent events, simultaneous reversals, and rollback after a posted entry is followed by a caller failure.
- SQLite full suite: 71 passed, 8 skipped. Three skips are PostgreSQL trigger/constraint checks; five are the process-concurrency tests, which require PostgreSQL.
- The standalone Clerk demo-link command intentionally refuses PostgreSQL when `APP_ENV=testing`; its tests assert that fail-closed behavior on PostgreSQL and its dry-run/apply behavior on in-memory SQLite.

To run the PostgreSQL-only cases locally, use an isolated test database and override the PHPUnit SQLite defaults, for example:

```sh
DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55434 \
DB_DATABASE=easy_mfi_phase11 DB_USERNAME=postgres DB_PASSWORD='' \
vendor/bin/phpunit tests/Feature/AccountingProvisioningTest.php
```

Do not point this command at a development or production database; the suite uses `RefreshDatabase`.

## 9. Tenant isolation and database security

Application isolation uses the authenticated organization middleware and scoped `OrganizationContext`; tenant models apply the organization global scope. `PostingService` additionally supplies explicit organization filters for account mappings, periods, FX rates, accounts, journals, and idempotency lookups. GL API validation scopes account, parent-account, and branch references to that organization. A new additive membership backfill populates missing legacy branch assignments from the existing user record; it does not alter any financial rows.

Composite foreign keys and non-null tenant IDs provide database-level ownership integrity for accounting records. Posting resolves tenant-owned accounts, journal, open period, mappings, functional currency and sequence; branch IDs are checked against the active organization. Concurrent tests verify that sequence counters do not collide and that posted journals remain balanced. These controls complement application scoping; they do not replace authorization.

RLS remains deferred. The repository does not establish a transaction-local tenant setting for every query, and the effective production database role/bypass privileges were not verified. Enabling policies now could either reject valid requests or rely on stale pooled-session state. A separate proposal and rollout should first define a non-owner application role, `SET LOCAL` lifecycle, background-job context, and policies, then test absent-context denial, cross-tenant read/write isolation, and connection reuse. The detailed decision and test plan are in the Phase 1.1 report.

Reversal requests use polymorphic targets and do not yet have a composite target foreign key. Their controller/service authorization remains important. The sequence table is also generic; journal ownership is encoded in its key rather than normalized into separate tenant/journal columns.

## 10. Migration and rollback strategy

The migration is additive and preserves financial values. It assigns a journal ID to historical entries and expands their organization-specific relational constraints but does not renumber or rewrite accounting amounts. The migration fails on null tenant IDs or key collisions rather than silently deduplicating records.

The migration intentionally refuses `down()`: after tenant-specific duplicate account codes and period names are allowed, restoring global uniqueness may be impossible. Rollback must be a reviewed forward migration or a verified restore from backup, not `migrate:rollback` after tenant activation.

Production rollout remains unperformed. Before deployment, review the migration against a production snapshot, verify a restorable backup, inspect the collision report, and obtain explicit deployment approval.

## 11. Files changed

- `app/Services/AccountingProvisioningService.php`
- `app/Services/PostingService.php`
- `app/Models/Organization.php`, `Journal.php`, `JournalEntry.php`, `JournalLine.php`, `AccountMapping.php`, `FxRate.php`
- `app/Http/Controllers/Api/V1/OrganizationController.php`
- `app/Http/Controllers/Api/V1/ClerkWebhookController.php`
- `app/Http/Controllers/Api/V1/GlController.php`
- `database/migrations/2026_11_27_000002_phase1_gl.php`
- `database/migrations/2026_11_29_195202_strengthen_multi_tenant_accounting_foundation.php`
- `tests/Feature/AccountingProvisioningTest.php`
- Phase 1.1 regression fixes and validation are listed in `PHASE-1.1-STABILIZATION.md`.

## 12. Remaining risks and postponed scope

- New tenant defaults are copied from the legacy organization's live chart/mappings/periods. A reviewed, versioned accounting template should replace that source before institutions need independently governed templates.
- The schema migration invokes the provisioning service to backfill existing organizations. Keep that service behavior compatible with fresh migration replay, or replace this one-time call with a frozen data-migration implementation before materially changing its provisioning semantics.
- The default currency is `SLSH`; onboarding does not yet force an explicit currency choice. The catalog must be maintained as additional markets are onboarded.
- PostgreSQL concurrency validation is bounded to a small process batch; it is not a soak/load test and does not validate production connection-pool behavior.
- RLS has not been implemented. Verify production DB roles, review the separate RLS proposal, and complete migration/backup review before deployment approval.
- Period close/reopen, reconciliations, partner references, Islamic contract engines, Ijara assets, configurable templates, and production deployment remain out of scope.
