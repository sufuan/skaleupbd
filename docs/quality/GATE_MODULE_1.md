# Scalenow Bd QA Fix Program: Local Gate Module 1 (Orders)

**Date:** 2026-12-24
**Branch:** `ui-redesign`
**Range:** `qa-module-1-before` (`8c51990`) .. `qa-module-1-done`
**Environment:** Local Windows (Laragon PHP 8.4 with `pdo_sqlite` + `sqlite3`, `-d memory_limit=2G`, Node.js, Vite 8.3.8)
**Gate Verdict:** **GREEN (PASS)** *(visual browser screenshots pending Chrome remote-debugging approval or simulation deploy check; honestly listed under Owner Must Verify)*

---

## 1. Real Verification Numbers: Baseline vs Step 0 vs Module 1

| Check | Baseline (`qa-baseline`) | Step 0 (`qa-step-0-done`) | Module 1 (`qa-module-1-done`) | Verdict |
|---|---:|---:|---:|---|
| **PHPUnit Full Suite** | 1,408 total / 1,402 pass / 4 fail / 1 error* / 1 skip (16,298 assertions) | 1,420 total / 1,418 pass / 0 fail / 1 error* / 1 skip (16,405 assertions) | **1,425 total / 1,423 pass / 0 fail / 1 error* / 1 skip** (16,395 assertions, 388,473 ms) | **GREEN (0 failures)** |
| **JS Unit Tests (6 files)** | 38 total / 37 pass / 1 fail | 38 total / 38 pass / 0 fail | **38 total / 38 pass / 0 fail** (876.96 ms) | **GREEN (100% pass)** |
| **Frontend Build (`npm run build`)** | PASS (2,696 modules) | PASS (2,696 modules, 16.05s) | **PASS** (16.24s, 0 errors; `Orders/Dashboard.jsx` cleanly removed) | **GREEN** |
| **AI Eval (`php artisan ai:eval --validate`)** | PASS (320 / 320) | PASS (320 / 320) | **PASS** (320 / 320 golden cases) | **GREEN** |

*\*Accepted local-only PHPUnit error: `Tests\Feature\WebPushTest::test_push_keys_command_sets_once_and_never_overwrites` (`RuntimeException: Unable to create the key` in local Windows OpenSSL `ECKey.php:160`). Zero failures across all 1,425 tests.*

---

## 2. Module 1 Completed Items

| Item | Finding / Scope | Commit | Status |
|---|---|---|---|
| M1.0 | Saved approved module-by-module plan (`MODULE_IMPLEMENTATION_PLAN_BN.md`) and Step 0.1 owner decisions; tagged `qa-module-1-before` | `8c51990` | DONE |
| M1.1 | `Q3-001` Atomic per-shop invoice numbering (`OrderService::nextInvoice` + `SettingsService` cache bypass + seamless seeding from existing shop invoices, zero `orders` schema change) | `55547b6` | FIXED |
| M1.2 | `M1-DASH` Removed `Orders Dashboard` from Orders sidebar menu (`RouteRegistry::MENU`), deleted unused `Orders/Dashboard.jsx`, redirected `/orders/dashboard` cleanly to `/orders` preserving query filters | `1c06e57` | FIXED |
| M1.3 | `Q3-004` / `Q2-005` / `Q4-006` (Orders scope): created shared `app/Support/UserError.php` (Bangla error + safe `ERR-XXXXXX` ref + phone masking & secret redaction), hardened `OrderController::refundAdvance()`, added structured `Log::warning()` to all 5 swallowed catch blocks in `OrderService.php`, verified zero `$request->all()` leaks in Orders controllers | `6ea73eb` | FIXED (Orders scope) |
| M1.4 | `M1-TABLE` Order List (`/orders`) fixes with zero design breakage: 12 status COUNT queries -> 1 `GROUP BY status` query; `Connect PBX` gated behind `pbx.has_pack` (stops 403 link for sellers without Call Center pack); search input clear immediately reloads full list from server; Bulk Action dropdown restricted to the 5 actionable transitions; subtle sticky Actions edge shadow & max-width breathing room in `design-system.css` | `32a40c3` | FIXED |
| M1.5 | `Q3-005` Auto Pick claim lock design note (`docs/quality/AUTOPICK_CLAIM_DESIGN.md`) recommending additive `order_pick_claims` table without touching `orders` | `83d67d3` | DEFERRED |

---

## 3. Browser Inspection Honesty Note
- A local Chrome inspection via `browser` subagent timed out waiting for the user to approve Google Chrome's "Allow remote debugging?" dialog (`context deadline exceeded` on `list_pages`).
- Per honesty rules, no unviewed browser screenshot is claimed. Visual spot-check of `/orders` at `1440px` and `390px` across Seller, Admin, and Admin View-as-Seller is explicitly listed under "Owner must test" (or will be captured live once the owner approves remote debugging / deploys Module 1 to simulation).

---

## 4. Git Diff & Safety Review (`qa-module-1-before..HEAD`)
- **Database migrations:** None (0 schema changes; `orders` table untouched).
- **Production / Simulation touched:** None (local only).
- **Wave 0 Characterization Tests:** All 12/12 passed unchanged inside the 1,425-test full run.
- **Secrets exposed:** None.
