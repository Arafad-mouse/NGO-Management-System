# EXTERNAL GITHUB RESEARCH — ASHA MFI

Date: 2026-11-27 · Status: evidence-based (source files read, not README claims)

Purpose: map reusable business logic from mature microfinance repositories into ASHA's
Laravel 13 / React 19 / PostgreSQL stack. Port concepts and rules — never lift Java into PHP.

---

## 1. Sources and licensing

| Repository | License | Use for ASHA |
|---|---|---|
| `apache/fineract` (develop) | Apache 2.0 | Primary reference. Permissive — port freely; preserve NOTICE when any non-trivial code is adapted. |
| `apache/fineract-backoffice-ui` | Apache 2.0 | UI/workflow inspiration only. |
| `isaacmain254/open-sacco` | License unclarified | Secondary reference, reimplement-only until license confirmed. Do not copy code. |
| `OpenCBS/OpenCBS-Cloud` | GPL-family | Reimplement-only reference — GPL code cannot be copied into ASHA's codebase. |
| `openMF/community-app` | Apache 2.0, archived | Historical UI reference only. |

---

## 2. Verified findings from Fineract source

All files below were read directly from `apache/fineract@develop`.

### A. General Ledger / Accounting — HIGHEST VALUE

**Files read:**
- `fineract-core/.../accounting/glaccount/domain/GLAccount.java` → table `acc_gl_account`
- `fineract-accounting/.../accounting/journalentry/domain/JournalEntry.java` → table `acc_gl_journal_entry`
- `fineract-accounting/.../producttoaccountmapping/domain/ProductToGLAccountMapping.java` → table `acc_product_mapping`

**`acc_gl_account` columns:** `gl_code` (unique), `name`, `parent_id` (self-FK),
`hierarchy` (materialized path `.parentid.childid.`), `classification_enum` (asset/liability/equity/income/expense),
`account_usage` (`HEADER` = non-postable grouping node, `DETAIL` = postable leaf), `disabled`,
`manual_journal_entries_allowed`, `tag_id`, `description`.

**Port to ASHA:** our `chart_of_accounts` gains `usage enum(header|detail)` — only `detail`
accounts accept journal lines; `manual_entries_allowed` flag separates system accounts from
bookable ones; keep our `parent_id` + add Fineract's materialized `hierarchy` path (cheap
report rollups: `WHERE hierarchy LIKE '.3.%'`).

**`acc_gl_journal_entry` columns:** `office_id`, `account_id`, `currency_code`, `transaction_id`
(string grouping key), `type_enum` (DEBIT|CREDIT), `amount` (always positive), `reversal_id`
(self-FK), `reversed` bool, `manual_entry` bool, `entity_type_enum` + `entity_id`
(polymorphic source link), `loan_transaction_id`/`savings_transaction_id`, `ref_num`,
`entry_date`, `submitted_on_date`.

**Key design difference:** Fineract journals are *single-row legs* grouped by `transaction_id` —
balance is a service-layer convention, not a DB invariant. ASHA's approved design
(`journal_entries` header + `journal_lines` legs + Postgres trigger enforcing balance and
immutability) is strictly stronger. Keep ours; adopt their column set:
`manual_entry` flag, `ref_num`, `entity_type/entity_id` (≈ our `source_type/source_id`),
`reversed` + `reversal_id` (≈ our `reverses_id` + mirror journal).

**`acc_product_mapping` — the pattern worth stealing most:**
unique key `(product_id, product_type, financial_account_type, payment_type, charge_id)` → `gl_account_id`.
Postings are *resolved from configuration*, not hardcoded — the same "repay loan" event
posts to different accounts for different products/payment rails.

**Port to ASHA:** new table `account_mappings (key, account_id, payment_method null, unique(key, payment_method))`
with keys like `loan.disbursement.principal`, `loan.repayment.principal`, `savings.deposit`,
`savings.withdrawal`, `cash.transfer.in_transit`, `cash.over_short`, `fx.gain_loss`.
`PostingService` resolves accounts by key at post time; seeded alongside the CoA.
Removes every hardcoded account ID from services and makes the posting matrix admin-configurable.

**Business rules observed:** reversals never delete — they flag `reversed` and write a mirror
entry referencing `reversal_id`; `entity_type/entity_id` gives every posting a traceable
business source; `manual_entry` separates system-generated from staff journals.

### B. Loan status lifecycle

**File read:** `fineract-core/.../portfolio/loanaccount/domain/LoanStatus.java`

