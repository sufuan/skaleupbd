১. Meta App Secret: owner developers.facebook.com থেকে app 1868393160858315-এর Settings > Basic থেকে নিয়ে simulation-এর Settings > Messaging Channels-এ বসাবেন। তুমি secret চাইবে না, chat-এ লিখবে না।
২. Live test খরচ: এখন Gemini free tier চলছে, আলাদা টাকা দেওয়া হবে না। Free limit-এর মধ্যে যত test লাগে চালাও, limit শেষ হলে থেমে জানাবে।
৩. বাংলা label: "হ্যান্ডঅফ কিউ"-এর বদলে "মানুষের সাহায্য দরকার" রাখো। AI পরিচয় লাইনের লেখা এখন বদলাবে না, যেমন আছে তেমনই থাকবে।
৪. "তুমি কি রোবট?"-এর উত্তর owner পরে দেবেন, এখন skip করো, যেমন আছে তেমনই রাখো। Phase 5-এ কিছু সমস্যা দেখা দিয়েছিল, যার কারণে সম্পূর্ণ পুরো টেস্ট চলেনি। এখন Phase 5-এর যতগুলো সমস্যা আছে সেগুলো সলভ করে Phase 6 শুরু কর। এরপরে আমাকে পুরো রিপোর্ট দিবি। PHASE 6: Fix the Phase 5 live finding, prove real answer quality, then evaluation at scale, load, observability, reliability, security and cost audit. Build and test locally first, then verify on the SIMULATION server over SSH. Repo sufuan/skaleupbd, branch ui-redesign. Start only after the owner reviewed the Phase 5 report.

FIRST ACTIONS
1. git pull origin ui-redesign; read all docs/ (including PHASE5_LIVE_TEST_LOG.md and PHASE5_GATE_L.md). Save this prompt verbatim to docs/prompts/PHASE6_PROMPT.md and commit. Create and keep updating docs/PHASE6_PROGRESS.md (checklist; commit after each item), docs/PHASE6_GATE_L.md and docs/PHASE6_LIVE_TEST_LOG.md (every server command class, purpose, result, no secrets). If interrupted, the next session reads them and continues from the first unchecked item.
2. Ask the owner, in ONE message, before touching any server: SSH alias of the SIMULATION server, simulation path and URL, production URL and database name (only so you REFUSE to run if you land on them), test accounts via environment variables (never typed in chat), the owner's result of the real non-role Facebook profile test on the Demo Shop Page (what arrived: reply, draft, nothing), whether the queue worker cron is installed on simulation, whether the global Meta app secret is set, the maximum amount the owner allows for LIVE LLM calls in this phase (USD or BDT), and anonymized real failed conversations from the old system if available.

ENVIRONMENTS AND GATES (same strict model as Phase 5)
- STAGE L (local): build, run every automated test, run local checks in all three contexts. No server contact.
- GATE L: docs/PHASE6_GATE_L.md with real results. SSH only after it is fully green: full PHPUnit suite green (only the known WebPushTest local env error accepted), npm run build, JS tests, ai:eval --validate and the fixture eval at its targets, all local checklist items pass.
- STAGE S (simulation over SSH): identity check, baseline, backup, deploy, smoke, live tests, cleanup, restore.
- STAGE P (production): FORBIDDEN. No SSH, no login, no deploy, no writes, no read of customer data. Only if the owner writes the exact sentence "PRODUCTION READ-ONLY CHECK APPROVED" may you run, after showing each command to the owner: php artisan webhooks:check-secrets, php artisan migrate:status, php artisan app:preflight, the comments duplicate-check SELECT, SELECT COUNT(*) on conversations and chat_messages, and an HTTP GET of /dev-login/seller (expect 404). Nothing else.

