# Scalenow Bd QA Fix Program — Progress Checklist

Repo: `sufuan/skaleupbd`, branch `ui-redesign`.
Resume rule: At the start of every session read `FIX_PROMPT.md`, `FIX_PROGRESS.md`, and `FIX_LOG.md`, and continue from the first unchecked item in the named step.

## Setup
- [x] Pull `origin ui-redesign` and verify clean tree + no auto-deploy CI/hooks
- [x] Save verbatim prompt to `docs/quality/FIX_PROMPT.md`
- [x] Create `docs/quality/FIX_PROGRESS.md` and `docs/quality/FIX_LOG.md`

## Step 0: Safety Net and Baseline
- [x] 0.1 Owner decisions confirmed (2026-12-24): per-shop invoice numbering, hide task/support, Bangla Call Center inactive page, keep FEST10/RETURN50, `#411550` brand, patch/minor Composer only, simulation guard & `SERVER_DRIFT.md` + `Q6-NEW-001` approved, remove Orders Dashboard, run module-by-module starting with Module 1 (Orders)
- [x] 0.2 Baseline: tag `qa-baseline` / `qa-step-0-before`, run full PHPUnit, `npm run build`, JS tests, `ai:eval --validate`, write `docs/quality/BASELINE.md`
- [x] 0.3 Server Drift (read-only on simulation): inspect `git status`, `git stash list`, diffs of `public/dev-autofill.js`, `PhoneHost.jsx`, `AppLayout.jsx`, write `docs/quality/SERVER_DRIFT.md`
- [x] 0.4a Fix `Q9-001` (`AiPhase3PipelineTest` concurrent cache lock)
- [x] 0.4b Fix `Q9-002` (`/settings` 173 DB queries N+1)
- [x] 0.4c Fix `Q9-003` (`AdsAutoConnectTest:190` and `AdsModuleTest:154`)
- [x] 0.4d Fix `Q0-001` (`orderHelpers.test.mjs:100`)
- [x] 0.5 Wave 0 characterization tests (order entry points, stock/points/invoices/refunds, concurrency-style, tenancy/permissions, zero-zernio)
- [x] Step 0 Gate: write `docs/quality/GATE_STEP_0.md`, tag `qa-step-0-done`, push, stop & report

## Module 1: Orders (Active — Local Only)
- [x] M1.0 Save approved module plan & tag `qa-module-1-before`
- [x] M1.1 `Q3-001` Per-shop atomic invoice numbering (`OrderService::nextInvoice`) + concurrency/isolation tests
- [x] M1.2 Remove `Orders Dashboard` (`/orders/dashboard`) from Orders sidebar menu & redirect safely + update tests
- [x] M1.3 `Q3-004` Friendly Bangla error helper (`UserError`) + Orders controller `Q4-006`/`Q3-004` + `Q2-005` structured logging in `OrderService` swallowed catches
- [x] M1.4 Order List table (`Orders/Index.jsx` + `OrderController::index` + `design-system.css`) audit, bug fixes & visual QA at 1440px/390px in 3 contexts (zero design breakage)
- [x] M1.5 `Q3-005` Write `docs/quality/AUTOPICK_CLAIM_DESIGN.md` (DEFERRED)
- [x] M1.6 Module 1 Local Gate: full PHPUnit, Wave 0, JS tests, `npm run build`, `ai:eval --validate`, Playwright screenshots, `docs/quality/GATE_MODULE_1.md`, tag `qa-module-1-done`

