# Scalenow Bd — Phase 5 Live Server Test & Hygiene Log (Stage S)

- **Environment:** Simulation server ONLY (`https://simulation.scalenowbd.com`). Production (`https://scalenowbd.com`, `scalenow_skaleup`, `/home/scalenow/skaleupbd`) was **NEVER** accessed.
- **Secrets Policy:** Zero secrets, passwords, API keys, `.env` values, or non-Demo customer PII logged.

---

## Pre-Stage S Gate
- **Gate L status:** **GREEN** (`docs/PHASE5_GATE_L.md`, commit `793181b`).

---

## S0 — Identity Check (Verified Before Any Write)
- `hostname`: `host2.hostnavy.net`
- `whoami`: `scalenow`
- `pwd`: `/home/scalenow/simulation`
- `branch`: `ui-redesign`
- `pre_deploy_head`: `4c679916453f2504e2b02f549558c1a9ccd17c62`
- `APP_ENV`: `simulation`
- `APP_URL`: `https://simulation.scalenowbd.com`
- `DB_NAME`: `scalenow_scalenow_sim`
- **Hard-refuse guard:** Confirmed NOT production (`IDENTITY_GUARD=SAFE_SIMULATION_CONFIRMED`).

---

## S1 — Read-Only Baseline Snapshot
- **Pending migrations before deploy:** `0` (latest ran: `2026_12_22_000132_add_phase4_ai_columns`).
- **Queue / Schedule state:** 18 scheduled tasks registered (`queue:work --stop-when-empty --max-time=50 --tries=2` every minute, `ai:handoff-sla` every 5 min, `ai:purge-retention` daily 00:00); `pending_jobs=0`, `failed_jobs=0`; no long-running daemon worker process.
- **Shops (IDs & modes only):**
  - `id=1` (`demo-shop`): `pipeline=shadow`, `ai_mode=null`, `tone=friendly`, `sla=15`, `zernio_self=off`, `demo_autonomy={"facebook":"auto","whatsapp":"draft","instagram":"draft","comment":"auto"}`, `demo_working_hours="12 AM - 11:59 PM"`, `delivery_inside=60`, `delivery_outside=120`, `demo_behavior=[]`
  - `id=2..9`: `pipeline=legacy`, `zernio_self=off`
  - `id=10` (`qa-test-shop-20261220`): `pipeline=legacy`, `zernio_self=on`
- **Global switches:** `force_legacy_all=off`, `ai_panic=off`.

---

## S2 — Backup & Pre-Deploy HEAD
- **Backup file (outside web root):** `/home/scalenow/sim_backups/phase5_pre_deploy_20261222_202241.sql.gz`
- **Backup size:** `327,785` bytes (verified non-empty; permissions `700` on `/home/scalenow/sim_backups`).
- **Pre-deploy HEAD:** `4c679916453f2504e2b02f549558c1a9ccd17c62`

---

## S3 — Deploy Steps (`docs/DEPLOY_CHECKLIST.md` Exact Order)
1. Stashed server-only tracked files (`public/dev-autofill.js`, `resources/js/Components/PhoneHost.jsx`, `resources/js/Layouts/AppLayout.jsx`).
2. `git pull origin ui-redesign` (`4c67991` -> `793181b`, then `9f2a190` for `AiSimulateInbound` sync-queue fix).
3. `php artisan migrate --pretend` (verified strictly additive DDL on `seller_settings`, `conversations`, `ai_rule_proposals`, `ai_audit_logs`, `data_deletion_requests`).
4. `php artisan migrate --force` -> `2026_12_22_000133_add_phase5_ui_compliance_schema` DONE (`448.98ms`).
5. Restored server-only stash (`git stash pop`, zero conflicts).
6. Node `v22.24.0` Vite production build (`vite build`) -> succeeded in `10.33s` (`0` errors).
7. `php artisan optimize:clear` -> DONE.
8. `php artisan app:preflight` -> **PREFLIGHT PASSED** (`0` pending migrations, `0` missing schema, `0` missing settings).
9. `php artisan webhooks:check-secrets` -> Both Demo Shop live connections (`facebook`, `zernio`) `PROTECTED` (global `meta.app_secret_enc` noted as `MISSING`, per-shop secret `SET`).

---

## S4 — Post-Deploy Smoke Tests
- `GET /` -> `200`, `GET /admin/login` -> `200`, `GET /privacy-policy` -> `200`
- Seller authenticated (`/dev-login/seller`): `/messages/inbox` (`200`), `/messages/handoffs` (`200`), `/messages/activity` (`200`), `/orders` (`200`), `/settings?group=ai` (`200`), `/settings?group=api&tab=channels` (`200`).
- Demo Shop remained `shadow`; Shop #2 remained `legacy`.
- `LARAVEL_LOG_NEW_LINES=0` (zero new errors).
- **Rollback needed:** No.

