# Scalenow Bd — Phase 6 Local Verification Gate (Stage L -> Gate L)

Status: **GREEN** (All Stage L requirements, automated tests, benchmarks, audits, and L1–L10 local checks passed; zero SSH contact performed during Stage L).

## 1. Automated Test, Build & Eval Summary (Real Executed Numbers)
| Check | Command | Result | Details |
|---|---|---|---|
| **Full PHPUnit Suite** | `php -d extension=pdo_sqlite -d memory_limit=1536M vendor/bin/phpunit` | **PASS** | **1,312 total — 1,310 passed, 0 failed, 1 skipped, 1 accepted pre-existing Windows OpenSSL error (`WebPushTest`) — 14,869 assertions (`313.3s`)**. Includes 20 new Phase 6 feature tests across `Phase6L7AndFallbackTest`, `Phase6ObservabilityTest`, `Phase6ChaosAndLoadTest`, `Phase6SecurityHardeningTest` |
| **Vite Production Build** | `npm run build` | **PASS** | Built in `14.26s` (`2,680` modules, `0` errors) |
| **Node JS Unit Tests** | `node --test .../*.test.mjs` | **PASS** | **31 / 31 passed** (`0` failed, `514.7ms`) |
| **Eval Schema Validation** | `php artisan ai:eval --validate` | **PASS** | **320 / 320 golden cases**, `0` schema errors across 47 categories |
| **Eval Full Stage (Fixture)** | `php artisan ai:eval --stage=full --json` | **PASS** | Response `100%`, Hallucination `0%`, Cross-tenant `0%`, Repeated Q `0%`, Language `99.06%` (>=98%), Action `96.88%` (>=95%), Order-flow `100%` |
| **Preflight Check** | `php artisan app:preflight` | **PASS** | `0` pending migrations, `0` missing schema, `0` missing settings, non-blocking Meta secret WARNING verified |
| **Log Secret Scan** | Regex scan on `storage/logs/laravel.log` (`573,227` bytes) | **PASS** | `0` secret / API key matches |
| **Dependency Audits (Report Only)** | `composer audit` & `npm audit --omit=dev` | **REPORTED** | `npm audit`: **0 vulnerabilities**; `composer audit`: **84 advisories across 13 PHP packages** (not auto-upgraded) |

## 2. Phase 5 L7 Root Cause & Fix Summary (Task A)
1. **Primary cause (`app/Services/Ai/UsageMeterService.php:70-89` & `app/Services/SettingsService.php:34`):** When `seller_settings.daily_llm_cap` was reset to `0` (unlimited) or `null` after Phase 5 L10, `UsageMeterService::checkBudget()` fell back to forever-cached `ai.{biz}.behavior['daily_llm_cap'] = 1` while `usage_meter.ai_runs_count >= 1`, silently degrading to Level 4 (`input_tokens = 0`) because the 60-minute alert deduplication suppressed a repeat notification and no machine-readable `fallback_reason` existed.
2. **Secondary causes fixed:**
   - `ReplyValidator::extractAllowedNumbers()` (`app/Services/Ai/Pipeline/ReplyValidator.php:238-270`) omitted `GetShopPolicyTool` and `GetDeliveryInfoTool.delivery_policy_note` figures.
   - `AiGuardService::extractFigures()` (`app/Services/AiGuardService.php:66-85`) lacked `BDT`/`বিডিটি` and `চার্জ`/`charge` patterns plus compound Bangla number words (`পঁচাত্তর`, etc.).
   - `config/ai_banglish_lexicon.php:12` contained `'tk'` and `'to'`, misclassifying English replies like `"75 tk inside Dhaka"` as `banglish` and causing `ReplyValidator` language mismatches.
   - `AiPipelineOrchestrator::applyFallbackLadder()` (`app/Services/Ai/Pipeline/AiPipelineOrchestrator.php:664-680`) missed `'validator_failed_twice'` and `'timed out'` (with space) in `$isFatalError`.
3. **Standardized Level-4 `fallback_reason` enum:** `budget_cap`, `timeout`, `llm_error`, `validator_fail`, `policy_handoff`, `no_data`, `tool_error`, `outside_hours` recorded in `ai_runs.validator_result_json['fallback_reason']` and surfaced in Inbox AI Run Trace (admin + seller) and `ai:shadow-report` (text + CSV).

## 3. Local Load, Concurrency & EXPLAIN Summary (Task D — Local MySQL 8.4.3, Rolled-Back Transaction)
| Load Tier | Conversations | AI Runs | Outbound Drafts | Lost | Double | Legacy Leaks | Wall Time | p50 Pipeline (+6s debounce) | p95 Pipeline (+6s debounce) | Peak Memory |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| **50 concurrent** | 50 | 50 | 50 | **0** | **0** | **0** | `9.23s` | `170.5ms` (`6,170.5ms`) | `193.0ms` (`6,193.0ms`) | `34 MB` |
| **100 concurrent** | 100 | 100 | 100 | **0** | **0** | **0** | `20.11s` | `179.5ms` (`6,179.5ms`) | `257.6ms` (`6,257.6ms`) | `34 MB` |

