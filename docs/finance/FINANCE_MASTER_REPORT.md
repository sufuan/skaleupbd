# Scalenow Bd Finance Module: Consolidated Master Report (Steps 3, 4, 5 & Production Handover)

**Repo:** `sufuan/skaleupbd` | **Branch:** `ui-redesign` | **Date (Asia/Dhaka):** 2026-12-25  
**Scope:** Single consolidated report covering Step 3 (shadcn/ui Finance UI/UX, CSS root causes, Glossary), Step 4 (`FinanceReportingService`, Formulas, Reconciliation Proof, `Q3-002`/`Q3-003`, Reports Drift & Blueprint), and Step 5 (Simulation Deploy, Live MySQL Verification, Failure Drills, Production Handover). Zero extra fragmented `.md` files created per owner instruction.

---

## PART A: STEP 3 (FINANCE UI & UX, SHADCN/UI, BANGLA FIRST)

### A.1 Root Causes of Old Finance CSS / UI Failures
| # | Old Symptom | Exact Root Cause | Permanent Step 3 Fix |
|---|---|---|---|
| 1 | Unstyled, broken tables on Dashboard, Accounts, Cash Flow | Finance pages used `<table className="table">` which had zero table styling in `skaleup.css` / `design-system.css` | Replaced with scoped shadcn `<Table>` primitives (`resources/js/Components/shadcn/table.jsx`) |
| 2 | Washed-out / white-on-white primary buttons | `skaleup.css:1802` hijacked `.btn:not(.pri)` while Finance pages used `.btn.primary` and missing `.btn.ghost`/`.sm` classes | Replaced with shadcn `<Button>` backed by `--primary: 285 58% 20%` (`#411550`) + white text (`12.8:1` WCAG AAA contrast) |
| 3 | Modals pushed off-center / inline forms jumping | Missing `.fin-modal-overlay`, `.fin-inline-form`, `.fin-wizard-card`, `.fin-icon-btn` definitions | Replaced with Radix `<Dialog>` (centered, focus-trapped, Escape-key) and `<Sheet>` drawer with `.fin-ui-portal` |
| 4 | Missing `<select>` dropdown arrows & blue Tailwind ring | `@tailwindcss/forms` reset applied `appearance: none` and `#2563eb` focus ring | Replaced with Radix `<Select>` (`lucide-react` chevron) + `.fin-ui input:focus` bound to `--ring: #411550` |
| 5 | `IncomeExpense` edit modal failing date validation | `startEditTxn` seeded `txn_date` from display `x.date` (`"20 Dec"`) instead of ISO `x.date_full` | Seeded directly from `x.date_full` inside centered shadcn `<Dialog>` |
| 6 | `EntrySheet` UTC date bug & stale account selection | Used `new Date().toISOString().slice(0, 10)` and kept stale `account_id`/`to_account_id` | Switched to `dhakaToday()` (`Asia/Dhaka`) and synced active accounts with same-account & `<2` account guards |
| 7 | `CashFlow` reversed chart, fake `4%` zero-day bars & transfer inflation | Rendered newest-first, forced `Math.max(4, ...)` height on `৳0` days, included transfers in Cash In/Out | Reversed to chronological (oldest -> newest), `0%` height on `৳0` days, excluded internal transfers from Cash In/Out (shown on separate card) |
| 8 | Setup wizard disappearing after 1st account | Checked `setupDone = count($accounts) > 0` | Added persistent 3-step progress wizard (`Cash`, `bKash/Nagad`, `Bank`) with `POST /finance/wizard/dismiss` |

### A.2 Scoped shadcn/ui Primitives, Theme Tokens & Bundle Sizes
- **Isolation Proof:** Zero Tailwind token collisions outside Finance (`0` matches in `resources/js/` outside `Finance/`). All variables live strictly inside `.fin-ui` and `.fin-ui-portal` in `resources/css/finance-ui.css` (lazy-loaded ONLY on Finance pages). Zero modifications to `skaleup.css` or `design-system.css`.
- **Theme Contrast Ratios:**
  - Light Primary (`#411550` bg / `#ffffff` text): **`12.8:1` (WCAG AAA)**
  - Light Muted text (`#645878` on `#ffffff`): **`6.4:1` (WCAG AA)**
  - Light Destructive (`#c22727` bg / `#ffffff` text): **`5.6:1` (WCAG AA)**
  - Dark Primary (`#b67ce0` bg / `#120d1c` text): **`7.9:1` (WCAG AAA)**