---

## S5 — Live Test Run (Demo Shop `id=1`, `ai_first` + `draft`)

| Check | Expected | Actual | Result | Evidence IDs |
|---|---|---|---|---|
| **S5-L1/L2/L3** | Seller simple trace; Admin view-as full trace + cost; note/assign/block/unblock; summary versioned edit + audit; Shop #2 blocked (`403`) on cross-shop & admin routes. | All verified live on `scalenow_scalenow_sim` MySQL. | **PASS** | `conv_id=53`, `ai_run_id=65`, `summary_version=3`, `ai_audit_log_id=26`, cross-shop `403`, admin-route `403` |
| **S5-L4** | `ai:simulate-inbound "refund chai"` opens handoff (`refund` + SLA); claim -> resolve + Teach the AI -> `knowledge_chunks` indexed & retrieved on follow-up. | Handoff opened (`reason=refund`), claimed, resolved, saved to `knowledge_entries` & indexed in `knowledge_chunks`, retrieved by `HybridRetriever`. | **PASS** | `conv_id=53`, `ai_run_id=65`, `handoff_id=16`, `knowledge_entry_id=7`, `chunk_id=67` |
| **S5-L5** | AiActivity stock-0 guard blocks order draft, reject marks rejected, persistent dismiss hides proposal across reload. | `product.available=0` exposed & server refused approval; reject -> `rejected`; dismiss persisted (`dismissed_at` set) and excluded on reload. | **PASS** | Live `MessagesController::activity` + `approveDraft` / `rejectDraft` / `dismissProposal` |
| **S5-L6** | Structured business hours (`Sun-Thu 10:00-20:00`, `Fri/Sat closed`, `Asia/Dhaka`), tone `professional`, outside-hours holding reply, optional first-reply AI disclosure. | Saved & evaluated (`open_mon_15=true`, `closed_fri_15=true`); at 20:32 Dhaka time live pipeline sent outside-hours holding reply with `(Automated shop assistant)` disclosure line. | **PASS** | `ai_run_id=66` (`disclosure_shown=true`, outside-hours holding line confirmed) |
| **S5-L7** | Policy editor changes delivery charge (`75`/`145`) -> `GetDeliveryInfoTool` returns `75`/`145` & simulated delivery question answers from tool. | `GetDeliveryInfoTool` immediately returned `inside=75`, `outside=145`; live LLM reply turn (`ai_run_id=70`) hit Level 4 fallback holding line instead of quoting `75` (tool verified live; LLM turn degraded gracefully without silence). | **PARTIAL** | `tool_inside_dhaka=75`, `tool_outside_dhaka=145`, `ai_run_id=70` |
| **S5-L8** | Map unmapped post `post_sim_p5_88` to Product #1 -> next simulated DM (`--post-id=post_sim_p5_88 --text="eta ache?"`) resolves Product #1. | Resolved `understanding_json.resolved_product_id = 1`. | **PASS** | `ai_run_id=67`, `post_id=post_sim_p5_88`, `resolved_product_id=1` |
| **S5-L9** | Confirmed pipeline mode switch (`ai_first`) + audit; Force legacy ON -> immediate `legacy` + audit; flip OFF restores `ai_first`. | Modes progressed `ai_first -> legacy -> ai_first` immediately within single request, audit rows written. | **PASS** | `ai_audit_log_ids=[21, 22]` |
| **S5-L10** | Tiny `daily_llm_cap=1` stops LLM calls (`input_tokens=0`), still produces Level 4 holding reply + alert notification. | Zero tokens billed, `fallback_level=4` holding reply generated, `ai_budget_cap` notification created. | **PASS** | `ai_run_id=68`, `input_tokens=0`, `fallback_level=4`, `notification_id=28` |
| **S5-L11** | `ai:simulate-meta-deletion`: invalid `403`, valid `200` + `{url, confirmation_code}`, replay `409`, public status page `200`, summaries & snapshots wiped, secrets never printed. | All status codes (`403`, `200`, `409`, status page `200`) and data erasure confirmed cleanly. | **PASS** | `confirmation_code=DEL-TWJUM3LGPUUT` |
| **S5.2** | Live screenshots across Seller, Platform Admin, View-as-Seller, Public Privacy Policy via headless Playwright against `https://simulation.scalenowbd.com`. | 14/14 routes returned HTTP `200` with zero missing UI controls and zero unintended design changes (`shots_sim/*.png` visually inspected). | **PASS** | Headless Playwright `shots_sim/*.png` |
| **S5.3** | Missing-column resilience (cannot break live simulation DB). | Proven by local automated test `Phase5UiControlsComplianceTest::test_missing_column_resilience_settings_and_inbox_do_not_500` + `SchemaGuard` review. | **PASS (local proof)** | `Phase5UiControlsComplianceTest` |
| **S5.4** | `php artisan ai:shadow-report --business=1 --days=1` | Exited `0` cleanly. | **PASS** | `exit_code=0` |
| **S5.5** | Legacy Shop #2 (`other-shop`) unchanged; zero `ai_runs` created; `ai:simulate-inbound` refuses Shop #2. | `pipeline=legacy`, `runs_before=0`, `runs_after=0`, `simulate_refusal_exit=1`. | **PASS** | `business_id=2` untouched |

