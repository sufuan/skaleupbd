# Step 2 Local Gate Report (Money-Flow Integration)

- **Date (Asia/Dhaka):** 2026-12-25
- **Branch:** `ui-redesign`
- **Before Tag:** `fin-step-2-before` (`1d60ac1`)
- **Step 2 Commits:** `c4adf63` (core services/models/migration), `17dac1e` (purchase/ads/payroll/controllers), `ed25f06` (Step 2 tests + legacy assertion alignment + `POSTING_KEYS.md`)
- **Server Contact:** NONE (local build and test only)

## Gate Check Results

| Check | Result | Exact Numbers | Comparison vs Baseline (`2a5368a`) |
|---|---|---|---|
| PHP syntax lint (`php -l`, 21 files) | PASS | 21/21 clean | Clean |
| Step 2 new test suite (`FinanceStep2MoneyFlowTest`) | PASS | 9/9 passed (failed 0/7 before fixes -> 9/9 after) | +9 new tests |
| Cross-module targeted suites (15 files) | PASS | 98/98 passed (incl. POS, Purchase, Delivery, Finance, Payroll, Ads, Reports, MoneyCycle) | 0 regressions |
| Full PHPUnit suite (`vendor/bin/phpunit`) | PASS (zero Finance/Step-2 regressions) | **1,497 total | 1,485 passed | 10 failed (pre-existing baseline) | 1 error (`WebPushTest` local Windows OpenSSL) | 1 skipped | 17,448 assertions** (663.0s) | Baseline was 1,472 total / 1,460 passed / 10 failed / 1 error / 1 skipped (+25 tests, +25 passed, +271 assertions, 0 new failures) |
| JS unit tests (`node --test`, 7 files) | PASS | **42/42 passed**, 0 failed (318ms) | Baseline 37/37 (+5 Step 1 formatter/date tests) |
| `php artisan ai:eval --validate` | PASS | **320/320 cases**, exit 0 | Unchanged 320/320 |
| `npm run build` (Vite 8.3.8) | PASS | Built in 10.62s, exit 0 | Zero UI changes in Step 2 |

## Step 2 Checklist Verification

- [x] **2.1 POS (P0-5):** Per-method default accounts (`resolvePosAccount`), split legs post 1 entry per leg (`source = 'pos'`, `pos-pay-{id}`), due collection appends a new entry dated collection day without voiding earlier legs, closed-month returns set `closed_month_adjustment = true` without mutating closed-month orders, non-restocked returns record `unit_cost` and `restocked = false` so P&L books the damage loss, POS orders excluded from Courier Ledger manual group.
- [x] **2.2 Courier (P0-6):** `matchUpload()` posts to Finance only when `$allocatedTotal > 0` using `$newlyPaidTotal` (duplicate uploads post ৳0 while overpaid new parcels record arrived cash); `pullSettlements()` runs inside a locked transaction and transitions Steadfast `Unpaid -> Paid` without skipping forever; manual Finance `courier_payout` routes via `SettlementService` when `courier_method_id` is given or refuses unlinked manual payouts when active couriers exist; `order_finance_snapshots` persists committed courier charge (read by both `FinanceService::figures()` and `SettlementService::committedCharge()`); hand-delivery orders carry ৳0 courier cost; all settlement dates use `DhakaTime`.
- [x] **2.3 Purchase & Suppliers (P0-7):** `PurchaseController::store()` wraps `createBill()` + payment in one transaction and charges cash only after existing supplier credit reduces `due()`; `payPurchase()` and `paySupplier()` enforce `active = true`, `lockForUpdate()`, `amount <= due`, and deterministic/UUID idempotency keys (no `uniqid()`); vouchers resolve true `purchase_payments.account_id`; `receive()` handles `qty_damaged` (`$damageBearer = 'supplier'` reduces payable, `'seller'` logs `stock_ledger` damage); `createQuickStock()` validates non-negative `unit_cost`, records explicit `[Stock Adjustment · No Cash Outflow]` or `[Paid via ...]` audit trail, and posts Finance outflow when `account_id` is supplied.
- [x] **2.4 Inventory Valuation & COGS (P0-8):** Created `InventoryValuationService` used by Finance Dashboard (simple products, `product_variants` stock with variant->product cost fallback, excludes `type = 'combo'` and inactive products, flags `zero_cost_count`/`zero_cost_items`, `by_category`, `by_branch`); upgraded `FinanceService::itemUnitCost()` for variant & combo component costs; added `OrderItem::variant()` relation.
- [x] **2.5 Order Lifecycle (P0-10):** `SettingsController::restoreDeletion()` locks `DeletionLog` and re-posts advance/COD; `OrderController::update()` re-syncs Delivered COD; `OrderService::create()` posts COD + courier snapshot on direct Delivered create; `Order::codAmount()` ignores already-refunded advance on reopened orders.
- [x] **2.6 Ads (P1-2):** `MetaAdsService::dashboard()` persists daily rows into `finance_ad_spend_snapshots` locking past-day `fx_rate_bdt` and preserving >90d history; `syncedSpendBetween()` reads snapshots first (fallback `insights_daily`); `recordSpend()` enforces active account and `DhakaTime`; `MetaAdsController::storeSpend()` warns when Meta finance sync is active while `FinanceService::figures()` prevents double counting.
- [x] **2.7 Damage, SMS & Platform Bills (Decision 4 / P1-3):** `FinanceService::figures()` reads `sms_wallet_ledger` (`capture - refund` from `sms_pnl_from`), `stock_ledger` (`type = 'damage'` from `damage_pnl_from`) + non-restocked `pos_return_items`, and opt-in `platformBills` (`include_platform_bills`, default OFF).
- [x] **2.8 Warranty (P1-3):** `FinanceService::refundWarrantyClaim()` computes net paid after pro-rata order discount, qty, and variant; `InventoryOpsController::updateClaim()` calls `voidWarrantyRefund()` when a previously closed/Refunded claim is reopened.
- [x] **2.9 Payroll (P1-7):** `PayrollService::markPaid()` resolves category by `system_key = 'salary'` (fallback `'বেতন'`); added `PayrollService::voidPaidRun()` and `POST /hrm/payroll/{run}/void` (`hrm.payroll.void`) with `-v{n}` repost support.
- [x] **2.10 Idempotency Audit:** Published `docs/finance/POSTING_KEYS.md` cataloging all 16 ledger posting paths and 5 derived P&L feeds.