## Module 2: Dashboard, Platform Admin/Sellers, Notifications & Shell (Active — Local Only)
- [x] M2.0 Record Module 2 checklist & tag `qa-module-2-before`
- [x] M2.1 Run full Module 1 (Orders) end-to-end CRUD + notification badge test
- [x] M2.2 Fix `Q7-003` Admin View-as-Seller & `Create Storefront` lock (`AppLayout`, `Dashboard`, `storefrontOnboarding`, `step15Modules`, `ViewAsController`, `Sellers`)
- [x] M2.3 Harden notification badges across modules (`OrderService`, `AppNotification`, `HandleInertiaRequests`, `NotificationController`, `SidebarCountsService`, `AppLayout`)
- [x] M2.4 Fix `Q5-004` Dashboard mobile (`390px`) chart date label clipping (`Dashboard.jsx`)
- [x] M2.5 Full verification tests: Dashboard, Translation (EN/BN), Quick Search, Login/Logout, Platform Admin & Sellers CRUD
- [x] M2.6 Module 2 Local Gate: full PHPUnit, JS tests, `npm run build`, `ai:eval --validate`, `docs/quality/GATE_MODULE_2.md`, tag `qa-module-2-done`

## Module 4: POS (Done — Local Only; Module 3 Call Center deferred per owner)
- [x] M4.0 Record Module 4 checklist & tag `qa-module-4-before`
- [x] M4.1 Add editable `pos_due_reminder` default Bangla SMS template in Settings -> Templates, BusinessProvisioner & AutomationService
- [x] M4.2 Add single (`POST /pos/orders/{order}/due-sms`) & bulk (`POST /pos/orders/due-sms/bulk`) POS Due Reminder SMS endpoints with 24h duplicate guard, tenancy, and `UserError` hardening
- [x] M4.3 Upgrade POS Counter (`/pos`) to 3 explicit payment options (Full Paid, Partially Paid, Unpaid) with refined shadcn `#411550` UI & JS unit tests
- [x] M4.4 Upgrade POS Orders (`/orders/pos`) with Full Paid / Partially Paid / Unpaid badges, per-row Send Due SMS button, and bulk Send SMS to All Due modal
- [x] M4.5 Full Module 4 POS CRUD, payment modes, due collection, return/exchange, and SMS reminder tests (3 contexts)
- [x] M4.6 Module 4 Local Gate: full PHPUnit, JS tests, `npm run build`, `ai:eval --validate`, `docs/quality/GATE_MODULE_4.md`, tag `qa-module-4-done`

## Module 5: Delivery (Done — Local Gate Green + Simulation Deployed & Verified)
- [x] M5.0 Record Module 5 checklist & tag `qa-module-5-before`
- [x] M5.1 Consolidate Delivery sidebar to 3 items (Ready to Ship, Courier Management, Courier Ledger); move Scan to Update & Courier Invoice Upload inside Courier Management; add `<Head>` titles on all Delivery pages (`Q8-005`)
- [x] M5.2 Harden 6 courier webhooks with `throttle:120,1` (`Q4-002`), `RefreshFraudCheckJob` retries/backoff/failed (`Q2-006`), `courier:sync-statuses` `withoutOverlapping(10)` (`Q2-007`), and structured logging in Delivery catch blocks (`Q2-005`)
- [x] M5.3 Full Module 5 Delivery end-to-end CRUD + notification badge + webhook throttle + 3-context test suite (`tests/Feature/Module5DeliveryTest.php`)
- [x] M5.4 Module 5 Local Gate: full PHPUnit, JS tests, `npm run build`, `ai:eval --validate`, `docs/quality/GATE_MODULE_5.md`, tag `qa-module-5-done`, push
- [x] M5.5 Deploy Module 5 to simulation (`simulation.scalenowbd.com`) and run full live Delivery CRUD verification

## Module 6: Inventory (Done — Local Gate Green; Deploying to Simulation)
- [x] M6.0 Record Module 6 checklist & tag `qa-module-6-before`
- [x] M6.1 Fix P0 SSRF in `InventoryController::storeRemoteImage` (`Q4-001`/`Q8-004`), remove `dangerouslySetInnerHTML` (`Q4-009`), add `<Head>` titles on all Inventory pages (`Q8-005`)
- [x] M6.2 Add 1-click "Buy from Supplier" shortcut on Inventory Dashboard & Products (keeping Purchase as its own clean sidebar module)
- [x] M6.3 Full Module 6 Inventory CRUD + Supplier Purchase WAC + Online Order + POS money/stock reconciliation & SSRF test suite (`tests/Feature/Module6InventoryTest.php`)
- [x] M6.4 Local Gate Module 6, tag `qa-module-6-done`, push, deploy to simulation, and run full live Inventory + Money CRUD verification

