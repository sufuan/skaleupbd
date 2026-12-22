PHASE 5: Minimal UI, seller controls, admin controls and Meta compliance endpoints. Build, test locally, then deploy to the SIMULATION server over SSH and test live there. Repo sufuan/skaleupbd, branch ui-redesign. Start only after the owner has reviewed the Phase 4 report.

FIRST ACTIONS
1. git pull origin ui-redesign. Read all docs/ files including PHASE4_NOTES.md and any Phase 4 report decisions the owner pastes below.
2. Save this prompt verbatim to docs/prompts/PHASE5_PROMPT.md and commit. Create and keep updating docs/PHASE5_PROGRESS.md (checklist of every item below; commit after each item) and docs/PHASE5_LIVE_TEST_LOG.md (every server command class run, what it was for, result, no secrets). If this session is interrupted, the next session reads these files and continues from the first unchecked item.
3. Ask the owner, in ONE message, for anything missing from this list before touching any server: SSH host alias for the SIMULATION server, the simulation project path, the simulation URL, the expected simulation APP_ENV, production URL and production database name (used only so you can REFUSE to run if you land on them), test account credentials (provided as environment variables, never typed in chat), and whether mysqldump is allowed on the server.

THREE ENVIRONMENTS, STRICT GATES
- STAGE L (local): build everything, run every automated test, run browser or HTTP tests locally for all three contexts. Nothing touches a server in this stage.
- GATE L: write docs/PHASE5_GATE_L.md with real results. You may not open SSH until Gate L is fully green: full PHPUnit suite green (only the known WebPushTest local env error is accepted), npm run build ok, JS tests ok, ai:eval --validate ok, local checklist items below all pass. If anything fails, fix and rerun; if you cannot fix it, stop and report.
- STAGE S (simulation server over SSH): preflight, backup, deploy, migrate, smoke tests, live tests, cleanup, restore. Allowed only after Gate L.
- STAGE P (production): FORBIDDEN. No deploy, no migrate, no writes, no test data, no login, no SSH to it. The only exception: if the owner writes the exact sentence "PRODUCTION READ-ONLY CHECK APPROVED" in chat, you may run ONLY these read-only commands there and nothing else: php artisan webhooks:check-secrets, php artisan migrate:status, php artisan app:preflight (if it exists and is read-only), the comments duplicate-check SELECT, SELECT COUNT(*) on conversations and chat_messages. Show every command to the owner before running it. Without that sentence, skip Stage P entirely.

SSH SAFETY RULES (Stage S)
- Use only the owner's SSH host alias. Never ask for, print, copy, store or commit a private key, password, token or any secret. Never read .env contents into your output. Never print values from encrypted settings, API keys, app secrets or webhook secrets.
- Before ANY other command, run an identity check and show it to the owner in the log: hostname, whoami, pwd, git branch and HEAD, APP_ENV, APP_URL, database name (name only). If APP_URL or the database name equals the production values the owner gave, or APP_ENV is production, STOP immediately and report. If anything differs from what the owner described as simulation, STOP and ask.
- Allowed on the server: read-only inspection (ls, cat of non-secret files, git status/log, php artisan about/route:list/migrate:status/schedule:list, tail of logs with secrets masked), the deploy steps below, php artisan commands defined in this repo, SELECTs on Demo Shop and test-account data, and cleanup of data YOU created.
- FORBIDDEN on the server: migrate:fresh, migrate:reset, db:wipe, any DROP or TRUNCATE or DELETE outside rows you created and logged, git push, git push --force, git reset --hard (unless restoring the recorded pre-deploy HEAD with owner approval), rm -rf outside a temp directory you created, editing .env or any secret, editing crontab or installing a worker (owner does that), installing system packages, changing other shops' data or settings, sending any message to real customers, running paid LLM backfills or live evals without printing the estimated cost and getting the owner's confirmation, downloading database dumps or customer data to the local machine.
- Do not read or print real customers' names, phones, addresses or message text from any shop other than Demo Shop and the test accounts. When inspecting ai_runs or conversations, query only Demo Shop and test-account rows.
- Test data hygiene: prefix everything you create with [AI-TEST], log every created id (conversations, contacts, orders, mappings, tasks) in docs/PHASE5_LIVE_TEST_LOG.md, and delete or revert all of it at the end. Orders are never deleted by code paths that violate accounting rules; if a test order was created, cancel it through the normal app flow and note it.
- Record the ORIGINAL value of every setting you change (pipeline mode, ai_mode, budget caps, force-legacy switch, business hours, tone, policies) BEFORE changing it, and restore it after each test. Final state of the simulation server must equal the starting state plus the deployed Phase 5 code and migrations. All shops other than Demo Shop stay on legacy and untouched.
- Take a database backup (mysqldump to a directory outside the web root, on the server) BEFORE migrating; verify the file exists and is not empty; record path and size (not contents). If mysqldump is not allowed, stop and ask the owner to take the backup from cPanel and confirm.
- Record the pre-deploy git HEAD so rollback is one command. Follow docs/DEPLOY_CHECKLIST.md order exactly: stash server-only files if the owner's process requires it, pull, composer install if composer files changed, php artisan migrate --pretend (show the list to the owner in the log), php artisan migrate, npm build with Node 22, optimize:clear, app:preflight, webhooks:check-secrets (names only, no secrets). Migrations run BEFORE the new code serves requests where possible; Settings must never 500 if migration is missing.
- Rollback rule: if the smoke test after deploy fails, first revert to the recorded HEAD, rerun optimize:clear, rollback only the Phase 5 migrations with migrate:rollback --step=N (after showing the list), and restore the database backup ONLY with explicit owner approval. Report everything.

