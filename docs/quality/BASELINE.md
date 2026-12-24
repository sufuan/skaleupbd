# Scalenow Bd QA Fix Program — Step 0.2 Baseline Report

**Recorded on:** 2026-12-24
**Git Branch / Tag / HEAD:** `ui-redesign` / `qa-baseline` (`qa-step-0-before`) / `7e5789d`
**Environment:** Local Windows (Laragon PHP 8.4 with `pdo_sqlite` + `sqlite3`, `-d memory_limit=2G`, Node.js, Vite 8.3.8)

## 1. Summary Table

| Check | Command | Total | Passed | Failed | Errors | Skipped | Status |
|---|---|---:|---:|---:|---:|---:|---|
| PHPUnit (Full Suite) | `php -d memory_limit=2G -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit` | 1,408 | 1,402 | 4 | 1 | 1 | FAIL (5 non-pass) |
| JS Unit Tests | `node --test` (all 6 `.test.mjs` files) | 38 | 37 | 1 | 0 | 0 | FAIL (1) |
| Frontend Build | `npm run build` | 2,696 modules | — | 0 | 0 | 0 | PASS |
| AI Eval Validation | `php artisan ai:eval --validate` | 320 cases | 320 | 0 | 0 | 0 | PASS |

*(PHPUnit total assertions: **16,298**, duration: **775,064 ms** / ~12m55s; 1 deprecation notice in `StorefrontBuilderWiringTest::addressed()`.)*

## 2. Detailed Breakdown of Every Baseline Failure / Error

### PHPUnit Failures (4)
1. **`Q9-001` — `Tests\Feature\AiPhase3PipelineTest::test_per_conversation_cache_lock_prevents_concurrent_runs`** (`tests/Feature/AiPhase3PipelineTest.php:311`)
   - **Observed:** `Failed asserting that 1 is identical to 0.` (~60.5s hang).
   - **Root Cause:** Real concurrency/recursion bug in `App\Services\Ai\Pipeline\AiPipelineOrchestrator::runForConversation()`. When `$lock->acquire()` returns `false`, it calls `RunAiPipelineJob::dispatch(...)->delay(now()->addSeconds(3))`. Under `QUEUE_CONNECTION=sync` (tests or any sync setup), `dispatch()` executes `RunAiPipelineJob::handle()` synchronously inside the same call stack, which calls `runForConversation()` again in a tight recursive spin until the 60s lock expires, at which point it acquires the lock and creates an `AiRun`!
2. **`Q9-002` — `Tests\Feature\Part2DeepScanFullCycleTest::test_query_count_and_performance_audit_across_core_pages`** (`tests/Feature/Part2DeepScanFullCycleTest.php:418`)
   - **Observed:** `Excessive queries (173) on /settings — Failed asserting that 173 is less than 150.`
   - **Root Cause:** Multiple N+1 and duplicate DB queries inside `SettingsController::index()` (per-source `Order::count()` loop, per-pack `BusinessWallet::count()` loop, duplicate `MetaAdsService::summary()` + `PixelService::view()` + `platformConfig()` calls, duplicate `ChannelConnection`, `CourierMethod`, `MessageTemplate`, `Product`, and `Business` lookups).
3. **`Q9-003` (a) — `Tests\Feature\AdsAutoConnectTest::test_pixel_deep_link_opens_the_website_tab`** (`tests/Feature/AdsAutoConnectTest.php:196`)
   - **Observed:** Asserts `Meta.jsx` and `Platform.jsx` contain `/settings?group=api&tab=website`.
   - **Root Cause:** Stale test. Per owner decision Note 44 (Settings Refactor Step 2), Meta Pixel and all Ad connections moved to `Connect Accounts -> Ads` (`/settings?group=api&tab=ads`). Code is correct.
4. **`Q9-003` (b) — `Tests\Feature\AdsModuleTest::test_tiktok_page_has_numbered_instructions_and_video`** (`tests/Feature/AdsModuleTest.php:154`)
   - **Observed:** Asserts `ConnectHelp.jsx` contains `https://ads.tiktok.com/business/en/how-it-works` and `https://ads.tiktok.com/resources/help/article/create-tiktok-business-center`.
   - **Root Cause:** Stale test. `ConnectHelp.jsx` was updated to the live root portals `https://ads.tiktok.com/` and `https://business.tiktok.com/` (plus official Marketing API docs and tutorial video). Code is correct.

### PHPUnit Errors (1 — Known Local Environment Exception)
5. **`Tests\Feature\WebPushTest::test_push_keys_command_sets_once_and_never_overwrites`** (`tests/Feature/WebPushTest.php:118`)
   - **Observed:** `RuntimeException: Unable to create the key` in `vendor/web-token/jwt-library/Core/Util/ECKey.php:160`.
   - **Root Cause:** Known local Windows OpenSSL `openssl_pkey_new()` config limitation (explicitly accepted by Local Gate spec).

### JS Unit Test Failures (1)
6. **`Q0-001` — `resources/js/Pages/Orders/orderHelpers.test.mjs:100`** (`evaluateSuccessRate clamps delivered <= orders and classifies risk tiers`)
   - **Observed:** `AssertionError: null !== 100` on `evaluateSuccessRate({ rate: null, delivered: 14, orders: 6 })`.
   - **Root Cause:** Stale test after Note 16 bug fix (`b72cb69`). When `fraud.rate === null`, `evaluateSuccessRate()` intentionally returns `{ hasData: false, pct: null, verdictKey: 'Not checked' }` so unverified courier data never fabricates a percentage or red High Risk badge. Code is correct.
