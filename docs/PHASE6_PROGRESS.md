# Scalenow Bd — Phase 6 Progress Checklist

Branch: `ui-redesign` | Base commit: `496b2b5` (tag `phase-5-ui-and-compliance`)
Prompt saved verbatim at: `docs/prompts/PHASE6_PROMPT.md`

## First Actions & Owner Decisions
- [x] `git pull origin ui-redesign` & read existing docs
- [x] Save verbatim prompt to `docs/prompts/PHASE6_PROMPT.md`
- [x] Create `docs/PHASE6_PROGRESS.md`, `docs/PHASE6_GATE_L.md`, `docs/PHASE6_LIVE_TEST_LOG.md`
- [x] Apply owner Bangla label decision: `"Handoffs"` -> `"মানুষের সাহায্য দরকার"` in `lang/bn.json` (keep AI disclosure wording and `"তুমি কি রোবট?"` unchanged)

## Stage L — Local Build, Verification & Audits (NO server contact)
- [x] **A. Phase 5 L7 Root Cause & Fix + Level-4 Reason Codes**
  - [x] A1: Reproduce locally with fixture LLM & identify all root causes with file:line
  - [x] A2: Fix validator number-format handling (`75`, `৭৫`, `"75 taka"`, `"৭৫ টাকা"`, `"75 BDT"`, `GetShopPolicyTool` numbers), language/policy edge cases, and leaked-cap alert + reason code
  - [x] A3: Add machine-readable `fallback_reason` (`budget_cap`, `llm_error`, `validator_fail`, `policy_handoff`, `no_data`, `timeout`, `tool_error`, `outside_hours`) to `ai_runs`, Inbox AI Run Trace, and `ai:shadow-report`
- [x] **C. Eval Suite Expansion to 300+ Cases & `docs/EVAL_REPORT.md`**
  - [x] Expand `eval/cases/` to 300+ distinct golden cases covering all scripts, styles, attachments, intents, context switches, number-format cases, and injection
  - [x] Pass `ai:eval --validate` and `ai:eval --stage=full` at all Phase 6 targets
  - [x] Write `docs/EVAL_REPORT.md`
- [x] **E. Observability & Preflight Warning**
  - [x] Structured correlation logs (`business_id`, `conversation_id`, `ai_run_id`, zero secrets/bodies)
  - [x] Deduplicated admin alerts (`AiAlertService`) for LLM failure rate, 402, 429 bursts, webhook failure rate, queue backlog age, budget cap hits, `account.disconnected`
  - [x] `php artisan ai:silence-audit` (scheduled every 5 min)
  - [x] `php artisan ai:health` one-screen status command
  - [x] `app:preflight` non-blocking WARNING when global `meta.app_secret_enc` is missing + verify clear secret-free 503 body
- [x] **D. Load & Concurrency (LOCAL ONLY, fake LLM + latency)**
  - [x] 50 & 100 simultaneous conversations, bursts, duplicate webhooks, mixed legacy + `ai_first`
  - [x] Measure backlog, p50/p95, worker memory, DB queries/turn (fix N+1), `EXPLAIN` on 10 hottest queries
  - [x] Prove 0 lost messages, 0 double replies, 0 double orders
- [x] **F. Reliability (Chaos — LOCAL ONLY with fakes)**
  - [x] All 11 chaos cases (LLM down, invalid key, timeout, malformed JSON, Zernio 402/429/5xx, DB lock wait, queue pause 5m + resume, cache lock failure, media download failure)
- [x] **G. Security & Hygiene Review (G1–G6)**
  - [x] G1: Dev backdoor audit & strict fail-closed gating (`local`/`simulation`/`testing` ONLY + 404 under `production` + `public/dev-autofill.js` removed)
  - [x] G3: Tenant isolation audit, explicit `confirmed` on `deleteContactData`, rate limits on LLM/admin routes
  - [x] G4: Prompt injection suite, log scan (0 secrets/bodies), 30/90d retention dry-run & real test, encrypted columns check, `composer audit` & `npm audit` (report only)
  - [x] G5: Backup retention proposal + `app:prune-backups --dry-run` command (no deletion without approval)
  - [x] G6: `webhooks:check-secrets` logic & production fail-closed prerequisites
- [x] **H. Cost Audit** (fixture + live estimate vs `ARCHITECTURE.md`, prompt caching, recommendations)
- [x] **I. Retrieval Performance Benchmark** (`HybridRetriever` at 10, 100, 500, 2,000 chunks/seller)
- [x] **Gate L Verification (`docs/PHASE6_GATE_L.md`)**
  - [x] Full PHPUnit suite green (`1,310` passed, `0` failed, `1` skipped, `1` accepted pre-existing Windows `WebPushTest` OpenSSL error)
  - [x] `npm run build` (`14.26s`) + `node --test` (`31/31`) green
  - [x] `ai:eval --validate` + `ai:eval --stage=full` green at all targets (`320` golden cases)
  - [x] Local checklist L1–L10 complete (including 5/5 Playwright headless screenshots)
  - [x] Push Stage L commits to `ui-redesign` and ask owner remaining Stage S questions in ONE message before opening SSH

## Stage S — Simulation Server Verification (SSH — ONLY after Gate L green + owner answers)
- [ ] S0: Identity check (hard-refuse production)
- [ ] S1: Read-only baseline snapshot
- [ ] S2: `mysqldump` backup outside web root + pre-deploy HEAD
- [ ] S3: Deploy per `docs/DEPLOY_CHECKLIST.md`
- [ ] S4: Post-deploy smoke tests
- [ ] S5.1: Live L7 clean reproduction & exact numbers verification
- [ ] S5.2: **B. 30-turn live quality sample** (`docs/QUALITY_SAMPLE.md`) within Gemini free tier
- [ ] S5.3: `ai:silence-audit` & `ai:health` on simulation
- [ ] S5.4: **J. Worker timing** (10+ samples if cron installed, else theoretical worst case)
- [ ] S5.5: Read-only G2 server drift & G5 backup directory listing
- [ ] S5.6: Dev-route check on simulation + production-gate proof
- [ ] S5.7: Legacy Shop #2 untouched + <=5 simultaneous simulated turns
- [ ] S6: Export full evidence to `docs/PHASE6_LIVE_TEST_LOG.md`, then cleanup `[AI-TEST]` & restore settings to S1 snapshot + smoke
- [ ] S7: Final commit, tag `phase-6-quality-gate`, push `ui-redesign` & tag, deliver 20-section Bangla report, STOP
