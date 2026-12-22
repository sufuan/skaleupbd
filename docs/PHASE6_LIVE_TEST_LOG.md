# Scalenow Bd — Phase 6 Live Server Test & Hygiene Log (Stage S)

- **Environment:** Simulation server ONLY (`https://simulation.scalenowbd.com`). Production (`https://scalenowbd.com`, `scalenow_skaleup`, `/home/scalenow/skaleupbd`) was **NEVER** accessed.
- **Secrets Policy:** Zero secrets, passwords, API keys, `.env` values, or non-Demo customer PII logged. No secret setting was modified on the server.
- **Live LLM Cost Budget:** Gemini free tier ($0 / no paid budget).

---

## Pre-Stage S Gate
- **Gate L status:** **GREEN** (`docs/PHASE6_GATE_L.md`, commit `11ccb61`): `1,310` passed / `0` failed PHPUnit (1 skipped, 1 accepted pre-existing Windows `WebPushTest` OpenSSL error), `31/31` JS tests, Vite build OK, `320/320` golden eval at all targets.

---

## S0 — Identity Check (Verified Before Any Write)
- `hostname`: `host2.hostnavy.net`
- `whoami`: `scalenow`
- `pwd`: `/home/scalenow/simulation`
- `branch`: `ui-redesign`
- `pre_deploy_head`: `9f2a190487cf3a64b89f278b8a3b9664ff8b95f0`
- `APP_ENV`: `simulation`
- `APP_URL`: `https://simulation.scalenowbd.com`
- `DB_NAME`: `scalenow_scalenow_sim`
- **Hard-refuse guard:** Confirmed NOT production (`IDENTITY_GUARD=SAFE_SIMULATION_CONFIRMED`).

---

## S1 — Read-Only Baseline Snapshot
- **Pending migrations before deploy:** `0` (latest ran: `2026_12_22_000133_add_phase5_ui_compliance_schema`).
- **Queue / Schedule state:** 18 scheduled tasks active (`queue:work --stop-when-empty --max-time=50 --tries=2` every minute); `pending_jobs=0`, `failed_jobs=0`.
- **Shops (IDs & modes only):**
  - `id=1` (`demo-shop`): `pipeline=shadow`, `ai_mode=null`, `cap=null`, `tone=friendly`, `sla=15`, `zernio_self=off`, `delivery_in=60`, `delivery_out=120`, `working_hours="12 AM - 11:59 PM"`, `autonomy={"facebook":"auto","whatsapp":"draft","instagram":"draft","comment":"auto"}`, `behavior=[]`
  - `id=2..9`: `pipeline=legacy`, `zernio_self=off` (`id=2` `other-shop` `ai_runs=0`)
  - `id=10` (`qa-test-shop-20261220`): `pipeline=legacy`, `zernio_self=on`
- **Global switches:** `force_legacy_all=off`, `ai_panic=off`, `zernio_billing_blocked=off`.
- **G2 Server Drift (read-only, names only):**
  - Modified tracked before deploy: `public/dev-autofill.js` (removed cleanly by Phase 6 deploy per G1), `resources/js/Components/PhoneHost.jsx`, `resources/js/Layouts/AppLayout.jsx` (preserved untouched via stash/pop).
  - Untracked: `public/.htaccess`, `public/.user.ini`, `public/php.ini`, `error_log`, plus old debug files (`battery_inspect.out`, `battery_inspect.php`, `battery_run.out`, `battery_summary.out`, `battery_summary2.out`, `sum.out`, `sum.php`).
- **G5 Backup Directory (`/home/scalenow/sim_backups`):**
  - `phase5_pre_deploy_20261222_202241.sql.gz` — `327,785` bytes (`2026-12-22 20:22`)
  - `phase6_pre_deploy_20261222_225636.sql.gz` — `490,842` bytes (`2026-12-22 22:56`)

---

## S2 — Database Backup & Pre-Deploy HEAD
- **Backup file (outside web root):** `/home/scalenow/sim_backups/phase6_pre_deploy_20261222_225636.sql.gz`
- **Backup size:** `490,842` bytes (verified non-empty; `/home/scalenow/sim_backups` mode `700`).
- **Pre-deploy HEAD:** `9f2a190487cf3a64b89f278b8a3b9664ff8b95f0`

---

