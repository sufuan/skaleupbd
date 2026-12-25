# Finance Module Program Progress

**Branch:** `ui-redesign`  
**Program Prompt:** `docs/finance/FIN_PROMPT.md`  
**Audit Source:** `docs/finance/FORENSIC_AUDIT.md`  

## First Session Bootstrap
- [x] Pull `origin ui-redesign` and confirm working tree state
- [x] Confirm `.github/workflows/deploy.yml` only deploys on `main` (never `ui-redesign`)
- [x] Save prompt verbatim to `docs/finance/FIN_PROMPT.md`
- [x] Verify `docs/finance/FORENSIC_AUDIT.md` exists in repo
- [x] Create `docs/finance/FIN_PROGRESS.md` and `docs/finance/FIN_LOG.md`

## Step 0: Re-verification, UI Kit Feasibility, Safety Net and Design
- [x] `0.1` Baseline: tag `fin-baseline`, run full PHPUnit, `npm run build`, JS tests, `ai:eval --validate` -> `docs/finance/BASELINE.md`
- [x] `0.2` Re-verify every finding in `FORENSIC_AUDIT.md` -> `docs/finance/VERIFICATION_TABLE.md`
- [x] `0.3` shadcn/ui feasibility audit (read-only) -> `docs/finance/UI_KIT.md`
- [x] `0.4` Complete money-flow inventory (all 22+ money/value events) -> included in `docs/finance/FINANCE_DESIGN.md`
- [x] `0.5` Write `docs/finance/FINANCE_DESIGN.md` (sections a-p + open questions for owner)
- [x] `0.6` Add green characterization tests (`tests/Feature/FinanceStep0CharacterizationTest.php`)
- [x] `0.7` Write `docs/finance/GATE_STEP_0.md`, tag `fin-step-0-done`, push `origin ui-redesign`, report and STOP

## Step 1: Ledger Engine (Backend Only)
- [x] `1.1` P0-1 / P0-2: `FinanceAccount::balance()` and `cashflow()` running balance
- [x] `1.2` P0-3: Strict validation for deposit, withdrawal, transfer, and all manual entries
- [x] `1.3` P0-4: `FinanceService::void()` row lock, month-lock, business-scoped pair, system-lock
- [x] `1.4` Entry source protection (manual edit/void only; system sources read-only)
- [x] `1.5` Additive migrations (`finance_accounts` bank fields, `order_finance_snapshots`, `purchase_payments.account_id/note`, `finance_sync_failures`, POS default account settings, `account_id` FK restrict)
- [x] `1.6` Account deletion vs deactivation rules
- [x] `1.7` Permissions: close entry-only leaks across controller actions & Inertia props
- [x] `1.8` Shared helpers: Asia/Dhaka date helper, exact decimal money helper, PHP/JS whole/exact formatter, `CsvSafe::cell` + UTF-8 BOM, lakh/crore + Bangla digits
- [x] `1.9` P0-9: Replace silent catch-all sync failures with `finance_sync_failures` + `php artisan finance:retry-sync --dry-run`
- [x] `1.10` `php artisan finance:reset-demo --business=<id>` + refusal tests
- [x] `1.11` Write `docs/finance/GATE_STEP_1.md`, tag `fin-step-1-done`