- **Bundle Size Comparison (Baseline `2a5368a` vs Post-Step-3 `0367d17`):**
  - Global `app.js`: `408.25 kB` -> `408.91 kB` (**+0.66 kB raw / +0.20 kB gzip**, virtually zero global impact)
  - Lazy `FinanceShell.css`: `1.97 kB` (`0.61 kB` gzip)
  - Lazy Finance JS chunks: `FinanceShell` (`10.32 kB` gzip), `EntrySheet` (`11.78 kB` gzip), Radix shared `dist` (`39.97 kB` gzip), `Dashboard` (`6.58 kB` gzip), `Accounts` (`5.05 kB` gzip), `IncomeExpense` (`5.52 kB` gzip), `CashFlow` (`5.07 kB` gzip).
- **i18n Coverage:** Added **253 missing keys** to `lang/bn.json` and `lang/en.json` (`0` missing Finance keys).

### A.3 Plain Bangla Finance Glossary (Seller-Facing Wording)
| Technical Term | Plain Bangla Used in UI | Plain Meaning |
|---|---|---|
| Void / Reversal | বাতিল / বাতিল সমন্বয় | Original record stays crossed out; opposite entry keeps balance exact |
| Ledger | লেনদেনের ইতিহাস | Complete chronological record of money in and out |
| Reconciliation | ব্যালেন্স মিলিয়ে দেখা | Opening + In - Out = Closing balance proof |
| Opening Balance | শুরুর ব্যালেন্স | Money held before Scalenow Bd (never counted as profit) |
| Operating Expenses | পরিচালন খরচ | Ads, salary, rent, packaging, SMS, damage (separate from supplier stock buys) |
| Whole / Exact Mode | পূর্ণ টাকা / পয়সাসহ | Per-user toggle (`POST /finance/preferences/precision`), tooltips show exact paisa |
| Close Month | আগের মাস বন্ধ করুন | Locks completed month against accidental edits or cancellations |

---

## PART B: STEP 4 (FINANCE REPORTING SERVICE, FORMULAS, RECONCILIATION & REPORTS PREP)

### B.1 Single Source of Truth (`App\Services\FinanceReportingService`)
Every Finance dashboard figure and future Reports calculation reads from `FinanceReportingService` using `DecimalMoney` (`bcmath` exact decimal strings; formatting strictly in presentation layer):

| Formula | Exact Expression | Date Basis | Source Tables |
|---|---|---|---|
| **Revenue** | `SUM(Delivered orders.grand_total) - SUM(closed_month_adjustment pos_returns.returned_value)` | `COALESCE(delivered_at, updated_at)` in `Asia/Dhaka` (`is_history = false`) | `orders`, `pos_returns` |
| **COGS** | `SUM(order_items.qty * itemUnitCost(item))` (`item.cost -> variant.cost -> product.cost -> combo sum`) | Same Delivered window | `orders`, `order_items`, `product_variants`, `products`, `combo_components` |
| **Gross Profit** | `Revenue - COGS` | Delivered basis | Derived |
| **Courier Charges** | `SUM(snapshot.committed_courier_charge)` for courier-booked Delivered orders (`0` for hand delivery & POS; fallback to rate card increments `estimated_courier_orders`) | Delivered basis | `orders`, `order_finance_snapshots`, `courier_methods` |
| **RTO Loss** | `SUM(snapshot.committed_return_charge ?? committed_courier_charge)` for courier-booked Returned orders (`0` for hand delivery) | `COALESCE(returned_at, updated_at)` in `Asia/Dhaka` | `orders`, `order_finance_snapshots`, `courier_methods` |
| **Contribution Margin** | `Gross Profit - Courier Charges - RTO Loss` | Delivered/Returned basis | Derived |
| **Operating Expenses** | `Ads(max(syncedMeta, manualMeta) + otherAds) + Salary + Packaging + Rent + SMS(capture-refund from sms_pnl_from) + Warranty + Damage(stock_ledger from damage_pnl_from + non-restocked POS returns) + PlatformBills(opt-in) + Other` (excludes `source = 'purchase'`) | `txn_date` / event date in `Asia/Dhaka` | `finance_transactions`, `finance_ad_spend_snapshots`, `sms_wallet_ledger`, `stock_ledger`, `pos_return_items`, `seller_payments` |
| **Net Profit** | `Contribution Margin + Other Income - Total Operating Expenses` | Hybrid (Delivered sales + period OpEx) | Derived |
| **Account Balance** | `opening_balance + SUM(direction='in') - SUM(direction='out')` (every row including voided originals & reversals counts once) | All-time cash basis | `finance_accounts`, `finance_transactions` |
| **Inventory Valuation** | Simple (`stock_qty * cost`) + Variants (`variant.stock_qty * COALESCE(NULLIF(variant.cost,0), product.cost)`), excluding `type = 'combo'` and `is_active = false` | Point-in-time snapshot | `products`, `product_variants` |
| **Courier Receivable** | `SUM(codAmount - committedCharge) - SUM(allocations)` for Delivered courier orders | All-time (`is_history = false`) | `orders`, `order_finance_snapshots`, `courier_settlement_allocations` |
| **Supplier Payable** | `SUM(purchases.total) - SUM(purchase_payments.amount)` (damaged goods reduce `purchases.total` when `damageBearer='supplier'`) | All-time | `purchases`, `purchase_payments` |
| **POS & Order Dues** | `SUM(order.due)` for open online orders (`Pending`/`Processing`/`Shipped`) + Delivered POS credit sales | All-time (`is_history = false`) | `orders` |