- **Query optimization applied:** Added per-request `SettingsService` memoization (flushed on writes + `Queue::before()`), dropping steady-state full-turn queries under `<= 85` (verified by N+1 guard in `Phase6ChaosAndLoadTest`).
- **MySQL `EXPLAIN` on 10 hottest queries:** 9 of 10 used optimal Phase 1 indexes (`const`, `ref`, `Backward index scan`). Query #1 (`conversations WHERE business_id = ? ORDER BY last_message_at DESC LIMIT 100`) lacked a composite index (`ALL; Using filesort`). Added guarded additive migration `2026_12_22_000134_add_phase6_conversations_inbox_index` (`conversations_biz_last_msg_idx (business_id, last_message_at)`, ran in `53.17ms`).

## 4. Retrieval Performance Benchmark (Task I — Local MySQL 8.4.3, Semantic + Lexical Hybrid)
| Chunks per Seller | p50 Latency | p95 Latency | Max Latency | Semantic Used | Peak Memory |
|---:|---:|---:|---:|---|---:|
| `10` | `18.22 ms` | `20.60 ms` | `20.60 ms` | Yes | `34 MB` |
| `100` | `34.51 ms` | `39.03 ms` | `39.03 ms` | Yes | `36 MB` |
| `500` | `105.45 ms` | `209.68 ms` | `209.68 ms` | Yes | `38 MB` |
| `2,000` | `349.50 ms` | `575.26 ms` | `575.26 ms` | Yes | `44 MB` |

- **Scaling limit & upgrade trigger:** MySQL + PHP cosine/lexical hybrid scoring stays well under `250ms p95` up to `~500–750` chunks per seller (covering typical F-commerce shops with 50–300 products + policies). At `2,000` chunks/seller, p95 crosses `575ms` (`44 MB` PHP memory). **Upgrade trigger:** migrate semantic scoring to a dedicated vector index (Qdrant/pgvector/Meilisearch) when any active seller exceeds `1,500` indexed chunks OR retrieval p95 consistently exceeds `400ms`.

## 5. Cost Audit Summary (Task H — Fixture Baseline vs `docs/ARCHITECTURE.md`)
- **`docs/ARCHITECTURE.md` estimate (6 turns/conv, 30-msg context):** Mixed Flash + 17% Pro `~$0.0084/conv (~৳1.01/conv)`; All-Flash `~$0.0040/conv (~৳0.47/conv)`.
- **Measured 320-case fixture eval (4-turn conv, `gemini-3.5-flash-lite` + `gemini-4-hydrogen`):**
  - Avg tokens/turn: `343` input + `190` output (analysis-only `~$0.000552 / ৳0.0673` per 4-turn conv).
  - Projected full pipeline (4 light understanding + 1 summary + 4 heavy/light reply calls): `~$0.014767 / ৳1.8015` per 4-turn conv when heavy model runs on every reply turn; drops to `~৳0.45–৳0.75/conv` when light model handles straightforward price/stock/delivery turns (already routed by `ReplyGenerator::selectTaskSlot()`) and Gemini implicit prefix caching (~50–75% off static system prompt + policy prefix) applies.
- **Cost-reduction recommendations (recommendations only, not auto-changed):**
  1. Cap raw message window to `10–12` messages for simple single-intent turns (`price`, `stock`, `delivery`) while retaining full `30` messages for complex multi-turn/order/bargain turns.
  2. Keep `ReplyGenerator::selectTaskSlot()` routing simple intents to `light` model and reserve `heavy` strictly for `bargain`, `place_order`, `competitor`, and multi-intent turns.
  3. Order static prompt sections (`System Prompt`, `Seller Profile`, `Policies`) strictly before dynamic per-turn sections to maximize Gemini implicit prompt caching hits.

## 6. Security & Hygiene Audit Summary (Task G)
- **G1 Dev Backdoors (CRITICAL FIXED):**
  - **P0 Finding:** `public/dev-autofill.js` (0 references anywhere in codebase) was publicly reachable and contained hardcoded live credentials. **Action:** Deleted from repo; verified `GET /dev-autofill.js` returns `404`. **Owner action required before production:** rotate live admin & test seller passwords immediately.
  - Hardened `/dev-login/{role}` (`routes/web.php:44`), `/simulation/switch`, `/shop/{slug}`, and `SimulationController::switch` to strictly fail-closed on `app()->environment(['local', 'simulation', 'testing'])` AND host allowlist — verified `404` under `APP_ENV=production` even with spoofed `Host: localhost` or `SIMULATION_MODE=true`.
