# Development Review Log — Easy MFI System

Purpose: running implementation record for external architecture/compliance review (ChatGPT Easy MFI Project).
Each entry records what was implemented, evidence, known gaps, and open review questions. Newest entries first.

Reviewer guidance: distinguish implemented vs planned. Flag anything claimed without evidence. Check against the Easy MFI project spec (Islamic finance engines, multi-tenancy, accounting-first sequencing, financial integrity rules).

---

## Entry 002 — 2026-12-03 — Agent 01: Genuine Murabaha lifecycle + release security gates + accounting hardening

**Source ref:** branch `agent-01/murabaha-lifecycle` — PR review status: **AWAITING_CHATGPT_REVIEW**

### Implemented (claimed, with evidence location)

**Genuine Murabaha lifecycle** — replaces the prior cash-loan-shaped disbursement:
- `murabaha_procurements` table: supplier, invoice, purchase cost, settlement reference, ownership/possession evidence (JSON document maps), verification metadata. Born with FORCE RLS tenant policy.
- Supplier settlement at disbursement execution — cash moves to the supplier, never the customer; `Dr Murabaha Inventory / Cr Cash` (`murabaha_asset_purchase` event).
- Ownership + possession verification gate (`MurabahaLifecycleService::verifyOwnership`) — evidence required; verifier ≠ purchase recorder (maker-checker).
- Sale execution (`executeSale`) blocked until ownership verified; freezes contract price into receivable; `Dr Murabaha Receivables / Cr Inventory` (cost) + `Dr Murabaha Receivables / Cr Deferred Murabaha Profit` (profit) as two configurable two-leg events.
- Cent-exact round-half-up installment schedules: 2240/12 → 11 × 186.67 + final 186.63 = exactly 2240.00 (previously whole-dollar floor distorted finals by dollars).
- Murabaha collections post `murabaha_repayment` + `murabaha_profit_recognition` — never conventional loan accounts. Proportional-to-paid deferred profit recognition policy (documented; institutional policy review required).

**Release security gates** (`ReleaseSecurityGate`):
- Per-org per-product config `requires_guarantor` / `requires_collateral`; absent = not required (documented opt-in posture).
- Guarantor chain: accepted application link + verified same-org guarantor + verified currency-matching assessment + **approved unexpired guarantee agreement bound to the contract**.
- Collateral chain: accepted link + verified valuation + no unresolved disclosed lien + **active pledge to the contract**; exclusive active pledge enforcement; new `lien_status` on assets.
- Enforced at disbursement authorize AND execute, and again at sale execution.

**Accounting hardening** (prior milestone, first time committed): 4dp precision, manual journal lifecycle, fiscal periods, balance projections, RLS on 42 tenant-owned tables, restricted-role isolation proofs.

**Clerk auth loop fix**: dev-only loopback azp relaxation, production strictness proven by forced-environment regression tests.

### Verification evidence
- `php artisan test` sqlite: 163 tests passing (28 pg-only skips).
- `DB_CONNECTION=pgsql php artisan test`: **163/163 passing** including RLS isolation through restricted role.
- `tests/Feature/MurabahaLifecycleTest.php` — Aisha (guarantor, $2,000/12mo) and Hamda (collateral, $3,000/12mo) complete journeys; missing-evidence and double-sale negatives; collection/idempotency proof.
- `tests/Feature/ReleaseSecurityGateTest.php` — 14 proofs including unsigned agreement, unpledged collateral, cross-org fabrication, maker-checker.
- Pint clean.

### Known gaps / open concerns
- **Guarantee agreement artifact**: the agreement record binds to the contract, but the signed-document upload flow is inherited from the loan-centric guarantee module — consent evidence handling unchanged.
- **Frontend**: contract/procurement state is exposed via API (`murabahaProcurement` relation on contract show) but dedicated murabaha operations screens are NOT built — staff visibility is API-level only.
- **Profit recognition policy** is proportional-to-collections; institutional/Sharia-approved recognition policy must be configured before production.
- **Ijara/Musharaka** remain schedule-only/intake-only — out of scope for this phase.
- Early settlement and reversal paths are inherited from the loan engine — murabaha-specific reversal testing not yet written.
- Swept into this branch: previously uncommitted operations-module foundation work (financing applications/contracts/disbursements) that the lifecycle depends on — ownership coordination question for the project owner.

### Questions for reviewer
1. Is the two-event decomposition of the sale posting (cost + profit as separate balanced journals) acceptable, or must the sale be a single three-leg journal?
2. Is requiring the guarantee agreement/pledge at disbursement authorization (before supplier payment) the correct ordering, or should binding be required only at sale execution?
3. Should pledged-but-not-yet-active collateral be releasable if the sale never executes (currently no automatic release path)?

---

## Entry 001 — 2026-12-03 — Baseline: SaaS foundation + financing modules

**Source ref:** `eb0d52e` — "Clerk multi-tenant SaaS foundation + guarantor, collateral & financing modules"

### Implemented (claimed, with evidence location)
- Clerk authentication + organization-based multi-tenancy foundation (`docs/CLERK_TENANCY.md`, backend middleware).
- Rebrand ASHA → Easy MFI System; ASHA remains a tenant identity (commit `3ce5d05`).
- Rayah design system applied; grouped SaaS sidebar navigation (commits `0e52549`, `85f74d8`).
- Admin Reports Center, Org Settings, Staff Portal, Customer Self-Service Portal, central React Router (per `docs/16-progress-tracker.md`, Phases 6–10 marked done).
- Guarantor, collateral and financing modules (commit `eb0d52e`).
- Payment modes: Cash, eDahab, Zaad, Premier Wallet (commit `079c10c`).
- Docker/Dokploy deployment config (commit `110ec2a`).
- Documentation suite: `docs/` — architecture, database design, API spec (`openapi.yaml`), security, financial invariants, authorization, testing.

### Verification status
- `tsc -b` and `vite build` reported passing (per progress tracker) — as of the tracker date, not re-verified at this entry.
- **Not verified:** backend test suite status, RLS enforcement in PostgreSQL, double-entry posting invariants under test.

### Known gaps / open concerns
- 97 uncommitted modified files in working tree at time of writing — working state is ahead of `eb0d52e`; this log entry reflects committed state only.
- Spec requires accounting engine (GL, double-entry, immutable journals) **before** Murabaha/Ijara/Musharaka product engines — sequencing compliance needs review.
- Islamic finance engines: modules exist as "financing" but distinct Murabaha/Ijara/Musharaka contract lifecycles (asset ownership evidence, profit disclosure, lease schedules, partnership shares) not yet demonstrated as separate engines.
- Known authorization and financial-control gaps inherited from ASHA foundation — resolution status per `docs/CODEBASE_AUDIT.md` needs re-check.
- No automated tenant-isolation or financial-invariant test evidence linked yet.

### Questions for reviewer
1. Does the current module structure satisfy the accounting-first sequencing requirement, or must GL hardening precede further product work?
2. What evidence standard should each future entry carry (test output, migration list, API contract diff)?