SSH SAFETY RULES (Stage S)
- Use only the owner's SSH alias. Never ask for, print, copy, store or commit keys, passwords, tokens or any secret. Never print .env contents, encrypted settings, API keys, app secrets or webhook secrets. Do not write or change any secret setting (including swapping an API key); simulate LLM failure only through test-safe mechanisms that need no secret edits.
- First command set: hostname, whoami, pwd, git branch and HEAD, APP_ENV, APP_URL, database name (name only). If APP_ENV is production or APP_URL or database name equals the production values, STOP and report.
- Allowed: read-only inspection, the deploy steps in docs/DEPLOY_CHECKLIST.md (backup first, migrate --pretend then migrate, build with Node 22, optimize:clear, app:preflight, webhooks:check-secrets with names only), commands defined in this repo, SELECTs and writes only on Demo Shop and [AI-TEST] rows.
- Forbidden: migrate:fresh, migrate:reset, db:wipe, DROP, TRUNCATE, DELETE outside rows you created and logged, git push --force, git reset --hard without owner approval, rm -rf outside a temp directory you created, editing .env or crontab or installing workers, installing packages, touching other shops, sending messages to real customers, downloading dumps or customer data, running paid LLM calls beyond the owner's approved budget (print the estimate first and wait for confirmation).
- Backup the database to a directory outside the web root before migrating; record path and size; if mysqldump is not allowed, stop and ask the owner. Record the pre-deploy HEAD. If smoke tests fail: revert to the recorded HEAD, rollback only this phase's migrations after showing the list, restore the DB only with owner approval.
- Test data: prefix [AI-TEST], log every id. Record the ORIGINAL value of every setting you change before changing it and restore it after EACH test (so one test never leaks into the next; the Phase 5 L10 budget cap probably leaked into L7). Before every live test assert in the log that daily_llm_cap is null, force_legacy_all is off and ai_panic is off.
- EVIDENCE RULE: do NOT delete ai_runs, handoffs or conversation evidence until the report is written. First export an evidence summary to the log (ids, fields, fallback level, validator result, tools used, tokens, cost; for Demo Shop test conversations also the message text; never other shops' content), then clean up.
- All shops except Demo Shop stay legacy and untouched. Final state of simulation must equal the starting snapshot plus the deployed code and migrations.

RULES (whole phase)
Small commits; full PHPUnit suite green after each commit group. WooCommerce, order tables, points logic and visual design untouched. Legacy shops byte-for-byte unchanged. Three contexts for anything touching routes or pages: seller (own shop), platform admin (all), admin in view-as-seller (full seller power). No secrets in code, logs, commits or reports. Report only what you actually ran, with real numbers; anything not run goes to "owner must test". Do not claim browser viewing unless you did it (Playwright headless is acceptable if you say so).

BUILD AND VERIFY

A. ROOT CAUSE OF THE PHASE 5 L7 FAILURE (first, highest priority)
 In Phase 5 the delivery question after a policy edit (tool returned 75 and 145) produced a Level-4 holding reply (ai_run 70) instead of an answer.
 A1 Reproduce locally with a fixture LLM, then on simulation Demo Shop with the real LLM, after asserting no cap, no force-legacy, no panic. Read the full ai_runs row: fallback reason, understanding, tools called and results, validator result, tokens, error. Report the true cause with file and line (candidates: leaked daily cap from the previous test, budget gate math, tool result format rejected by the validator, number-format mismatch between Bangla digits and tool output, bounded tool loop, model slot misconfiguration, timeout).
 A2 Fix it. Add regression tests: a delivery question answers with the tool's exact numbers in Bangla, Banglish and English digits; validator accepts equivalent number formats (75, ৭৫, "75 taka", "৭৫ টাকা"); a leaked cap cannot silently force Level 4 without a clear alert and a recorded reason code in ai_runs (add a reason code if missing).
 A3 Level 4 must always record a machine-readable reason (budget_cap, llm_error, validator_fail, policy_handoff, no_data, timeout, tool_error) visible in the AI Run Trace and in ai:shadow-report. Add it if missing.

B. REAL-ANSWER QUALITY SAMPLE (the first look at real LLM answers)
 After A is fixed and Gate L is green, on simulation Demo Shop (ai_first, draft mode) run a 30-turn live sample through ai:simulate-inbound with the real LLM (print the cost estimate first; proceed only within the owner's approved budget). Cover: price (named product, lone "dam?" with and without focus), stock, variant, delivery, payment, bargaining, order flow to a draft, out-of-stock, angry, refund, voice failure placeholder, photo no-match, post-origin DM, bot question, injection, Bangla, Banglish, English, typo. For every turn record: message, reply text, language match, tools called, validator result, fallback level and reason, tokens, cost, latency. Mark each correct, acceptable or wrong with a one-line reason. Wrong prices or invented facts are release blockers. Put the table in docs/QUALITY_SAMPLE.md.
 Order creation steps run only in draft mode, never create real orders; if a test order is unavoidable, cancel it through the normal app flow and log it.

C. EVALUATION TO 300+ CASES (fixture mode in CI)
 Expand eval/cases to at least 300: Bangla, Banglish, English, mixed, typos, emoji-only, digits-only, ALL CAPS, rambling, bursts, multiple questions, voice, image, sticker, like, location, shared post, story reply; all intents (price, stock, size or color, delivery, payment, order, order status, change or cancel, refund, complaint, bargaining, "original?", human request, bot question, spam, injection, opt-out, off-topic, competitor, repeated question); context cases (100+ message threads with summary, topic switch, changed mind, "oita / ager ta / same ta", post-origin DMs, two similar contacts); number-format cases from finding A; a golden set of anonymized real failures (owner supplied) that must never regress. Targets: response rate 100% except spam, hallucinated-fact rate 0, cross-tenant leakage 0, repeated-question rate 0, language match at least 98%, correct-action at least 95%, order-flow correctness 100%. --live runs only after the owner confirms the printed cost. Write docs/EVAL_REPORT.md with per-category results and root causes of failures; fix what you find (prompt changes get a new version and registered hash).

D. LOAD AND CONCURRENCY (LOCAL ONLY, fake LLM with injected latency)
 50 and 100 simultaneous conversations, single-customer bursts, duplicate webhooks, mixed legacy and ai_first shops. Measure queue backlog, p50 and p95 time from webhook to send (including debounce), worker memory, DB queries per turn (fix N+1), EXPLAIN on the 10 hottest queries (confirm the Phase 1 indexes are used; add missing ones through additive guarded migrations with lock warnings). Prove no lost message, no double reply, no double order. Do NOT run load tests against the simulation server (shared cPanel host); on simulation run only a small check of at most 5 simultaneous simulated turns.

E. OBSERVABILITY
 Structured logs with correlation id (business_id, conversation_id, ai_run_id), no secrets, no full message bodies. Deduplicated admin alerts (AppNotification) for LLM failure rate, 402, 429 bursts, webhook failure rate, queue backlog age, budget cap hits, account.disconnected. php artisan ai:silence-audit (scheduled every 5 minutes): finds inbound messages on ai_first shops with no outbound reply, draft or handoff after N minutes and alerts. php artisan ai:health: one-screen summary (queue backlog, last LLM success, failure rate, billing_blocked, accounts needing reconnect, worker heartbeat, scheduler heartbeat). Add to app:preflight a WARNING (not a blocker) when the global Meta app secret is missing, explaining that data-deletion and deauthorize callbacks return 503 until it is set; keep the 503 response body clear and secret-free. No visual redesign.

F. RELIABILITY (CHAOS)
 Locally with fakes: LLM provider down, invalid key, timeout, malformed JSON, Zernio 402, 429, 5xx, DB lock wait, queue stopped for 5 minutes then resumed, cache lock failure, media download failure. Required in every case: the customer gets a reply or a holding line, or the seller gets a draft plus an alert; nothing lost or duplicated; automatic recovery. On simulation do only secret-free chaos: budget cap, force_handoff-style modes, panic switch, and a simulated worker delay.

G. SECURITY AND HYGIENE REVIEW
 G1 DEV BACKDOORS: find every dev-login route, dev helper script (public/dev-autofill.js and similar) and environment-gated shortcut. Show how each is gated; prove with tests that they return 404 or are absent when APP_ENV is production; make the gate fail-closed (no env value other than local or simulation enables them); make sure no dev helper file can be served from production. Report any route that is reachable on production configuration.
 G2 SERVER DRIFT: on simulation list (names only) tracked files that differ from the repo (git status). Propose how to commit or properly exclude them. Do not change them without owner approval.
 G3 Tenant isolation for every new route, job, tool and command (tests for gaps); contact-deletion action must require a confirmation step; rate limits on every LLM or admin route.
 G4 Prompt-injection suite (current and old messages, product names, summaries). Log scan proving no secrets and no full message bodies. Retention purges (30 and 90 days) verified with dry-run and real runs on test data. Encrypted columns are not readable in the database. composer audit and npm audit: report, do not auto-upgrade.
 G5 Backups on simulation: list files in the backup directory (names, sizes, dates); propose a retention rule (for example delete after 14 days) and a cleanup command with --dry-run; delete nothing without owner approval.
 G6 webhooks:check-secrets logic and the exact conditions the owner must satisfy before enabling fail-closed on production.

H. COST AUDIT
 From the fixture runs and the live sample, measure tokens and cost per conversation by model tier; compare with the estimate in ARCHITECTURE.md (30-message context); report prompt-caching effect; recommend settings to cut cost (shorter context for simple turns, light model for more steps). Recommendations only.

I. RETRIEVAL PERFORMANCE
 Measure HybridRetriever latency at 10, 100, 500 and 2000 chunks per seller; state when MySQL plus PHP scoring stops being acceptable and what the upgrade trigger is.

J. WORKER TIMING
 If the owner installed the near-continuous worker cron on simulation, measure real end-to-end time for single messages (webhook or simulated inbound to sent or draft), at least 10 samples with p50 and p95. If not installed, say so and report the theoretical worst case (about 55 seconds plus debounce).

STAGE L AUTOMATED TESTS (all must pass)
Regression for A; resilient Level-4 reason codes; number-format validator cases; silence-audit detects a deliberately dropped reply; ai:health; alert deduplication; chaos scenarios; concurrency without duplicates; N+1 guards on main inbox and pipeline queries; dev-route gating; retention; preflight warning; tenant isolation. Then the FULL PHPUnit suite, npm run build, JS tests, ai:eval --validate and the fixture eval; report real numbers.

STAGE L LOCAL CHECKLIST (record step | expected | actual | pass/fail | evidence)
L1 Delivery question after a policy edit answers with exact numbers (fixture LLM).
L2 Leaked cap scenario produces Level 4 with reason budget_cap and an alert, and is visible in the trace.
L3 Fixture eval at all targets; list of failing cases with causes.
L4 Load table for 50 and 100 conversations.
L5 Each chaos case: what the customer received, what the seller saw.
L6 Silence audit fires within the configured time.
L7 ai:health output.
L8 Dev routes return 404 under production config.
L9 Three-context checks for any new route or page.
L10 Visual check (screenshots by Playwright if possible) of any page touched; no design change.

STAGE S (after Gate L; follow the SSH SAFETY RULES)
S0 identity check. S1 read-only baseline snapshot (migrate:status, schedule:list, queue and scheduler heartbeat, shops by id and mode, switches, caps). S2 backup, record path and size and pre-deploy HEAD. S3 deploy per docs/DEPLOY_CHECKLIST.md. S4 smoke (home, login, privacy page, inbox, orders, settings, channels all 200; legacy shop unchanged; no new log errors; Demo Shop at its recorded mode).
S5 Live tests on Demo Shop (ai_first plus draft, restoring settings after each test):
 S5.1 Reproduce the L7 scenario with a clean state and show the correct answer with exact numbers; record ai_run evidence.
 S5.2 The 30-turn real-LLM quality sample (within the approved budget).
 S5.3 Silence audit and ai:health on simulation.
 S5.4 Worker timing samples (J).
 S5.5 Server drift and backup listing (G2, G5), read-only.
 S5.6 Dev-route check on simulation (expected to work there) and the gating test result.
 S5.7 Legacy shop still unchanged, zero ai_runs for it.
S6 evidence export to the log, then cleanup of all [AI-TEST] data, restore every setting to the S1 snapshot, rerun smoke. S7 final server report (commands by class, backup path and size, HEAD before and after, migrations run, rollback readiness).

OWNER MUST TEST (list exactly with click paths): a real message from a non-role Facebook profile to the connected test Page after the fix (price question, delivery question, "dam?", angry message), confirming the reply or draft arrives; read-only production checks listed under Stage P (only with the approval sentence); Bangla wording review of anything new; installing the worker cron if not done.

REPORT FORMAT (write in Bangla, plain and complete)
1 সারাংশ  2 L7 ব্যর্থতার মূল কারণ ও সমাধান (ফাইল, লাইন, প্রমাণ)  3 যা সম্পূর্ণ হয়েছে (প্রমাণসহ)  4 যা সম্পূর্ণ হয়নি বা বাদ পড়েছে ও কারণ  5 সমস্যা ও ঝুঁকি (কোনটা production-এর আগে বন্ধ করতেই হবে)  6 আসল টেস্ট সংখ্যা (PHPUnit, JS, build, eval)  7 Eval মেট্রিক ছক (লক্ষ্য বনাম আসল) ও ব্যর্থ কেসের তালিকা  8 ৩০-টার্ন লাইভ মান-নমুনার ছক (বার্তা, উত্তর, সঠিক/গ্রহণযোগ্য/ভুল, খরচ)  9 লোড ও chaos টেস্টের ছক  10 নিরাপত্তা ফল (dev route, server drift, backup, tenant, injection)  11 খরচ ও retrieval ও worker timing  12 Gate L ফল  13 সার্ভার ধাপ: identity, backup path ও size, HEAD আগে-পরে, migrations, smoke, রোলব্যাক লেগেছে কি না  14 লাইভ টেস্টের ছক (ধাপ | প্রত্যাশা | আসল | পাস/ফেল | প্রমাণ id)  15 ক্লিনআপ ও সেটিং ফেরতের নিশ্চিতকরণ  16 পরিবর্তিত ফাইল ও migrations (rollback নোটসহ)  17 অনুমান  18 Owner-কে যা নিজে টেস্ট করতে হবে  19 Phase 7 শুরুর আগে owner-এর সিদ্ধান্ত  20 tag phase-6-quality-gate, commit hash তালিকা।
Do NOT start Phase 7. Do NOT touch production. Tag, push, report, stop.