## S3 — Deploy Steps (`docs/DEPLOY_CHECKLIST.md` Exact Order)
1. Stashed server-only tracked files (`resources/js/Components/PhoneHost.jsx`, `resources/js/Layouts/AppLayout.jsx`); reset `public/dev-autofill.js` so commit `52ab8fb` removes it cleanly.
2. `git pull origin ui-redesign` (`9f2a190` -> `11ccb61`, fast-forward).
3. `php artisan migrate --pretend` (verified additive index check on `conversations`).
4. `php artisan migrate --force` -> `2026_12_22_000134_add_phase6_conversations_inbox_index` DONE (`3.66ms`).
5. Restored server-only stash (`git stash pop`, zero conflicts).
6. Vite production build (`npm run build`, Node `v20.19.0`) -> succeeded in `9.00s` (`2,680` modules, `0` errors).
7. `php artisan optimize:clear` -> DONE.
8. `php artisan app:preflight` -> **PREFLIGHT PASSED** (`0` pending migrations, `0` missing schema, `0` missing settings; non-blocking WARNING displayed for missing global `meta.app_secret_enc`).
9. `php artisan webhooks:check-secrets` -> Both Demo Shop live connections (`facebook`, `zernio`) `PROTECTED`; global `meta.app_secret_enc: MISSING`, global `zernio.webhook_secret_enc: SET`.

---

## S4 — Post-Deploy Smoke Tests
- `GET /` -> `200`, `GET /admin/login` -> `200`, `GET /privacy-policy` -> `200`
- `GET /dev-autofill.js` -> **`404`** (G1 verified live!)
- `GET /dev-login/seller` -> `200` (allowed on `APP_ENV=simulation` + allowlisted host)
- Seller authenticated: `/messages/inbox` (`200`), `/messages/handoffs` (`200`), `/orders` (`200`), `/settings?group=ai` (`200`), `/settings?group=api&tab=channels` (`200`).
- `LARAVEL_LOG_NEW_LINES=0` (zero new errors).
- **Rollback needed:** No.

---

## S5 — Live Verification Results (Demo Shop `id=1`, `ai_first` + `draft`)

| Check | Expected | Actual | Pass/Fail | Evidence IDs |
|---|---|---|---|---|
| **S5.1 Clean L7 Live** | Assert `cap=0`, `force_legacy=off`, `panic=off`; edit delivery policy `75`/`145`; real Gemini answers exact `75` & `145` (L1, validator pass). | Real Gemini replied: `"bhaiya, delivery charge dhokar bhitore 75 taka ebong dhokar baire 145 taka 🚚 apni ki dhokar bhitore naben?"` (`fallback_level=1`, `validator_passed=true`, tools `GetDeliveryInfoTool` + `GetShopPolicyTool`, `3833 in / 367 out`, `$0.00053 / ৳0.0647`, `8,919ms`). | **PASS** | `conv=59`, `policy=4`, `ai_run=78` |
| **S5.2 30-Turn Quality Sample** | 30 live turns covering all categories in `docs/QUALITY_SAMPLE.md`. | **30/30 completed** on real Gemini (free tier `$0`): **27 correct, 3 acceptable, 0 wrong** (`0` wrong prices, `0` invented facts, `0` real orders created); `114,538 in / 11,512 out` tokens, nominal est. `$0.016064 (৳1.9599)`, p50 `10,660ms`, p95 `20,387ms`. | **PASS** | `docs/QUALITY_SAMPLE.md`, `ai_runs 81..110` |
| **S5.3 `ai:health` & `ai:silence-audit`** | One-screen health + silence audit on simulation. | `ai:health`: `status=healthy`, `pending=0`, `failed=0`, `billing_blocked=false`, `reconnect=0`; `ai:silence-audit`: checked Demo Shop, detected 17 older unanswered chats (`204-410m`), fired 1 deduplicated alert. | **PASS** | `ai:health`, `ai:silence-audit`, `notif=32` |
| **S5.4 Worker Timing & 5 Simultaneous Turns** | Measure real end-to-end timing + <=5 simultaneous turns on simulation (0 lost, 0 double). | 5 simultaneous turns (`conv=104..108`, `ai_runs=121..125`): **5/5 completed**, `0` lost, `0` double (`outbound_count=1` each), all L1 (`draft`); latencies `8.81s, 9.16s, 12.83s, 13.90s, 28.19s` (p50 `12.83s`, p95 `28.19s`). Discovered `QUEUE_CONNECTION=sync` on simulation (so jobs executed inline rather than via the 1-min `queue:work` cron; theoretical worst case under `database` + 1-min cron is `~10–55s` cron gap + `6s` debounce + `~11s` LLM). | **PASS** | `conv=104..108`, `ai_runs=121..125`, `queue_default=sync` |
| **S5.5 Secret-Free Chaos** | Budget cap -> L4 `budget_cap` + alert; force-legacy -> `legacy` -> restore; panic -> `skipped`. | Budget cap (`ai_run=79`): `fallback_level=4`, `fallback_reason=budget_cap`, `input_tokens=0`, alert `33`; force-legacy: `legacy -> ai_first`; panic (`ai_run=80`): `final_action=skipped`, `skip_reason=platform_panic_enabled`. | **PASS** | `conv=60,61`, `ai_run=79,80`, `handoff=19`, `notif=33` |
| **S5.6 Dev-Route Check** | `/dev-login/seller` works on `APP_ENV=simulation`; `/dev-autofill.js` returns `404`; prod gate proven by PHPUnit. | `/dev-login/seller=200`, `/dev-autofill.js=404`; `Phase6SecurityHardeningTest` proves `404` under `APP_ENV=production`. | **PASS** | S4 smoke + `Phase6SecurityHardeningTest` |
| **S5.7 Legacy Shop #2** | `other-shop` stays `legacy` with `0` `ai_runs`. | `pipeline_mode=legacy`, `ai_runs_count=0`. | **PASS** | `business_id=2` untouched |