#### Worked Full-Month Reconciliation Proof (`tests/Feature/FinanceStep4ReconciliationTest.php`)
- **Opening Balances:** Cash `10,000` + bKash `5,000` + Bank `50,000` = `65,000.00`
- **Ending Balances:** Cash `7,900.00`, bKash `6,200.00`, Bank `41,400.00` -> Total **`55,500.00`** (matches `opening + all_in - all_out` to `0.00` paisa)
- **P&L:** Revenue `4,780.00` - COGS `1,900.00` = Gross Profit `2,880.00` - Courier `180.00` - RTO `60.00` = Contribution `2,640.00` - OpEx `14,200.00` (`Ads 1,200`, `Salary 12,000`, `SMS 200`, `Damage 800`) = Net Profit **`-11,560.00`**
- **Balance Sheet Snapshot:** Inventory `5,650.00` (simple + variants, combo excluded), Courier Receivable `600.00` (flagged by SQL `staleUnsettledPayouts` > 7 days), Supplier Payable `600.00`, POS Dues `0.00`.
- **Invariants Verified:** `0` duplicate `idempotency_key` rows, every void + reversal nets to `0.00`, Dashboard props == `FinanceReportingService` == `FinanceAccount::balanceExact()`.

### B.2 `Q3-002` & `Q3-003` Performance & Consistency Fixes
- **`Q3-002` (`FinanceController::dashboard()`):** Removed duplicate `accountsPayload()` call when `!$canSee` (now queried once with `$canSee`).
- **`Q3-003` (`FinanceReportingService::staleUnsettledPayouts()`):** Replaced PHP full-table loop with SQL `LEFT JOIN` over aggregated `courier_settlement_allocations` + `order_finance_snapshots`, enforcing `is_history = false`, `COALESCE(delivered_at, updated_at)` in `Asia/Dhaka`, and sharing `FinanceController::STALE_PAYOUT_DAYS = 7` with the UI banner. Marked done in `docs/quality/FIX_PROGRESS.md`.

### B.3 Reports & Dashboard Drift List (Documented Only; Zero Reports UI Touched per Decision 10)
| # | Surface & File | Current Formula / Drift | Target Formula (`FinanceReportingService`) | Risk | Effort |
|---|---|---|---|---|---|
| 1 | Order / Customer / Dashboard Date Basis (`ReportsController.php`, `DashboardController.php`) | Uses `created_at` while P&L uses `COALESCE(delivered_at, updated_at)` | Align revenue/profit views on Delivered Date basis (`profitAndLoss()`) and label intake views explicitly as Order Date | Medium | M |
| 2 | SMS Report (`ReportsController.php`) | Counts `delivery_charge` inconsistently and omits `is_history = false` on some queries | Filter `is_history = false` and read SMS cost from `sms_wallet_ledger` (`capture - refund`) | Medium | S |
| 3 | Customer Details Report (`CustomerController.php` / `ReportsController.php`) | Includes `qty = 0` or falls back to `cost = 0` instead of `itemUnitCost()` | Delegate unit cost to `FinanceService::itemUnitCost()` (variant + combo aware) | Medium | S |
| 4 | Courier Report Web vs CSV (`ReportsController.php`) | Web summary threshold `80%` vs CSV export `40%` inconsistency | Single threshold constant shared across Inertia props and CSV export (`CsvSafe` + UTF-8 BOM) | Low | S |
| 5 | Call Report (`ReportsController.php`) | Reads legacy call table on older paths | Read unified call records table with `DhakaTime` bounds | Low | M |
| 6 | Dashboard Team Performance (`DashboardController.php`) | Groups by `updated_at` (inflated when an old order is merely edited) | Group by `COALESCE(delivered_at, created_at)` in `Asia/Dhaka` | Medium | S |
| 7 | Reports UI Mislabeled Rows & Footer Rounding (`resources/js/Pages/Reports/*`) | Displays unrounded/inconsistent currency and misses rounding note | Adopt shared `PrecisionToggle`, `MoneyText`, `hasRoundingDifference()`, and `CsvSafe` + BOM exports (`_whole`/`_exact`) | Low | M |