## Module 7: Messages & AI Auto Reply (Done — Local Gate Green; Deploying to Simulation)
- [x] M7.0 Record Module 7 checklist & tag `qa-module-7-before`
- [x] M7.1 Reclaim vertical chat thread height on desktop & mobile without changing/breaking existing Inbox design + auto-grow reply textarea so full "Insert Product Info" text is visible
- [x] M7.2 Fix `Q8-002` (Inbox polling + tab visibility pause), `Q8-005` (`<Head>` titles on all `/messages/*` pages), `Q6-NEW-001` (strip `zernio` from seller translations/Ziggy), `Q2-006` (AI jobs `$tries`/`$backoff`/`failed()`), and `Q2-007` (`ai:process-pending` `withoutOverlapping`)
- [x] M7.3 Full Module 7 Messages & Chat end-to-end test suite (`tests/Feature/Module7MessagesTest.php`) covering chat flow, takeover, badges, zero-zernio, cross-tenant, and 3 contexts
- [x] M7.4 Local Gate Module 7, tag `qa-module-7-done`, push, deploy to simulation, and verify live chat system end-to-end

## Module 8: Settings, Security & Templates (Done — Local Gate Green; Simulation Deployed & Verified)
- [x] M8.0 Tag `qa-module-8-before` and full codebase scan
- [x] M8.1 Sync Admin & Seller sidebar Settings dropdowns (`RouteRegistry.php`, `AppLayout.jsx`), remove duplicate `Merchant Profile`, rename `Features & Menu` -> `Seller Menu Access`
- [x] M8.2 Full shadcn/ui (`#411550`) redesign of Seller & Admin Settings (`Index.jsx`, `settings.css`, `PaymentGatewayForm.jsx`, `StaffRoles.jsx`, `AdminSellerMenusPanel.jsx`, `ZernioSettingsCard.jsx`, `PlatformDynamicSettings.jsx`) including full-width tabs, unified 4-tab Business & Merchant, and 4-channel Messaging workspace
- [x] M8.3 Security & audit fixes: `Q4-005` (`SecurityHeaders`), Step 1.4, `Q2-008`, `Q4-010` + `OWNER_ENV_CHECKLIST.md`, `Q4-004` (`axios` 0 vulns), `Q4-003` (safe patch/minor Composer updates + `DEPENDENCY_UPDATE_NOTES.md`), `Q1-003`, `Q6-003`, `Q2-004` badges
- [x] M8.4 `Module8SettingsSecurityTemplatesTest` (CRUD + Package -> Landing/Pricing/Register E2E + Security), Local Gate, tag `qa-module-8-done`, push, deploy & live-verify on simulation

## Module 9: Storefront, WooCommerce & Gemini AI Integration (Done — Local Gate Green; Deploying to Simulation)
- [x] M9.0 Tag `qa-module-9-before` and full Storefront backend/frontend/AI scan
- [x] M9.1 New Storefront Products sub-menu (`/storefront/products`) auto-synced from Inventory with All vs Selected mode, per-product visibility, featured, bulk actions, and `ProductCategory` sync
- [x] M9.2 Unified Pages & Store Editor (`/storefront/pages` + `Editor.jsx`) with Page Types, editable Custom URL slugs, reserved slug guard, and Editor topbar Page Switcher + New Page modal
- [x] M9.3 Real Gemini AI Integration for Storefront (`POST /storefront/ai/command` + `styleTokens` -> `StorefrontTheme` CSS variables + live iframe bridge) AND Header `"Ask Scalenow Bd"` (`POST /assistant/ask` + `AskDrawer`)
- [x] M9.4 Audit fixes: `Q5-003` mobile 390px wizard overlap, `Q4-002` route throttles, `Q4-008` UTF-8 sanitizer & Blade `@js()` escaping, `Q8-002` visibility-aware polling, `Q1-002` shared `storefrontApi.js`, `Q2-006` Woo jobs `failed()`/`$timeout`/`$backoff`, `Q2-007` `storefront:lapse-sweep` `withoutOverlapping`
- [x] M9.5 `Module9StorefrontTest` + 27-file regression suite (188/188 pass), `ai:eval` (320/320), Local Gate `GATE_MODULE_9.md`, tag `qa-module-9-done`, push, deploy & live-verify on simulation