---

## S6 — Evidence Export, Cleanup & Exact S1 Restore
- All evidence exported first to `docs/QUALITY_SAMPLE.md` and this log BEFORE any deletion.
- **Deleted `[AI-TEST]` rows:** `50` conversations, `48` `ai_runs`, `10` handoffs, `96` `chat_messages`, `42` `conversation_summaries`, `1` `context_source`, `1` `policy`, `1` `product`, `2` `app_notifications`; `0` orders created during S5.
- **Verification after cleanup:** `remaining_ai_test_conversations=0`, `remaining_ai_test_products=0`, `remaining_ai_test_policies=0`, `shop2_ai_runs=0`.
- **Demo Shop restored to exact S1 snapshot:** `ai_pipeline_mode=shadow`, `ai_mode=null`, `daily_llm_cap=null`, `tone=friendly`, `handoff_sla_minutes=15`, `force_legacy_all=false`, `ai_panic=false`, `autonomy={"facebook":"auto","whatsapp":"draft","instagram":"draft","comment":"auto"}`, `working_hours="12 AM - 11:59 PM"`, `behavior=[]`.
- **Final post-cleanup smoke:** `php artisan app:preflight` -> **PREFLIGHT PASSED**; `GET /` -> `200`; `GET /privacy-policy` -> `200`; `GET /dev-autofill.js` -> `404`.

---

## S7 — Server Command Classes Executed & Rollback Readiness
1. **Read-only inspection:** `hostname`, `whoami`, `pwd`, `git status --short`, `git rev-parse`, `ls -la /home/scalenow/sim_backups`, `php artisan migrate:status`, `php artisan schedule:list`, `php artisan app:preflight`, `php artisan webhooks:check-secrets`, `php artisan ai:health`, `php artisan ai:silence-audit`.
2. **Database backup:** `mysqldump --single-transaction --quick | gzip` to `/home/scalenow/sim_backups/phase6_pre_deploy_20261222_225636.sql.gz` (`490,842` bytes, outside web root).
3. **Deploy:** `git stash push`, `git pull origin ui-redesign` (`9f2a190` -> `11ccb61`), `php artisan migrate --pretend`, `php artisan migrate --force` (`2026_12_22_000134_add_phase6_conversations_inbox_index`, `3.66ms`), `git stash pop`, `npm run build` (`9.00s`), `php artisan optimize:clear`.
4. **Live tests:** Temporary `/tmp/p6_*.php` scripts for S5.1–S5.7 and 30-turn quality sample (all removed in S6).
5. **Cleanup & restore:** Targeted `[AI-TEST]` deletion and S1 snapshot restoration + final smoke verification.
6. **Rollback readiness:** Single-step rollback available (`git checkout 9f2a190487cf3a64b89f278b8a3b9664ff8b95f0` + `php artisan migrate:rollback --step=1` + backup at `/home/scalenow/sim_backups/phase6_pre_deploy_20261222_225636.sql.gz`); **no rollback needed**.
