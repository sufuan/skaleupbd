# Finance Module Program Audit & Fix Log

Format per finding: `ID | Re-verification | Evidence | Tests Added | Commit | Status | Notes`

| ID | Re-verification | Evidence | Tests Added | Commit | Status | Notes |
|---|---|---|---|---|---|---|
| P0-1 | CONFIRMED | `app/Models/FinanceAccount.php:25-30` | `FinanceStep1LedgerEngineTest::test_p0_1_and_p0_2...` | `d198923` | FIXED | Exact `balanceExact()` + `balance()` sum all rows matching `FinanceService::accountBalance()` |
| P0-2 | CONFIRMED | `app/Http/Controllers/FinanceController.php:529-541` | `FinanceStep1LedgerEngineTest::test_p0_1_and_p0_2...` | `d198923` | FIXED | Backward walk steps every row's exact signed delta via `DecimalMoney`; earlier rows never shift after void |
| P0-3 | CONFIRMED | `app/Http/Controllers/FinanceController.php:239-256` | `FinanceStep1LedgerEngineTest::test_p0_3...` | `d198923` | FIXED | `transfer`/`deposit`/`withdrawal` strictly require two different active accounts of same shop |
| P0-4 | CONFIRMED | `app/Services/FinanceService.php:116-144` | `FinanceStep1LedgerEngineTest::test_p0_4_and_1_4...`, `AdsCrudTest` | `d198923` | FIXED | `lockForUpdate()`, `monthLocked()`, `business_id` pair scope, `allowSystem` guard (`MetaAdsService` updated) |
| P0-5 | CONFIRMED | `app/Services/PosService.php:147-336`, `FinanceService.php:314-356` (wrong account, due voids past day, return mutates closed month, non-restock COGS=0) | Pending (Step 2.1) | - | OPEN | Scheduled Step 2.1 |
| P0-6 | CONFIRMED | `app/Services/SettlementService.php:30-455`, `FinanceService.php:185-204` (7 courier settlement & snapshot bugs) | Pending (Step 2.2) | - | OPEN | Scheduled Step 2.2 |
| P0-7 | CONFIRMED | `app/Http/Controllers/PurchaseController.php:248-446`, `PurchaseService.php:125-320` (7 purchase/supplier bugs) | Pending (Step 2.3) | - | OPEN | Scheduled Step 2.3 |
| P0-8 | CONFIRMED | `FinanceController.php:142-143`, `FinanceService.php:173-180` (variant inventory=0, `itemUnitCost` skips variant/combo) | Pending (Step 2.4) | - | OPEN | Scheduled Step 2.4 |
| P0-9 | CONFIRMED | `FinanceService.php:353-355, 615-617, 648-650` | `FinanceStep1LedgerEngineTest::test_p0_9...` | `d198923` | FIXED | `finance_sync_failures` table + masked warning log + dashboard count + `finance:retry-sync --dry-run` |
| P0-10 | CONFIRMED | `SettingsController.php:1089-1135`, `OrderController.php:1200-1255`, `OrderService.php:348` (4 order lifecycle sync gaps) | Pending (Step 2.5) | - | OPEN | Scheduled Step 2.5 |
| P1-1 | CONFIRMED | `Accounts.jsx`, `Dashboard.jsx:44-171`, `FinanceController.php:168-590`, `routes/web.php:363-379` | Pending (Steps 1.5-1.7, 3.2-3.3) | - | OPEN | Backend Step 1, UI Step 3 |
| P1-2 | CONFIRMED | `FinanceService.php:213-227`, `MetaAdsService.php:176-394` (Ads double-count, FX drift, 90d wipe, lock bypass) | Pending (Step 2.6) | - | OPEN | Scheduled Step 2.6 |
| P1-3 | CONFIRMED | `StockService.php:356-393`, `SmsWalletService.php:255-340`, `InventoryOpsController.php:588-615` (Damage, SMS, Platform bills, Warranty) | Pending (Steps 2.7-2.8) | - | OPEN | Scheduled Steps 2.7-2.8 |
| P1-4 | CONFIRMED | `FinanceController.php:495-503` (Cash Flow 7d includes internal transfers) | Pending (Step 3.5 / 4.1) | - | OPEN | Scheduled Steps 3.5 & 4.1 |
| P1-5 | CONFIRMED | `PlatformController.php:634-636` | `FinanceStep1LedgerEngineTest::test_1_10...` | `d198923` | FIXED | Clears `daily_closings`, sync failures, snapshots, `opening_balance`, `closed_through`; plus `finance:reset-demo` |
| P1-6 / Q3-003 | CONFIRMED | `FinanceController.php:120-125`, `Dashboard.jsx:297` (memory load, missing `is_history`, UTC shift, 5d vs 7d) | Pending (Step 4.2) | - | OPEN | Scheduled Step 4.2 (also update `docs/quality/FIX_PROGRESS.md`) |
| Q3-002 | CONFIRMED | `FinanceController.php:82, 97` (double `accountsPayload` when `!$canSee`) | Pending (Step 4.2) | - | OPEN | Scheduled Step 4.2 (also update `docs/quality/FIX_PROGRESS.md`) |
| P1-7 | CONFIRMED | `PayrollService.php:177, 197`, `PayrollController.php:145-169` (hardcoded `'বেতন'`, no void path) | Pending (Step 2.9) | - | OPEN | Scheduled Step 2.9 |
| P2-1 | CONFIRMED | Float sums across `FinanceService`, `SettlementService`, `FinanceController` | Pending (Steps 1.8, 4.1) | - | OPEN | Exact decimal / `bcmath` / SQL `SUM()` |
| P2-2 | CONFIRMED | Missing idempotency keys across manual/purchase/courier/ads writes | Pending (Steps 1-2, 2.10) | - | OPEN | Full inventory in `POSTING_KEYS.md` |
| P2-3 | CONFIRMED | UTC vs `Asia/Dhaka` in `EntrySheet.jsx:42`, `SettlementService.php:362,433`, `FinanceController.php:123`, `CallBalance.php:76` | Pending (Steps 1.8, 2.2, 3) | - | OPEN | Shared `DhakaTime` helper |
| P2-4 | CONFIRMED | `FinanceController.php:584-613`, `ReportsController.php:546-552` | `FinanceStep1LedgerEngineTest::test_1_8...`, `FinanceMoneyAndDateHelpersTest` | `d198923` | FIXED | `CsvSafe::cell()`, UTF-8 BOM, `_whole`/`_exact` filename suffix + `Exact Amount` column on Finance & Reports CSV |
| UI-1..UI-4 | CONFIRMED | Unstyled `.table`, `.btn.primary` hijack, missing `.btn.ghost`/`.sm`/`.fin-modal-overlay`, select arrows, `IncomeExpense` & `CashFlow` UI bugs | Pending (Step 3) | - | OPEN | Replaced by scoped shadcn/ui in Step 3 |
| I18N-1 | CONFIRMED | 215+ missing Finance keys in `lang/bn.json` + English digits in `EntrySheet.jsx` | Pending (Steps 1.8, 3.10) | - | OPEN | Full `bn.json` + `GLOSSARY.md` |
| RPT-DRIFT | CONFIRMED | 7 cross-module drift items across Reports & Dashboard | Documented in Step 4.4 | - | DEFERRED | Documented in `REPORTS_PREP.md`; Reports UI untouched per Decision 10 |