ROLES AND CONTEXTS
Every feature must work in THREE contexts and be tested in each: (1) seller (own shop only), (2) platform admin, (3) admin in view-as-seller (full seller power). A seller must never see another shop's data or admin-only controls. Use the owner-provided test accounts (environment variables). If no admin test account exists, ask the owner; never create new admin users. Dedicated test sellers may be created through the app's own seeders or factories on simulation, marked [AI-TEST], and removed at the end.

HOW TO TEST THE UI (in order of preference)
1 The browser tool, if it works: log in per context, follow the click paths, take before/after screenshots of every changed page in all three contexts.
2 If the browser tool fails: install Playwright locally in a scratch directory (not committed) and run headless tests against the local app, and later against the simulation URL.
3 If that is also impossible: Laravel feature tests plus HTTP requests with Inertia headers (X-Inertia, X-Inertia-Version) and assert props, plus exact click paths for the owner. Say plainly which method you actually used for each check. Never claim something was viewed in a browser if it was not.

RULES (whole phase)
- Small commits; full PHPUnit suite green at the end of each commit group. WooCommerce, order tables and points logic untouched. Legacy shops behave exactly as before.
- VISUAL DESIGN UNCHANGED: no new colors, fonts, spacing, layouts or component styles. Reuse existing components and Tailwind classes only. Add only the controls listed below. Do not remove the Platform AI Quota card.
- Bangla and English labels using the app's existing language mechanism (Bangla first if none). Every new route goes through RouteRegistry/PermissionGate, with rate limits where AI or LLM is involved. Defensive code: missing columns must not crash any page.
- Secrets only in encrypted DB settings; no new .env secrets; no secrets in logs, commits or reports.
- Honesty: report only what you actually ran, with real numbers. Anything you could not run goes under "owner must test".

