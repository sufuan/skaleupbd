# Scalenow Bd QA Fix Program: Local Gate Module 2 (Dashboard, Admin/Sellers, Notifications & Shell)

**Date:** 2026-12-24
**Branch:** `ui-redesign`
**Range:** `qa-module-2-before` (`aeb7147`) .. `qa-module-2-done`
**Environment:** Local Windows (Laragon PHP 8.4 with `pdo_sqlite` + `sqlite3`, `-d memory_limit=2G`, Node.js, Vite 8.3.8)
**Gate Verdict:** **GREEN (PASS)**

---

## 1. Real Verification Numbers: Baseline vs Module 1 vs Module 2

| Check | Baseline (`qa-baseline`) | Module 1 (`qa-module-1-done`) | Module 2 (`qa-module-2-done`) | Verdict |
|---|---:|---:|---:|---|
| **PHPUnit Full Suite** | 1,408 total / 1,402 pass / 4 fail / 1 error* / 1 skip (16,298 assertions) | 1,425 total / 1,423 pass / 0 fail / 1 error* / 1 skip (16,395 assertions) | **1,431 total / 1,429 pass / 0 fail / 1 error* / 1 skip** (16,543 assertions, 392,100 ms) | **GREEN (0 failures)** |
| **JS Unit Tests (7 files)** | 38 total / 37 pass / 1 fail | 38 total / 38 pass / 0 fail | **42 total / 42 pass / 0 fail** (448.25 ms) | **GREEN (100% pass)** |
| **Frontend Build (`npm run build`)** | PASS (2,696 modules) | PASS (16.24s, 0 errors) | **PASS** (6.31s, 0 errors) | **GREEN** |
| **AI Eval (`php artisan ai:eval --validate`)** | PASS (320 / 320) | PASS (320 / 320) | **PASS** (320 / 320 golden cases) | **GREEN** |

*\*Accepted local-only PHPUnit error: `Tests\Feature\WebPushTest::test_push_keys_command_sets_once_and_never_overwrites` (`RuntimeException: Unable to create the key` in local Windows OpenSSL `ECKey.php:160`). Zero failures across all 1,431 tests.*

---

## 2. Module 2 Completed Items

| Item | Finding / Scope | Commit | Status |
|---|---|---|---|
| M2.0 | Initialized Module 2 checklist & tagged `qa-module-2-before` | `aeb7147` | DONE |
| M2.1 | `M1-CRUD`: Full end-to-end Module 1 (Orders) CRUD + notification badge lifecycle test (Create -> Read -> Update -> Items CRUD -> Approve/Stock Reserve -> Blocklist CRUD -> Deliver/Archive/Unarchive -> Delete/Stock Release) | `47e42c8` | DONE |
| M2.2 | `Q7-003` (P1): Unblocked Platform Admin in View-as-Seller from `Create Storefront` sidebar & `/dashboard` lock (`storefrontOnboarding.js`, `step15Modules.js`, `AppLayout.jsx`, `Dashboard.jsx`); hardened `ViewAsController` (request-time admin guard + explicit `$request->session()->save()`) and `{ preserveState: false }` on `View shop` / `Exit view` buttons | `b111535` | FIXED |
| M2.3 | `M2-NOTIF`: Unified non-POS order bell notifications inside `OrderService::create()` (covering AI & WooCommerce, deduplicated via `firstOrCreate`), added View-as-Seller notification tenancy to `AppNotification::scopeVisibleTo`, `HandleInertiaRequests`, `NotificationController`, and `SidebarCountsService`; fixed 15s stale badge lag & stuck `seenPosted` watermark reset in `AppLayout.jsx` | `f538596` | FIXED |
| M2.4 | `Q5-004` (P2): Replaced 30 squished `flex: 1` X-axis spans (~10.8px each on 390px mobile) in `Dashboard.jsx` Order Counts chart with `pickChartDateTicks(slice, 5)` (`whiteSpace: nowrap`, keeping first & last dates intact) | `cf44297` | FIXED |
| M2.5 | `M2-E2E`: Added comprehensive end-to-end test suite (`tests/Feature/Module2DashboardAdminTest.php`, 5 tests, 106 assertions) verifying View-as-Seller E2E, multi-module notification badges & tenancy, EN/BN translation switching, Quick Search/nav isolation, Login/Logout lifecycle, Dashboard ranges/earnings, and Platform Admin/Sellers CRUD | `b78a3d5` | DONE |

---

## 3. Git Diff & Safety Review (`qa-module-2-before..HEAD`)
- **Database migrations:** None (0 schema changes; `orders` table untouched).
- **Production / Simulation touched:** None (local only).
- **Wave 0 Characterization Tests:** All 12/12 passed unchanged inside the 1,431-test full run.
- **Secrets exposed:** None.