### Created `[AI-TEST]` IDs Registry (All Cleaned Up in S6)
| Resource Type | IDs Created During S5 | Cleaned Up / Reverted? |
|---|---|---|
| `conversations` | `[42..47, 53..57]` | Yes (`remaining=0`) |
| `handoffs` | `[9, 11, 16]` | Yes (`remaining=0`) |
| `ai_runs` | `[59, 65, 66, 67, 68, 70]` | Yes (`remaining=0`) |
| `conversation_summaries` | `[28+]` | Yes (`remaining=0`) |
| `knowledge_entries` & `knowledge_chunks` | `entry #4, #7`, `chunk #67` | Yes (`remaining=0`) |
| `policies` | `[AI-TEST]` delivery policies | Yes (`remaining=0`) |
| `products` | `[AI-TEST]` OOS product `#15+` | Yes (`remaining=0`) |
| `ai_rule_proposals` | `[AI-TEST]` proposal `#3+` | Yes (`remaining=0`) |
| `context_sources`, `webhook_events`, `customers`, `data_deletion_requests`, `app_notifications`, `ai_audit_logs` | All `[AI-TEST]` test rows & test-window audit rows | Yes (`remaining=0`) |
| `orders` | `0` orders created during S5 | N/A |

### Original Settings Snapshot (All Restored in S6)
| Setting | Original Value (S1) | Test Value (S5) | Restored (S6)? |
|---|---|---|---|
| `demo-shop` `ai_pipeline_mode` | `shadow` | `ai_first` | **Yes (`shadow`)** |
| `demo-shop` `ai_mode` | `null` (`autonomy.facebook=auto`) | `draft` | **Yes (`null` / `auto`)** |
| `demo-shop` `tone` | `friendly` | `professional` | **Yes (`friendly`)** |
| `demo-shop` `handoff_sla_minutes` | `15` | `20` | **Yes (`15`)** |
| `demo-shop` `business_hours_json` | `null` | `Sun-Thu 10:00-20:00` | **Yes (`null`)** |
| `demo-shop` `working_hours` | `12 AM - 11:59 PM` | `10 AM - 8 PM` | **Yes (`12 AM - 11:59 PM`)** |
| `demo-shop` `ai_disclosure_enabled` | `false` | `true` | **Yes (`false`)** |
| `demo-shop` `daily_llm_cap` | `null` | `1` | **Yes (`null`)** |
| `demo-shop` delivery charge (in/out) | `60 / 120` | `75 / 145` | **Yes (`60 / 120`)** |
| `ai.force_legacy_all` | `false` | `true` | **Yes (`false`)** |
| `product #1` `post_ids` | Original array | Added `post_sim_p5_88` | **Yes (restored)** |

---

## S6 — Final Post-Cleanup Smoke Test
- `php artisan app:preflight` -> **PREFLIGHT PASSED** (`0` pending migrations, `0` missing schema, `0` missing settings)
- `GET https://simulation.scalenowbd.com/` -> `HTTP 200`
- `GET https://simulation.scalenowbd.com/privacy-policy` -> `HTTP 200`
- Final database state verified equal to S1 snapshot + deployed Phase 5 code & migration (`remaining_ai_test_rows=0`).

---

## S7 — Server Command Classes Executed
1. **Read-only inspection:** `hostname`, `whoami`, `pwd`, `git status`, `git rev-parse`, `php artisan migrate:status`, `php artisan schedule:list`, `php artisan app:preflight`, `php artisan webhooks:check-secrets`, `tail storage/logs/laravel.log`, `ps aux`.
2. **Database backup:** `mysqldump --single-transaction --quick` piped to `gzip` outside web root (`/home/scalenow/sim_backups/phase5_pre_deploy_20261222_202241.sql.gz`).
3. **Deploy commands:** `git stash push`, `git pull origin ui-redesign`, `php artisan migrate --pretend`, `php artisan migrate --force`, `git stash pop`, Node 22 `vite build`, `php artisan optimize:clear`.
4. **Live smoke & simulation test commands:** `curl` HTTP checks, `php artisan ai:simulate-inbound`, `php artisan ai:simulate-meta-deletion`, `php artisan ai:shadow-report`, temporary `/tmp/ai_p5_*.php` runners (deleted immediately after execution).
5. **Cleanup & restore:** Targeted deletion of `[AI-TEST]` rows and restoration of Demo Shop settings to exact S1 snapshot.