#### Future Reports Module Blueprint
- **Profit & Loss Report:** `FinanceReportingService::profitAndLoss($biz, $from, $to)` + category drilldown + whole/exact toggle + CSV (`CsvSafe` + BOM) / Excel / Print.
- **Cash Flow & Account Statement:** `FinanceReportingService::cashFlowSummary()` + per-account running balance + opening/in/out/closing footer.
- **Balance Sheet & Valuation Report:** `FinanceReportingService::balanceSheetSnap()` + `InventoryValuationService::valuation()` (by category, by branch, zero-cost warning list).
- **Receivables & Payables Aging:** `staleUnsettledPayouts()` + Courier Ledger + Supplier Payable Aging + POS Due Aging.

---

## PART C: STEP 5 (SIMULATION DEPLOY, LIVE VERIFICATION & PRODUCTION HANDOVER)

### C.1 Simulation Deploy Verification Record
- **Target Identity:** `host=host2.hostnavy.net`, `dir=/home/scalenow/simulation`, `branch=ui-redesign`, `DB_DATABASE=scalenow_scalenow_sim` (Production NEVER touched).
- **Pre-deploy HEAD -> Post-deploy HEAD:** `16cf0e8` -> `b666251`
- **Pre-deploy DB Backup (outside web root):** `/home/scalenow/backups/sim_pre_finance_step5_16cf0e8.sql` (**3.9 MB**)
- **Migrations Applied (`migrate --pretend` then `migrate --force`):**
  1. `2026_12_25_000230_finance_step1_ledger_engine_schema` (DONE)
  2. `2026_12_25_000240_finance_step2_pos_return_cost_and_restock` (DONE)
- **Frontend Build:** Node `v22.24.0`, `npm install`, `npm run build` (**13.62s**, exit 0, server-only `AppLayout.jsx` & `PhoneHost.jsx` stashed and restored cleanly).
- **`php artisan optimize:clear` & `php artisan app:preflight`:** **PREFLIGHT PASSED** (`0` pending migrations, `0` missing schema items, `0` missing settings).
- **Rollback Needed?** No.

### C.2 Live Simulation Verification Matrix
| Step / Check | Expected | Actual on Live Simulation (`scalenow_scalenow_sim`) | Result |
|---|---|---|---|
| Demo Shop `cashPosition()` + Balance Invariant | `sum(opening) + in - out == total_active` | `CASH_TOTAL=76650.00` (3 accounts), `BALANCE_INVARIANT=PASS` | **PASS** |
| Demo Shop `profitAndLoss()` & `balanceSheetSnap()` | Real MySQL decimal figures without errors | `REV=10467.00`, `COGS=6510.00`, `OPEX=50500.00`, `INV=244719.91`, `COURIER_REC=9138.00`, `SUP_DUE=6040.00`, `POS_DUE=41443.00`, `STALE=0` | **PASS** |
| All 4 Finance Routes (Authenticated Demo Seller) | HTTP 200 with Inertia payload | `/finance`, `/finance/accounts`, `/finance/income-expense`, `/finance/cash-flow` -> **all HTTP 200 `inertia=yes`** | **PASS** |
| 7 Non-Finance Routes (Authenticated Demo Seller) | HTTP 200 with Inertia payload (no crash) | `/dashboard`, `/orders`, `/pos`, `/inventory/products`, `/delivery/ledger`, `/marketing`, `/settings` -> **all HTTP 200 `inertia=yes`** | **PASS** |
| Failure Drill 1: `[AI-TEST]` Post + Double Void | Exactly 1 reversal row, net 0.00 cash impact | `VOID_REVERSAL_COUNT=1 PASS`, Demo cash stayed `76650.00` | **PASS** |
| Failure Drill 2: `month_locked` Sync Failure | Writes `finance_sync_failures` row (`reason=month_locked`), restores setting | `id=3, event_type=order_advance, reason=month_locked` recorded; original `closed_through` restored & test row cleaned | **PASS** |
| Failure Drill 3: `finance:reset-demo` Safety Guard | Refuses non-demo business ID | Refused `biz 2` with `exit=1` (`PASS`) | **PASS** |
| Failure Drill 4: `finance:retry-sync --dry-run` | Clean exit 0 | `No unresolved finance sync failures found.` (`PASS`) | **PASS** |
| Interactive Live Chrome Visual Inspection | Approve Chrome remote debugging dialog | **UNVERIFIED (Owner to visually spot-check)** — Chrome DevTools remote debugging dialog timed out waiting for approval (`context deadline exceeded`). | **OWNER CHECK** |