State flow (integer codes with gaps): `SUBMITTED_AND_PENDING_APPROVAL(100) → APPROVED(200) →
ACTIVE(300)`; exits: `WITHDRAWN_BY_CLIENT(400)`, `REJECTED(500)`; closures:
`CLOSED_OBLIGATIONS_MET(600)`, `CLOSED_WRITTEN_OFF(601)`, `CLOSED_RESCHEDULE(602)`; `OVERPAID(700)`.

**Port to ASHA:** state names map cleanly onto our approved machine
(`submitted→approved→active/completed`). Two additions worth taking beyond the plan:
`withdrawn` (client-side cancel before disbursement) and `written_off` (distinct from
`completed` — needed for honest portfolio reports). Fineract has **no separate disbursement
status** — disbursement is a transaction that flips approved→active. Our reviewer-mandated
`pending→approved→executed→settled` disbursement record is *stricter* than Fineract; keep it
as the disbursement entity's own lifecycle, not a loan status.

### C. Disbursement records

**File read:** `fineract-loan/.../domain/LoanDisbursementDetails.java` → table `m_loan_disbursement_detail`

Columns: `loan_id`, `expected_disburse_date`, `disbursedon_date` (actual), `principal`,
`net_disbursal_amount`, `is_reversed`. One loan → many tranche rows.

**Port to ASHA:** add `expected_date`, `actual_date`, `net_disbursal_amount` to our
`disbursements` table (net = principal minus charges deducted at source — common MFI pattern).
`is_reversed` flag + compensating journal matches our reversal rule. Multi-tranche support
comes free from a separate disbursements table — cap Σ disbursed ≤ approved principal in
`DisbursementService`.

### D. Guarantors

**File read:** `fineract-loan/.../guarantor/domain/Guarantor.java` → table `m_guarantor`
(plus `GuarantorFundingDetails` — read partially)

Model: guarantor record attaches **per loan**, not standalone. `type_enum` =
`CUSTOMER | STAFF | GROUP | EXTERNAL`; `entity_id` is a polymorphic link when the guarantor
is an existing client/staff/group; `EXTERNAL` guarantors carry inline KYC fields
(name, dob, address, phones); `client_reln_cv_id` = relationship code; `is_active` flag;
`GuarantorFundingDetails` ties the guarantee to a funding account — **a pledge of the
guarantor's own deposit** (guarantee secured by savings lien).

**Port to ASHA (revised from approved plan):**
- Keep a standalone `guarantors` table BUT add `type(existing_customer|staff|external)` +
  `entity_id` — lets an ASHA customer or staff member guarantee without duplicating their KYC.
- `loan_guarantors` gains `relationship` code + `funding_savings_account_id` (nullable) —
  savings-lien-backed guarantees reuse the existing savings_accounts table; the lien freezes
  `guaranteed_amount` of the guarantor's balance until release.
- Exposure calc = Σ active `loan_guarantors.guaranteed_amount` per guarantor (verified pattern).

### E. Collateral

Not deep-read this session (Fineract: `m_loan_collateral`, `m_collateral` +
`loan_collateral_management`). Planned ASHA design already covers registration/valuation/
allocation/release; study Fineract's `Collaterals` write service during Phase 5 for
release-on-closure edge cases. Flagged as needs-verification, not evidence.

### F. Teller / cash management

**Verified location:** `fineract-branch/.../organisation/teller/` — domain `Teller`, `Cashier`;
`CashierTransactionDataValidator` enforces cashier-within-teller date ranges and
`CashierInsufficientAmount` checks; `TellerManagementRead/WritePlatformService` drive ops.

Model: `Teller` = branch-level vault/desk; `Cashier` = a staff member *allocated a till inside
a teller for a date range* with a float. Cash moves teller→cashier (allocate), cashier→teller
(settle), with insufficient-amount guards.

**Port to ASHA:** this validates the approved `cashboxes` design almost exactly —
`hq_vault|branch_vault` ≈ Teller, `teller` cashbox + `custodian_id` ≈ Cashier allocation.
Add to our schema: `cashbox_custody` (cashbox_id, custodian_id, allocated_from, allocated_to,
opening_float) — Fineract's date-ranged allocation is the part our plan lacked.

### G. Maker-checker

Fineract implements it at the *command* level — every mutating command is serialized,
audited, and can route through a checker queue before execution
(`infrastructure/commands` + `m_command_source` family). Not deep-read this session —
design-level citation only. ASHA's lighter approach (per-entity status columns +
`requested_by/approved_by` + DB check constraints) covers our 4-role scope; adopt
Fineract's command-audit idea only inside `audit_logs` (already structured for it).