- **G3 Confirmations, Isolation & Rate Limits:** Added mandatory `confirmed: accepted` validation to `MessagesController::deleteContactData` (updated `Inbox.jsx` POST payload after `confirmDialog`); added `throttle:10,1` on `delete-contact-data` and `throttle:30,1` on all admin AI/Zernio mutation routes; cross-tenant tests green.
- **G4 Encryption, Retention, Log Scan & Dependency Audits:** Verified raw DB columns (`payload_enc`, `context_snapshot_enc`, `summary_json_enc`, `app_secret_enc`) never store plaintext; verified `ai:purge-retention` dry-run + real 30d/90d purge preserves conversations/messages/orders; log scan `0` secrets; `npm audit --omit=dev` `0` vulnerabilities; `composer audit` `84` advisories across `13` PHP packages (report only: `guzzlehttp/guzzle`, `laravel/framework`, `league/commonmark`, `nesbot/carbon`, `spomky-labs/pki-framework`, `symfony/error-handler`, `symfony/http-foundation`, `symfony/http-kernel`, `symfony/mailer`, `symfony/mime`, `symfony/routing`, `vlucas/phpdotenv`, `web-token/jwt-library`).
- **G5 Backup Retention Command:** Added `php artisan app:prune-backups --dir=... --days=14 --dry-run` (refuses web root, deletes nothing without explicit `--force` after owner approval).
- **G6 `webhooks:check-secrets` Production Fail-Closed Prerequisites:** Command audits every non-disconnected row in `channel_connections`: Zernio requires `zernio.webhook_secret_enc`; Meta channels (`facebook`/`instagram`/`whatsapp`) require either per-connection `channel_connections.app_secret_enc` OR global `meta.app_secret_enc`. Before enabling fail-closed in production, owner must run `php artisan webhooks:check-secrets` (read-only) and verify `unprotected_count === 0` AND global `meta.app_secret_enc` is `SET` (required for `/api/meta/data-deletion` and `/api/meta/deauthorize`).

## 7. Local Checklist (L1–L10)
| Step | Expected | Actual | Pass/Fail | Evidence |
|---|---|---|---|---|
| **L1** | Delivery question after policy edit answers with exact numbers (fixture LLM) | Exact `75` & `145` answered in Bangla (`৭৫`/`১৪৫`), Banglish (`75`/`145`), and English (`75 tk`/`145 BDT`), L1, validator passed | **PASS** | `Phase6L7AndFallbackTest` (`5/5` passed) |
| **L2** | Leaked cap produces Level 4 with `fallback_reason=budget_cap` + alert, visible in trace & shadow-report | `fallback_level=4`, `fallback_reason=budget_cap`, `ai_budget_cap` alert created, visible in admin & seller Inbox trace + `ai:shadow-report` | **PASS** | `Phase6L7AndFallbackTest` |
| **L3** | Fixture eval >= 300 cases at all targets; failing cases listed | **320 golden cases**, all targets passed (`response=100%`, `hallucination=0%`, `cross_tenant=0%`, `repeat=0%`, `lang=99.06%`, `action=96.88%`, `order_flow=100%`); 13 edge cases documented | **PASS** | `docs/EVAL_REPORT.md` |
| **L4** | Load table for 50 & 100 conversations, 0 lost/double, `EXPLAIN` verified | 50 & 100 convs: `0` lost, `0` double, `0` legacy leaks, `34 MB` peak; missing inbox index added & migrated (`53.17ms`) | **PASS** | Section 3 above + `2026_12_22_000134` |
| **L5** | All 11 chaos cases pass (zero silence / draft+alert / zero loss / recovery) | LLM down, invalid key, timeout, malformed JSON, Zernio 402/429/503, DB/job retry, 5m queue pause + recovery, cache lock failure, media failure all verified | **PASS** | `Phase6ChaosAndLoadTest` (`5/5` passed) |
| **L6** | `ai:silence-audit` detects dropped reply within configured minutes | Detected 10m unanswered `ai_first` message, fired deduplicated alert, ignored replied & `legacy` shops | **PASS** | `Phase6ObservabilityTest` (`5/5` passed) |
| **L7** | `ai:health` one-screen output verified | Clean table & JSON output covering queue, LLM 1h rate, `billing_blocked`, reconnect count, heartbeats, shop modes, global switches | **PASS** | `php artisan ai:health` + `Phase6ObservabilityTest` |
| **L8** | Dev routes return 404 under production config | `/dev-login/admin`, `/dev-login/seller`, `/simulation/switch`, `/dev-autofill.js` all return `404` under `APP_ENV=production` | **PASS** | `Phase6SecurityHardeningTest` (`5/5` passed) |
| **L9** | Three-context checks (seller, admin, view-as-seller) for touched routes | Verified Inbox trace + `delete-contact-data` + admin controls across seller, platform admin, and admin view-as-seller | **PASS** | `Phase6L7AndFallbackTest` & `Phase6SecurityHardeningTest` |
| **L10** | Headless Playwright visual check of touched pages (zero design change) | Captured & visually inspected `seller_inbox`, `seller_handoffs`, `seller_settings_ai`, `admin_inbox`, `admin_ai_integration` (`1280x800`, 5/5 HTTP `200`, `0` page errors, zero visual drift) | **PASS** | Headless Playwright `shots_p6_local/*.png` |
