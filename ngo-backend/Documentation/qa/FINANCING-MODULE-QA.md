# Easy MFI — Financing Module QA Report

Date: 2026-12-01 · Environment: local dev (`easy_mfi` PostgreSQL, backend :8000, frontend :5175)
Method: Playwright MCP browser automation + Laravel API testing (Sanctum) + direct DB verification.
Test tenants: Legacy institution (org 1, QA users) and We-Invest (org 2, read-only checks).

## 1. Feature Inventory

| Feature | Status |
|---|---|
| Financing Applications (list/create/edit/submit) | Implemented |
| Application Submission (KYC, product policy, payload, docs gates) | Implemented |
| Application Review (start_review / return / approve / reject / cancel) | Implemented |
| Credit Assessment (income/expense/obligation fields + notes) | Implemented (data capture; no scoring engine — none claimed) |
| Guarantors (profile → assessment → KYC consent → verify loop) | Implemented |
| Collateral (documents → verify → available → pledge links) | Implemented |
| Approvals (queue, filters, maker-checker decision audit) | Implemented |
| Financing Records (Loans: schedule, installments, GL posting) | Implemented (conventional weekly loan engine; separate from Islamic products) |
| Branch Restrictions (role-scoped queries + assertBranchAccess) | Implemented (single-branch test org limited live coverage) |
| Financing Product Configuration (org settings policy: enable/types/min-max/required docs) | Implemented |
| Murabaha Workflow | Partially implemented (application payload + policy only; no sale-agreement/contract lifecycle) |
| Ijara Workflow | Partially implemented (same — payload validation only) |
| Musharaka Workflow | Partially implemented (same — payload validation only) |

## 2. Test Results

API suite (curl, Sanctum personas: staff maker, manager approver, admin, second admin):

- Application create: valid 201; invalid product 422; negative amount 422; unsupported currency 422; missing product payload 422; cross-org customer 422; unauthenticated 401. PASS
- Lifecycle: draft → submit → resubmit-after-return → approve/reject with required notes; invalid transitions 409; edit locked outside draft/returned 409. PASS
- Maker-checker: staff blocked from decision endpoints (403 role); submitter/creator cannot approve own application (403, verified for staff- and admin-created apps); second approver succeeds. PASS
- Guarantor lifecycle: create → draft assessment via profile update → submit (KYC consent) → pending_verification → requires_additional_information loop → verified. Self-review blocked (403). PASS
- Collateral lifecycle: encrypted document upload → submit → pending_verification → available; attach to application; link review accepted under review. PASS
- Tenant isolation: org-1 users receive 404 on org-2 application GET/PUT/decision; sanctum auth is pinned to the legacy org (`LEGACY_MEMBERSHIP_REQUIRED` for org-2 users). PASS
- Financial integrity: loan disbursement posts two balanced journal entries atomically (`loan_disbursement` Dr 1000/Cr 1000, `service_charge_at_disbursement` Dr 100/Cr 100, status posted, org-scoped numbering). Application approval creates NO journal/loan — verified. PASS
- Documents: encrypted at rest, authenticated download returns decrypted file, wrong-app binding 404, unauthenticated 401. PASS

UI suite (Playwright MCP, legacy-login personas):

- Applications list: renders live data, summary cards, filters, 5 rows. PASS (after fix #1)
- Approvals queue: Awaiting/Under review/All open tabs, decision dialog, Start review → under_review, Under review → Approve → approved. PASS (after fix #2)
- Detail page: status, product, customer/KYC, branch, officer, dates, creator/submitter, tabs. PASS
- Wizard: stepper, real branch/staff/customer options. PASS
- Role guards: staff redirected /admin/* → /staff/dashboard; staff list works. Manager reaches /admin portal and approves (after fix #3). PASS
- Console: 0 errors across all tested pages. PASS

## 3. Bugs Found and Fixed

| ID | Sev | Bug | Fix |
|---|---|---|---|
| QA-01 | P2 | Branch filter dropdowns showed hardcoded demo branches (Dhaka Central, Mirpur, Uttara, Narayanganj) after any page reload — `useBranchStore` resets to seed data and nothing refetches on mount | `AppLayout` refetches live branches on mount when a live session exists (`src/components/layout/AppLayout.tsx`) |
| QA-02 | P2 | Approvals "Awaiting" tab hid `resubmitted` applications while the "Awaiting Approval" stat counted them — queue showed "clear" with 1 awaiting | Client-side filter now maps Awaiting → submitted+resubmitted (`src/pages/admin/ApprovalsPage.tsx`) |
| QA-03 | P1 | `manager` role completely locked out of the frontend: no route group allowed it, login redirect sent managers to the customer portal, ProtectedLayout bounced them | Admin route group now allows `["admin","manager"]`; login + root redirects treat manager as admin portal (`src/App.tsx`, `src/pages/auth/LoginPage.tsx`) |

## 4. Open Findings (not fixed)

| ID | Sev | Finding |
|---|---|---|
| QA-04 | P3 | `GET /financing-applications?branch_id=<invalid>` returns 404 with empty message instead of an empty filtered list (assertBranchAccess aborts). Cosmetic API quirk. |
| QA-05 | P3 | Legacy login page footer says "Live MySQL Connected" — the dev DB is PostgreSQL. Cosmetic label. |
| QA-06 | P3 | Manager role sees no branch filter on Approvals (filter is `role === "admin"` only); managers are branch-scoped server-side anyway. |
| QA-07 | P2 | No frontend/e2e test infrastructure exists (no vitest, no Playwright config). All verification was manual/live. Automated regression coverage recommended before production. |
| QA-08 | Info | Dev DB had pending migrations (`strengthen_multi_tenant_accounting_foundation`, `backfill_legacy_membership_branch_assignments`); applied during QA. |

## 5. Security Findings

- Tenant isolation verified at API level (404 cross-tenant on all verbs tested).
- Sanctum password auth is structurally pinned to the legacy tenant — We-Invest data requires Clerk JWT.
- Maker-checker enforced server-side; UI exposes decisions only to admin/manager.
- Documents encrypted at rest (Laravel Crypt), served only through authenticated, org+application-scoped endpoints.
- Branch scoping enforced via `assertBranchAccess` + role-scoped queries; live multi-branch verification limited by single-branch test org.

## 6. Financial Integrity Findings

- Double-entry postings verified balanced with correct tenant/journal numbering.
- Loan creation is atomic (loan + 50-week schedule + two GL events in one transaction).
- Application approval explicitly does not create contracts or postings (documented in UI and verified — no journal/loan rows created).
- Idempotency/reversal coverage exists from Phase 1.1 backend tests (not re-run here).

## 7. Remaining Blockers / Limitations

- Only one branch exists in the test org — multi-branch filtering and branch-restricted user isolation verified by code review, not live data.
- We-Invest (Clerk) tenant flows could not be exercised via password auth; clerk-path tenant isolation relies on middleware review + Phase 1 tests.
- Murabaha/Ijara/Musharaka contract lifecycles (sale agreements, leases, partnership settlements) are not implemented — out of scope for this module's current phase.
- No automated e2e suite exists (QA-07).

## 8. Production Readiness

The financing application → review → maker-checker approval lifecycle is functionally sound and now usable by all intended roles (admin, manager, staff). Critical fixes QA-01..QA-03 were required for correct operation. Before production: resolve QA-07 (automated regression coverage), run multi-branch tenant tests, and complete the Islamic contract engines (Phase 5) before claiming product-level financing support.