BUILD
1 Inbox (resources/js/Pages/Messages/Inbox.jsx and controllers): wire the existing but unwired backend routes /note, /assign, /block into the right inspector. Add a collapsible "AI Run Trace": seller sees a simple "Why the AI replied this way" (intent, product used, tools used, handoff reason); admin and view-as see the full trace (understanding JSON, context sections used and trimmed items, tool calls with results, validator result, final action, fallback level, cost, latency). Add a "Conversation Summary" view with edit for seller and admin (editing writes a new summary version and is audit-logged). Add a handoff badge with reason and SLA countdown on conversation rows, and a needs-human filter. The existing Take Over / Give Back toggle must also set the conversation's AI pause correctly for the new pipeline.
2 Handoff queue: a list view using existing list styles (sorted by priority and SLA), with claim and resolve-with-note. A resolution note can be saved as knowledge (item 5).
3 AiActivity page parity: add Edit and Reject to the draft queue, add the client-side Stock-0 order-draft guard that Inbox already has, make Dismiss on suggestions persistent (server side), add 15-second polling to AiActivity and Comments pages (Inbox polls at 8 seconds).
4 Settings, AI section (existing form styles): structured business hours (Mon-Sun plus timezone Asia/Dhaka) replacing the free-text field while keeping the old value readable; tone selector (friendly, professional, short); allowed languages; outside_hours_action; handoff SLA minutes; optional AI-disclosure line shown on the first reply (seller setting, default off); ai_mode per channel and a per-conversation override (off, draft, auto, full_auto; old names kept).
5 Knowledge and policies: a structured Policy editor (delivery, payment, return, exchange, warranty, sizing, COD) writing to the policies table; FAQ and knowledge entries indexed by body (re-index job on save); a post-to-product mapping screen (recent posts or ads seen in context_sources and post_unmapped signals; the seller picks the product; saved as mapping); "Teach the AI": when a handoff is resolved with a seller answer, offer one click to save the Q&A as a knowledge chunk and trigger re-index. The legacy rules editor keeps working untouched.
6 Platform admin controls: per-seller pipeline mode switch (legacy, shadow, ai_first) with a confirmation step and an audit log row (who, when, from, to); a read-only per-seller usage and cost view (from usage_meter and ai_runs) and a per-seller daily LLM budget cap setting; a global emergency switch "Force legacy for all shops" that takes effect within one request, with audit log; a shadow-generation toggle per shop.
7 Meta compliance endpoints: POST /api/meta/data-deletion (verify Meta's signed_request with the app secret, fail closed, return the confirmation code and status URL as Meta requires), a status lookup page, POST /api/meta/deauthorize. Deletion removes or anonymizes the contact's conversation summaries, ai_runs context snapshots, knowledge tied to that contact and webhook payloads, while orders are retained as law and accounting require (document this in docs). Add a seller-initiated contact deletion action and php artisan ai:delete-contact. Update the privacy policy page text for AI processing, summaries and retention (30 and 90 days) without changing its design. Read Meta's current documentation before coding; do not guess the signed_request format.
8 Leave the unused "Platform AI Quota" card as is.
9 TEST TOOLING (needed for live testing without real customers): php artisan ai:simulate-inbound --business= --contact= --text= (and options for a voice or image placeholder, a post id, a comment) that feeds a message into the SAME ingestion path as a real webhook, and ai:simulate-meta-deletion for the signed request test. Both commands MUST refuse to run when APP_ENV is production, MUST refuse any business that is not Demo Shop or an [AI-TEST] business, must never send anything to Meta, Zernio or a customer (outbound is stubbed to record only), and must never print secrets (any HMAC is computed in-process from the encrypted setting and never shown). Add tests that prove each refusal.

STAGE L: AUTOMATED TESTS (add; all must pass locally)
Per control: renders for seller, admin, view-as; seller cannot reach admin-only routes or other shops (403/404); Inertia prop assertions; summary edit versioning and audit log; note, assign, block actions; handoff claim and resolve; drafts edit, reject, stock-0 guard; persistent dismiss; polling endpoints scoped; structured hours save and old value readable; policy editor; post mapping saves and the next DM from that post resolves the product; Teach-the-AI creates a chunk and re-indexes; pipeline switch confirmation and audit; global force-legacy effect within one request; deletion callback signature valid, invalid, replayed; deletion removes the listed data and keeps orders; missing-column resilience (Settings and Inbox do not 500); the simulate commands refuse in production and on other shops; budget cap stops LLM calls and still produces a holding reply plus alert; JS unit tests for new helpers; npm run build. Then the FULL PHPUnit suite and report real numbers.

STAGE L: LOCAL LIVE-STYLE CHECKLIST (run on the local app with seeded Demo Shop and test accounts; record step | expected | actual | pass/fail | evidence)
L1 Seller of Demo Shop: open Inbox, a conversation, the simple AI trace, edit the summary, add a note, assign, block and unblock.
L2 Admin: full trace and cost visible; admin view-as-seller can do everything the seller can and sees only that shop.
L3 Second seller: cannot see Demo Shop data; admin-only controls absent.
L4 Handoff via ai:simulate-inbound "refund chai": badge, SLA, claim, resolve, "Teach the AI", then a similar question uses the saved knowledge (check ai_runs).
L5 AiActivity: edit a draft, reject a draft, a stock-0 order draft is blocked, dismiss persists after reload, polling updates.
L6 Settings: business hours Sun-Thu 10:00-20:00; a simulated message outside hours follows outside_hours_action; tone change changes style; the AI disclosure line appears only when enabled.
L7 Policy editor: change the delivery charge; the simulated delivery question answers from the tool with the new value.
L8 Post mapping: map an unmapped post; simulate a DM from that post; the mapped product is used.
L9 Admin switches: pipeline switch with confirmation and audit row; force-legacy-for-all flips behavior at once; flip back.
L10 Budget cap: tiny cap; the AI stops calling the LLM; the customer still gets the holding reply plus an alert.
L11 Data deletion: valid, invalid and replayed signed requests; data removed; orders kept.
L12 Missing-column simulation: Settings and Inbox do not 500.
L13 Visual check: before/after screenshots (or the fallback method you used) of Inbox, AiActivity, Settings, Channels for seller, admin, view-as; list any visible design difference (there must be none besides the added controls).
Write the results to docs/PHASE5_GATE_L.md. Gate L is green only if every item passes.

STAGE S: SIMULATION SERVER (only after Gate L; follow the SSH SAFETY RULES)
S0 Identity check (hostname, whoami, pwd, branch, HEAD, APP_ENV, APP_URL, database name). Stop if it looks like production.
S1 Read-only baseline: migrate:status, schedule:list, queue worker heartbeat state, current settings snapshot (pipeline modes, ai modes, caps, switches; names and values that are not secrets), list of shops by id and pipeline mode (ids and modes only). Save the snapshot to the log.
S2 Backup the database; record path and size. Record the pre-deploy HEAD.
S3 Deploy exactly per docs/DEPLOY_CHECKLIST.md: pull, composer if needed, migrate --pretend, migrate, npm build, optimize:clear, app:preflight, webhooks:check-secrets (names only).
S4 Smoke tests right after deploy (stop and roll back per the rollback rule if any fail): the homepage and login load; seller Inbox, Orders list, Settings, Channels open without 500; a legacy shop's inbox and orders are unchanged; the Laravel log has no new errors; Demo Shop still on its recorded mode.
S5 Live tests on Demo Shop in ai_first with ai_mode draft (record original modes first; do not change any other shop):
 S5.1 Repeat L1 to L12 on the simulation URL in all three contexts with the owner's test accounts, using ai:simulate-inbound for message-driven steps; record evidence ids (ai_runs, handoffs, audit rows).
 S5.2 Screenshots (or the fallback method) of every changed page in all three contexts on the live simulation site.
 S5.3 Pages with missing columns cannot be tested by breaking the live DB; prove it from the local test and from code review, and say so.
 S5.4 Run php artisan ai:shadow-report for the test conversations.
 S5.5 Re-run a short legacy check: another shop's conversation still gets the old behavior; no ai_runs were created for it.
S6 Cleanup: delete or revert all [AI-TEST] data per the log, restore every changed setting to its recorded original value, flip the force-legacy switch back, confirm the final state equals the S1 snapshot plus the deployed code and migrations. Run the smoke test once more.
S7 Final server report: commands run by class, backup path and size, pre- and post-deploy HEAD, migrations run, rollback readiness, cleanup confirmation.
OWNER MUST TEST (list exactly, with click paths and what to type): a real message from a non-role Facebook profile to the connected test Page (handoff, then Teach the AI, then the same question again); the Bangla wording of every new label; visual approval of the changed pages; installing or confirming the worker cron.

REPORT FORMAT (write in Bangla, plain and complete)
1 সারাংশ (২-৩ লাইন)
2 যা সম্পূর্ণ হয়েছে (প্রতিটার প্রমাণ: ফাইল, commit hash, test নাম)
3 যা সম্পূর্ণ হয়নি বা বাদ পড়েছে ও কারণ
4 পাওয়া সমস্যা ও ঝুঁকি (গুরুত্বসহ)
5 আসল টেস্ট সংখ্যা (PHPUnit মোট/পাস/ফেল/স্কিপ/ত্রুটি, JS, build, eval)
6 Gate L ফল (লোকাল চেকলিস্ট L1-L13, ছক আকারে)
7 সার্ভার ধাপ: identity check ফল, ব্যাকআপের পথ ও আকার, deploy-এর আগে ও পরে HEAD, কোন migrations চলল, smoke test ফল, রোলব্যাক লাগল কি না
8 লাইভ টেস্টের ছক (S5): ধাপ | প্রত্যাশা | আসল ফল | পাস/ফেল | প্রমাণ (ai_runs id ইত্যাদি)
9 ক্লিনআপ ও সেটিং ফেরতের নিশ্চিতকরণ (কী কী মুছল, কী কী আগের মানে ফেরত গেল)
10 স্ক্রিনশট অবস্থা (ব্রাউজার, Playwright নাকি শুধু HTTP; তোলা গেছে কি না)
11 পরিবর্তিত ফাইল ও migrations (rollback নোটসহ)
12 বাংলা ও ইংরেজি নতুন লেখাগুলো (owner অনুমোদনের জন্য হুবহু)
13 Owner-কে যা নিজে টেস্ট করতে হবে (ধাপ ধরে)
14 Phase 6 শুরুর আগে owner-এর সিদ্ধান্ত
15 tag phase-5-ui-and-compliance, commit hash তালিকা
Do NOT start Phase 6. Do NOT touch production. Tag, push, report, stop.