## Step 1: Security P0 and P1
- [ ] 1.1 `Q4-001` / `Q8-004` SSRF in `InventoryController::storeRemoteImage` + audit all server-side fetches
- [ ] 1.2 `Q4-002` Throttle middleware on 16 unthrottled API/webhook routes
- [ ] 1.3 `Q4-005` Configurable HTTP Security Headers middleware (CSP Report-Only on app routes)
- [ ] 1.4 Verify & fail-close dev backdoors (`dev-login`, `public/dev-autofill.js`, etc.)
- [ ] 1.5 `Q4-006` Targeted mass-assignment controller audit & fixes
- [ ] 1.6 `Q4-008` Verify `{!! !!}` in `home.blade.php` / `page.blade.php` + `Q4-009` remove `dangerouslySetInnerHTML`
- [ ] 1.7 `Q4-007` AmarSMS callback scoping, throttle & documentation
- [ ] 1.8 `Q4-010` Production-safe session defaults + `docs/quality/OWNER_ENV_CHECKLIST.md`
- [ ] Step 1 Gate: `GATE_STEP_1.md`, tag `qa-step-1-done`

## Step 2: Dependency Advisories
- [ ] 2.1 `Q4-003` Composer advisories reachability audit & safe patch/minor updates
- [ ] 2.2 `Q4-004` `axios` advisory update
- [ ] 2.3 Full regression + Playwright smoke + `docs/quality/DEPENDENCY_UPDATE_NOTES.md`
- [ ] Step 2 Gate: `GATE_STEP_2.md`, tag `qa-step-2-done`

## Step 3: Live Bugs and Runtime Performance
- [ ] 3.1 `Q7-002` PhoneHost / `phone.js` entitlement flag & stop 403 polling loop
- [ ] 3.2 `Q8-003` Fix `phone.js` timer leak + unit test
- [ ] 3.3 `Q8-002` Inbox & WooConnectSection polling intervals + tab visibility pause
- [ ] 3.4 `Q7-003` Fix Admin View-as-Seller flow & StoreSetupGate context
- [ ] 3.5 `Q2-007` Add `withoutOverlapping(N)` with short expiry to 7 scheduled commands
- [ ] 3.6 `Q2-006` Jobs `$tries`, `$backoff`, `failed()` handlers (idempotency-safe)
- [ ] 3.7 `Q2-005` Structured logging in 58 swallowed catch blocks
- [ ] Step 3 Gate: `GATE_STEP_3.md`, tag `qa-step-3-done`

## Step 4: Money and Data Correctness
- [ ] 4.1 `Q3-001` Atomic invoice numbering per decision 0.1(a) + concurrency test
- [ ] 4.2 `Q2-008` Replace direct `env()` calls outside `config/` with `config()`
- [x] 4.3 `Q3-002` & `Q3-003` Finance double query & SQL unsettled payouts (fixed in Finance Step 4.2 via `FinanceReportingService::staleUnsettledPayouts()` and single `accountsPayload()` call)
- [ ] 4.4 `Q3-005` Write `docs/quality/AUTOPICK_CLAIM_DESIGN.md` (DEFERRED)
- [ ] 4.5 Re-run Step 0.5 characterization tests
- [ ] Step 4 Gate: `GATE_STEP_4.md`, tag `qa-step-4-done`