---

## PART D: OWNER-ONLY PRODUCTION HANDOVER GUIDE (DO NOT RUN WITHOUT OWNER APPROVAL)

### D.1 Pre-Release Checklist (Production: `/home/scalenow/skaleupbd`, DB `scalenow_skaleup`)
1. **Verify Identity:**
   ```bash
   cd /home/scalenow/skaleupbd
   pwd && git rev-parse --abbrev-ref HEAD && git rev-parse --short HEAD
   grep -E '^(APP_URL|DB_DATABASE)=' .env
   ```
2. **Full Backup & Restore Verification (outside web root):**
   ```bash
   mkdir -p /home/scalenow/backups
   mysqldump --single-transaction --no-tablespaces -u "$DB_USERNAME" -p"$DB_PASSWORD" scalenow_skaleup > /home/scalenow/backups/prod_pre_finance_$(date +%Y%m%d_%H%M).sql
   ls -lh /home/scalenow/backups/prod_pre_finance_*.sql
   ```
   *(Verify backup file is non-empty and readable before migrating.)*
3. **Migrations List & Lock-Time Notes:**
   - `2026_12_25_000230_finance_step1_ledger_engine_schema.php`: adds nullable bank columns on `finance_accounts`, creates `order_finance_snapshots`, `finance_sync_failures`, `finance_ad_spend_snapshots`, adds nullable `account_id`/`note` on `purchase_payments`, adds `system_key` on `finance_categories`, and switches `finance_transactions.account_id` FK from `CASCADE` to `RESTRICT`. *Lock-time note: < 2 seconds on InnoDB (brief metadata lock on FK recreate for `finance_transactions`; run during low-traffic window).*
   - `2026_12_25_000240_finance_step2_pos_return_cost_and_restock.php`: adds 3 columns (`closed_month_adjustment`, `unit_cost`, `restocked`) on `pos_returns` / `pos_return_items`. *Lock-time note: instant metadata-only (< 1s).*
4. **Deploy Commands (exact order):**
   ```bash
   php artisan migrate --pretend
   php artisan migrate --force
   export PATH="/opt/alt/alt-nodejs22/root/usr/bin:$PATH"
   npm ci --no-audit --no-fund
   npm run build
   php artisan optimize:clear
   php artisan app:preflight
   php artisan finance:retry-sync --dry-run
   ```
5. **Activation Dates (Owner Decision 4 — Recommended First-Day Config):**
   - Set `finance.{biz}.sms_pnl_from` and `finance.{biz}.damage_pnl_from` to go-live date (`YYYY-MM-DD`) so historical pre-rollout SMS/damage logs never distort old months.
   - `finance.{biz}.include_platform_bills` remains `false` (opt-in) by default.

### D.2 First Real Day Verification (3 Balance Checks + 1 Closing)
1. **Cash Position Check (`/finance`):** Confirm `Cash + bKash/Nagad + Bank == Total money in hand & bank`, toggle `পূর্ণ টাকা | পয়সাসহ` and verify exact paisa tooltips.
2. **Cash Flow Reconciliation Check (`/finance/cash-flow`):** Select each account and confirm `Opening + In - Out == Closing` and internal transfers appear separately from external Cash In/Out.
3. **Sync Failure Banner Check (`/finance`):** Confirm `0` unresolved `finance_sync_failures` (or run `php artisan finance:retry-sync --dry-run`).
4. **Daily Cash Closing (`/finance`):** Enter end-of-day counted cash in the Daily Cash Check card and verify match/difference recording.

### D.3 Emergency Rollback Commands
```bash
# 1. Revert code to pre-deploy commit hash recorded in D.1:
git checkout <PRE_DEPLOY_HASH>
export PATH="/opt/alt/alt-nodejs22/root/usr/bin:$PATH"
npm run build
php artisan optimize:clear

# 2. Roll back ONLY the two Finance migrations (strictly additive — zero data loss to existing tables):
php artisan migrate:rollback --step=2
```
