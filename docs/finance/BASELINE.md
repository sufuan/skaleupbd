# Step 0.1: Finance Program Baseline (`docs/finance/BASELINE.md`)

- **Date:** 2026-12-25
- **Branch:** `ui-redesign`
- **Tag:** `fin-baseline` (`2a5368a`)
- **CI Auto-Deploy Check:** `.github/workflows/deploy.yml` triggers ONLY on `push: branches: [main]` and `workflow_dispatch`. Pushing to `ui-redesign` does NOT auto-deploy.

## 1. Full PHPUnit Suite (`fin-baseline`)
Command: `php -d memory_limit=2G -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit`

| Metric | Count |
|---|---:|
| Total Tests | 1,472 |
| Passed | 1,460 |
| Assertions | 17,177 |
| Failed (Pre-existing, non-Finance) | 10 |
| Errors (Known local OpenSSL) | 1 |
| Skipped | 1 |
| Deprecations | 1 (`StorefrontBuilderWiringTest.php:41`) |
| Duration | 367.7s (`6m10s`) |

### Pre-Existing Failures & Error on `fin-baseline` (ZERO Finance failures)
1. **Known Error (accepted locally):** `Tests\Feature\WebPushTest::test_push_keys_command_sets_once_and_never_overwrites` (`WebPushTest.php:118`, OpenSSL `Unable to create the key` on Windows).
2. **Pre-existing Non-Finance Failures (10 — from prior non-Finance module changes, untouched in Step 0):**
   - `E2eAdminLifecycleTest::test_admin_first_to_last_real_lifecycle` (`:489`, admin sidebar missing `'Seller Packages'`)
   - `Module10AdsCustomersTest::test_customer_full_details_report_and_loyalty_points_lifecycle` (`:259`, `7 !== 1`)
   - `OrdersCrudPartATest::test_sms_types_fail_safely_without_balance_and_block_rules` (`:534`, missing session `error`)
   - `Part2SellerFullE2eTest::test_flows_1_to_5_...` (`:239`, missing `'edit'`)
   - `Part2SellerFullE2eTest::test_flows_19_and_20_...` (`:913`, `68 >= 69`)
   - `Round3FixBatchTest` (`:150`, `:159`, `:176`, `:185` — 4 tests expecting 403/200 on removed/changed placeholder routes, got 404)
   - `SettingsRefactorStep1And2Test::test_seller_can_save_tiktok_ad_and_sms_gateway_from_connect_accounts_tabs` (`:140`, `m2.marketing_sms.rate` `0 !== 1.75` after Step 1 default rate became `0`)

### Finance & Characterization Suite Baseline
- `FinanceCrudTest` + `FinanceCashReceivedTest` + `FinancePlatformAdminTest`: **15/15 passed**
- Added in Step 0.6 (`FinanceStep0CharacterizationTest`): **3/3 passed** (Combined Finance run: **18/18 passed, 372 assertions, 8.37s**)

## 2. JavaScript Unit Tests (`node --test`)
Command: `node --test resources/js/lib/smsPartCalculator.test.mjs resources/js/Pages/Delivery/deliveryHelpers.test.mjs resources/js/Pages/Inventory/inventoryHelpers.test.mjs resources/js/Pages/Messages/messagesHelpers.test.mjs resources/js/Pages/Orders/orderHelpers.test.mjs resources/js/Pages/Settings/settingsSearch.test.mjs`
- **Tests:** `37` | **Pass:** `37` | **Fail:** `0` | **Duration:** `462.87ms`

## 3. AI Eval Validation (`php artisan ai:eval --validate`)
- **Result:** PASS (`320` cases loaded, `320` golden, exit code `0`).

## 4. Frontend Build (`npm run build`)
- **Vite:** `v8.3.8`, `2,700` modules transformed, built in `9.92s`, exit code `0`.
- **Key Baseline Chunk Sizes (Raw Bytes):**
  - `resources/js/app.jsx` -> `408,252 B` (`131.35 kB` gzip)
  - `resources/js/Pages/Finance/Dashboard.jsx` -> `22,324 B`
  - `resources/js/Pages/Finance/IncomeExpense.jsx` -> `16,451 B`
  - `resources/js/Pages/Finance/CashFlow.jsx` -> `13,744 B`
  - `resources/js/Pages/Finance/Accounts.jsx` -> `11,107 B`
  - `resources/js/Pages/Finance/EntrySheet.jsx` -> `7,417 B`