## Step 5: Settings, Messaging and Menu Cleanup
- [ ] 5.1 `Q2-004` Verify & badge stored-only admin forms
- [ ] 5.2 `Q1-003` Deduplicate Settings search catalog
- [ ] 5.3 `Q6-003` Bangla search keywords (`টাকা`, etc.) & single Facebook Page card
- [ ] 5.4 `Q1-006` Hide task/support placeholder menus per decision 0.1(b)
- [ ] 5.5 `Q1-005` Document coupon locations
- [ ] 5.6 Log follow-ups
- [ ] Step 5 Gate: `GATE_STEP_5.md`, tag `qa-step-5-done`

## Step 6: UX for Non-Technical Sellers
- [ ] 6.1 `Q6-001` Produce `docs/quality/UX_WORDING_PROPOSAL.md` (stop for approval) then apply
- [ ] 6.2 `Q3-004` Friendly Bangla exception helper & replace 46 raw `$e->getMessage()` leaks
- [ ] 6.3 Friendly Bangla Call Center inactive page per decision 0.1(c)
- [ ] 6.4 `Q0-003` Add Hind Siliguri Bangla font & check line-height clipping
- [ ] 6.5 `Q8-005` & `Q0-002` Page `<Head>` titles, favicon 404 fix, commit verified `public/.htaccess`
- [ ] 6.6 `Q5-003` & `Q5-004` Mobile overlap in `/storefront/wizard` and dashboard chart labels
- [ ] 6.7 Audit & fix empty/loading/error states on 10 key pages
- [ ] Step 6 Gate: `GATE_STEP_6.md`, tag `qa-step-6-done`

## Step 7: Design Consistency
- [ ] 7A Produce `docs/quality/DESIGN_STANDARD.md` & screenshots (stop for approval)
- [ ] 7B Shared primitives & Tailwind tokens + unit tests + admin-only preview
- [ ] 7C Migration in 10 waves with before/after screenshots at 1440 & 390
- [ ] Step 7 Gate: `GATE_STEP_7.md`, tag `qa-step-7-done`

## Step 8: Performance
- [ ] 8.1 `Q8-001` Lazy-load PhoneHost/JsSIP & audit shared chunk sizes
- [ ] 8.2 `Q8-005` Diagnose & fix ~333 asset requests on `/` and `/pricing`
- [ ] 8.3 Lighthouse before/after on 10 key pages
- [ ] 8.4 Polling budget calculation for 100 sellers
- [ ] Step 8 Gate: `GATE_STEP_8.md`, tag `qa-step-8-done`

## Step 9: Safe Cleanup
- [ ] 9.1 `Q1-004` Delete 7 unused Breeze components
- [ ] 9.2 `Q1-002` Consolidate storefront `xsrf()`/`call()` helper
- [ ] 9.3 `Q6-002` Verify/clean `SkaleUp` references safely
- [ ] 9.4 Ranked list of duplicates (`Q1-001`) & big files (`Q0-004`)
- [ ] 9.5 Write `docs/quality/NEXT_PROGRAM.md`
- [ ] Step 9 Gate: `GATE_STEP_9.md`, tag `qa-step-9-done`

## Step 10: Final Regression and Readiness
- [ ] 10.1 Full PHPUnit, JS tests, build, `ai:eval`, characterization suite
- [ ] 10.2 Full audit re-crawl (4 roles, 25 scenarios, axe, Lighthouse, mobile 390/360, headers, zernio, dev 404, messaging regression)
- [ ] 10.3 Update `FINDINGS_INDEX.md` and `PRODUCTION_READINESS_CHECKLIST.md`
- [ ] 10.4 Write `docs/quality/PRODUCTION_STEPS_FOR_OWNER.md`
- [ ] 10.5 Cleanup simulation test rows & restore settings; tag `qa-step-10-done`