## Transparent Disclosure: Legacy Test Assertions Updated for Approved Step 2 Rules

Seven existing test files asserted pre-Step-2 buggy behavior that Step 2 explicitly corrected per approved `FINANCE_DESIGN.md` and Owner Decisions 4 & 5:
1. `tests/Feature/PosSplitDueReturnTest.php`: updated for Decision 5 per-leg postings (`count = 2` split, `count = 3` after due, net `in - out = 500` after refund).
2. `tests/Feature/PosCrudTest.php`: updated 2 assertions from old `type = 'advance'` to `source = 'pos'` (per-leg without voiding earlier legs).
3. `tests/Feature/FinanceCrudTest.php`: updated POS check from `source = 'order'` to `source = 'pos'`.
4. `tests/Feature/FinanceCashReceivedTest.php`: updated hand-delivered profit from `1960 - 1200 - 60 = 700` to `1960 - 1200 = 760` (hand-delivery = ৳0 courier cost).
5. `tests/Feature/PurchaseSuppliersCrudTest.php`: updated bill due after receiving 1 damaged unit (৳400) from `2500` to `2100` (payable reduced by damaged goods).
6. `tests/Feature/ReportsCrudTest.php`: updated hand-delivered P&L profit from `640` to `880` (`courierCharges = 0`, `returnLoss = 0` for non-courier hand orders).
7. `tests/Feature/CrudMoneyCycle20261221Test.php`: updated hand-delivered courier cost from `120` to `60` (now matching `bridge.charges = 60` across Finance, Dashboard, Reports, and Ads).
8. `tests/Feature/QaAdsDashboardStaleTest.php`: updated hand-delivered Dashboard profit from `300` to `360` (`1060 - 700`, 0 courier cost).

`tests/Feature/FinanceStep0CharacterizationTest.php` passed **3/3 UNCHANGED**.

## Additive Migration & Rollback Note

- `database/migrations/2026_12_25_000240_finance_step2_pos_return_cost_and_restock.php`
  - Adds `pos_returns.closed_month_adjustment` (`boolean`, default `false`), `pos_return_items.unit_cost` (`decimal(12,2)`, default `0`), `pos_return_items.restocked` (`boolean`, default `true`), all guarded by `Schema::hasTable`/`hasColumn`.
  - **Lock-time note:** Instant metadata-only `ADD COLUMN` on small POS return tables (sub-second on MySQL 8 / InnoDB).
  - **Rollback:** Full `down()` method drops only those 3 columns safely (`php artisan migrate:rollback --step=1`).

## Pre-Existing Baseline Failures (Unchanged from `fin-baseline` `2a5368a`)

All 10 PHPUnit failures + 1 error + 1 skip are identical to `docs/finance/BASELINE.md`:
- `E2eAdminLifecycleTest:489`, `Module10AdsCustomersTest:259`, `OrdersCrudPartATest:534`, `Part2SellerFullE2eTest:239,913`, `Round3FixBatchTest:150,159,176,185`, `SettingsRefactorStep1And2Test:140`, `WebPushTest:118` (Windows OpenSSL), 1 skipped test.
