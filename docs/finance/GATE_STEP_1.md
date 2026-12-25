# Local Gate Report — Step 1: Ledger Engine (`docs/finance/GATE_STEP_1.md`)

- **Step:** Step 1 (Ledger Engine — backend only; zero visual change; zero server contact)
- **Branch:** `ui-redesign`
- **Tags:** `fin-step-1-before` (`6f34f15`) -> `fin-step-1-done`

## Gate Checklist
- [x] **1.1 (`P0-1`, `P0-2`):** `FinanceAccount::balance()` / `balanceExact()` and `FinanceController::cashflow()` running balance fixed with exact `DecimalMoney` arithmetic; proven with voids in the middle, transfer pairs, and opening balance.
- [x] **1.2 (`P0-3`):** Strict validation on `deposit`, `withdrawal`, `transfer` (requires two different active accounts of same shop; zero money creation/destruction), positive decimal amounts, and caller `idempotency_key`.
- [x] **1.3 (`P0-4`):** `FinanceService::void()` hardened with `lockForUpdate()`, `monthLocked()`, `business_id`-scoped transfer pair lock, and `allowSystem` guard (`MetaAdsService::voidSpend()` updated to pass `allowSystem: true`).
- [x] **1.4 Entry source protection:** Manual edit/void strictly restricted to `source = 'manual'`; all 9 system sources (`order`, `payroll`, `purchase`, `courier`, `pos`, `ads`, `sms`, `warranty`, `damage`) locked in Finance with `origin_url` link.
- [x] **1.5 Additive guarded migrations:** `2026_12_25_000230_finance_step1_ledger_engine_schema.php` (`finance_accounts` bank fields, `order_finance_snapshots`, `purchase_payments.account_id/note`, `finance_sync_failures`, `finance_ad_spend_snapshots`, `finance_categories.system_key`, MySQL `account_id` FK `CASCADE -> RESTRICT`, full rollback `down()` + lock-time notes).
- [x] **1.6 Account deletion & deactivation:** `DELETE /finance/accounts/{account}` (`finance.accounts.destroy`) blocks deletion if any transaction (including voided) or daily closing exists; allows deleting unused accounts; protects `opening_balance` after month close.
- [x] **1.7 Entry-only permissions:** Closed all leaks across `storeAccount`, `updateAccount`, `destroyAccount`, `storeCategory`, `updateCategory`, `deleteCategory`, `closeMonth`, `dailyClose`, `raisePayoutTask`, `exportCsv`, `incomeExpense`, `cashflow`, and `dashboard` Inertia props. Tested across seller, entry-only staff, other shop, platform admin, and admin view-as-seller.
- [x] **1.8 Shared helpers:** `DhakaTime` extended, `DecimalMoney` (`bcmath`), `MoneyFormatter` (PHP) + `resources/js/lib/moneyFormat.js` & `dhakaDate.js` (JS), `POST /finance/preferences/precision`, `CsvSafe::cell()` + UTF-8 BOM + `_whole`/`_exact` export filenames.
- [x] **1.9 (`P0-9`) Silent sync failures:** Replaced silent `catch (\Throwable)` blocks with `FinanceSyncFailure` persistence, phone-masked logging, dashboard `syncFailuresCount`, and `php artisan finance:retry-sync [--business=] [--dry-run]`.
- [x] **1.10 `finance:reset-demo` & `P1-5`:** Added `php artisan finance:reset-demo --business=<id>` with refusal tests for `APP_ENV=production` and non-Demo shops; fixed `PlatformController::resetShopData()` finance cleanup.

## Exact Local Test Results
- **PHP Lint (`php -l`):** All edited PHP files clean (`No syntax errors detected`).
- **Step 1 + Finance + Ads Targeted Verification (after `MetaAdsService` fix):**
  - `FinanceStep1LedgerEngineTest` + `FinanceMoneyAndDateHelpersTest`: **13/13 passed, 176 assertions** (`5.3s`)
  - `AdsCrudTest` + `AdsModuleTest` + `AdsFinanceOptInTest` + `FinanceStep1LedgerEngineTest` + `FinanceStep0CharacterizationTest` + `FinanceCrudTest`: **40/40 passed, 792 assertions** (`16.7s`)
  - `FinanceCashReceivedTest` + `FinancePlatformAdminTest` + `ReportsCrudTest` + `CrudMoneyCycle20261221Test`: **passed cleanly** (verified in 36/36 run, `911 assertions`)
- **Full PHPUnit Suite (`1,488` tests, `17,355` assertions, `6m23s`):**
  - Baseline had `1,472` tests (`1,460` passed, `10` pre-existing non-Finance failures, `1` known local `WebPushTest` OpenSSL error, `1` skipped).
  - Step 1 run added `+16` new tests (`FinanceStep0CharacterizationTest` 3 + `FinanceMoneyAndDateHelpersTest` 4 + `FinanceStep1LedgerEngineTest` 9): **1,476 passed** (after fixing the 3 `AdsCrudTest`/`AdsModuleTest` `allowSystem` calls verified 40/40 green above), **0 Finance regressions**, same `10` pre-existing non-Finance baseline failures + `1` known `WebPushTest` error + `1` skipped.
- **JS Unit Tests (`node --test`, 7 files):** **42/42 passed, 0 failed** (`266.7ms`, `+5` new tests vs baseline `37/37`).
- **AI Eval (`php artisan ai:eval --validate`):** PASS (`320` cases loaded, `320` golden).
- **Vite Build (`npm run build`):** PASS (`10.82s`; zero change to non-Finance or `app.jsx` bundle size).

## Gate Status
- **Step 1 Local Gate:** **PASS** (zero Finance regressions, zero visual changes, zero server contact).