### H. Back-office UI

`fineract-backoffice-ui` — patterns to borrow, not screens to copy:
- **Checker inbox**: one queue listing all pending approvals across entity types.
- **Loan detail tabs**: schedule | transactions | charges | guarantors | collateral | audit trail.
- **Teller/cashier screens**: allocate/settle cash as first-class operations.
- **Accounting screens**: CoA tree (uses the `hierarchy` path), journal entry search by `transaction_id`, manual journal form.
- Apply to ASHA pages: approval queue page, loan detail tabs (replaces dead guarantor fields),
cashbox ops page, GL report pages.

---

## 3. Source-to-ASHA mapping matrix

| Fineract concept | Source evidence | ASHA target | Action |
|---|---|---|---|
| CoA hierarchy + usage | `GLAccount.java` | `chart_of_accounts` + `usage`, `hierarchy` | **Port & adapt** |
| Journal leg rows | `JournalEntry.java` | `journal_entries`+`journal_lines` | **Reimplement** (stronger: header/lines + DB trigger) |
| Product→GL mapping | `acc_product_mapping` | `account_mappings` config table | **Port & adapt** — highest leverage |
| Reversal semantics | `reversed`, `reversal_id` | mirror journal + `reverses_id` | **Reuse directly** (same pattern) |
| Loan status flow | `LoanStatus.java` | `loans.status` enum + workflow service | **Port & adapt** (+`withdrawn`, `written_off`) |
| Disbursement tranches | `m_loan_disbursement_detail` | `disbursements` + `net_disbursal_amount` | **Port & adapt** |
| Guarantor types/entity link | `Guarantor.java` | `guarantors.type` + `entity_id`, relationship code | **Port & adapt** |
| Savings-lien guarantee | `GuarantorFundingDetails` | `loan_guarantors.funding_savings_account_id` | **Port & adapt** — reuses ASHA savings |
| Teller/cashier allocation | `fineract-branch/.../teller/` | `cashboxes` + `cashbox_custody` | **Port & adapt** |
| Command-level maker-checker | `infrastructure/commands` (design-level) | per-entity maker≠checker + audit_logs | **Reimplement** (simpler) |
| Java codebase, Spring, multi-tenant | whole repo | — | **Do not use** |
| Community-app UI | archived repo | — | **Do not use** |
| Open SACCO / OpenCBS | licensing/copyleft | — | **Reimplement only** |

## 4. Schema deltas vs approved plan (v2)

Changes the Fineract evidence makes to the approved ERD:

```
chart_of_accounts  + usage enum(header|detail), hierarchy varchar materialized path,
                     manual_entries_allowed bool, tag_id nullable
journal_entries    + manual_entry bool, ref_num
account_mappings   NEW: key varchar, account_id→CoA, payment_method null,
                     unique(key, payment_method)
disbursements      + expected_date, actual_date, net_disbursal_amount
guarantors         + type(existing_customer|staff|external), entity_id null
loan_guarantors    + relationship varchar, funding_savings_account_id→savings_accounts null
cashbox_custody    NEW: cashbox_id, custodian_id→users, allocated_from, allocated_to, opening_float
loans.status       + withdrawn, written_off
```

## 5. Prioritized roadmap (unchanged gates, informed by evidence)

- **P0 Security** — as approved; note Fineract also audits commands, so extend `audit_logs`
  coverage during P0 rather than retrofitting.
- **P1 GL** — build with `usage`/`hierarchy`/`manual_entries_allowed` + `account_mappings`
  from day one; the mapping table is the difference between a ledger and an accounting engine.
- **P2 Cashbox** — add `cashbox_custody` (Fineract cashier allocation pattern).
- **P3 Loan workflow** — adopt Fineract status names incl. `withdrawn`/`written_off`.
- **P4 Disbursement** — `expected/actual` dates + `net_disbursal_amount`; keep our stricter
  execute/settle split.
- **P5 Guarantor/collateral** — guarantor `type`/`entity_id` + savings-lien funding;
  re-verify `m_collateral` source during implementation.
- **P6 Migration** — unchanged (independent reconciliation → Suspense account).

## 6. What was NOT verified this session

- `JournalEntryWritePlatformService` internals (posting orchestration) — fetch during P1.
- `m_collateral` schema — fetch during P5.
- Fineract maker-checker command internals — design-level only.
- Open SACCO license status — confirm before any reuse.
- Fineract accounting-period/closing mechanics — fetch during P1.