## Step 2: Money-Flow Integration
- [x] `2.1` POS (P0-5): per-method accounts, split legs, incremental due collection, month-locked returns, non-restocked COGS loss, courier ledger exclusion (`c4adf63`, `ed25f06`)
- [x] `2.2` Courier (P0-6): newly-settled upload only, locked `pullSettlements` + Unpaid-to-Paid, manual `courier_payout` guard, `order_finance_snapshots`, hand-delivery exclusion, Asia/Dhaka dates (`c4adf63`, `17dac1e`, `ed25f06`)
- [x] `2.3` Purchase & Suppliers (P0-7): credit-first `store()`, single tx, row-locked idempotent `payPurchase`/`paySupplier`, active account guard, voucher true account, `qty_damaged`, Quick Stock trail (`17dac1e`, `ed25f06`)
- [x] `2.4` Inventory Valuation & COGS (P0-8): `InventoryValuationService` (simple/variant/combo), `itemUnitCost()` variant/combo, `cost=0` warning (`c4adf63`, `17dac1e`, `ed25f06`)
- [x] `2.5` Order Lifecycle (P0-10): restore deletion advance, edit Delivered `cod_received`, direct Delivered `cod_received`, reopen after advance refund (`c4adf63`, `17dac1e`, `ed25f06`)
- [x] `2.6` Ads: Meta source of truth, anti-double-count, stored per-day FX rate, keep >90d snapshots (`17dac1e`, `ed25f06`)
- [x] `2.7` Damage, SMS & Platform bills (Decision 4: activation dates + opt-in toggle) (`c4adf63`, `ed25f06`)
- [x] `2.8` Warranty refund (discount/qty/variant + reopen void) (`c4adf63`, `17dac1e`, `ed25f06`)
- [x] `2.9` Payroll (stable category key + void/reversal correction + HTTP route) (`17dac1e`, `ed25f06`)
- [x] `2.10` Idempotency audit -> `docs/finance/POSTING_KEYS.md` (`ed25f06`)
- [x] `2.11` Write `docs/finance/GATE_STEP_2.md`, tag `fin-step-2-done`

## Step 3: Finance UI and UX (shadcn/ui, Bangla First, Finance Pages Only)
- [ ] `3.0` Install shadcn per `UI_KIT.md`, CSS variables (`#411550`), scoped wrapper, 10+ non-Finance regression screenshots (0 diff)
- [ ] `3.1` Root-cause writeup of old CSS issues + before/after screenshot table
- [ ] `3.2` Accounts & Bank UI overhaul (modals, errors, decimals, bank fields, toggle, safe delete, opening balance, transfer guards)
- [ ] `3.3` Persistent 3-step Setup Wizard
- [ ] `3.4` Income & Expense UI overhaul (date filter, Operating vs Supplier tab, `date_full` edit modal, system locks, mobile Categories cards)
- [ ] `3.5` Cash Flow UI overhaul (chronological chart, zero-day fix, transfer separation, running balance, reconciliation summary, labels)
- [ ] `3.6` Dashboard UI overhaul (3 owner questions, basis labels, warning badges reading shared constants)
- [ ] `3.7` Plain Bangla language + confirmation balance-impact + "এটা কী?" help + optional counted cash
- [ ] `3.8` Mobile-first cards (<640px), 3-tap quick expense, zero horizontal scroll
- [ ] `3.9` Whole/Exact precision toggle (Decision 9) + tooltips + rounding note + mode-aware exports
- [ ] `3.10` Complete i18n (`lang/bn.json`, English keys, Bangla digits, lakh/crore, `docs/finance/GLOSSARY.md`)
- [ ] `3.11` Entry-only staff UI permissions + 3-context Playwright & a11y checks
- [ ] `3.12` Write `docs/finance/GATE_STEP_3.md`, tag `fin-step-3-done`

## Step 4: Reconciliation Suite and Reports Preparation
- [ ] `4.1` `FinanceReportingService` + `docs/finance/FORMULAS.md`
- [ ] `4.2` `Q3-002` and `Q3-003` fixes (also mark in `docs/quality/FIX_PROGRESS.md`)
- [ ] `4.3` Full-month end-to-end reconciliation test + property tests + display precision tests
- [ ] `4.4` Reports drift list & blueprint -> `docs/finance/REPORTS_PREP.md` (no Reports UI code)
- [ ] `4.5` Write `docs/finance/GATE_STEP_4.md`, tag `fin-step-4-done`

## Step 5: Simulation Deploy, Live Verification and Handover
- [ ] `5.1` Simulation deploy + backup + `finance:reset-demo` + seed scenario data
- [ ] `5.2` Live simulation full-month verification across all 5 roles/contexts
- [ ] `5.3` Live screenshots (1366 & 390, EN/BN, light/dark, whole/exact + non-Finance regression)
- [ ] `5.4` Failure drills (`month_locked` -> `finance:retry-sync`, concurrent void lock)
- [ ] `5.5` Final smoke + `docs/finance/PRODUCTION_HANDOVER.md`, tag `fin-step-5-done`
