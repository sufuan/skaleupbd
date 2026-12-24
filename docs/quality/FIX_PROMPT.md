QA FIX PROGRAM FOR SCALENOW BD: STEP-BY-STEP REMEDIATION OF THE AUDIT
Repo sufuan/skaleupbd, branch ui-redesign. Laravel 13, PHP 8.4, Inertia 2, React 18, Tailwind, Vite, MySQL on cPanel, database queue. Public brand exactly "Scalenow Bd" ("SkaleUp" is an internal repo name).

SOURCE OF TRUTH (read first)
docs/quality/FINDINGS_INDEX.md, FULL_AUDIT_REPORT_BN.md, MODULE_REPORT_BN.md, MODULAR_EXECUTION_PLAN_BN.md, PRODUCTION_READINESS_CHECKLIST.md, DESIGN_SYSTEM_PROPOSAL.md, ROUTES_MATRIX.md, COMPONENT_INVENTORY.md, DESIGN_TOKENS_FOUND.md, docs/DEPLOY_CHECKLIST.md, and the earlier docs/ (AUDIT, ARCHITECTURE, PHASE*, WHATSAPP*, TIKTOK*). Finding ids (Qn-nnn) are your work items.

HOW THIS PROGRAM RUNS
- The owner says "Step N করো" (build and test LOCALLY only) or "Step N deploy করো" (also deploy to the SIMULATION server after the local gate is green). Do ONLY the named step, then stop and report. Never start the next step yourself.
- First session: git pull origin ui-redesign; save this prompt verbatim to docs/quality/FIX_PROMPT.md; create docs/quality/FIX_PROGRESS.md (one checklist line per work item below) and docs/quality/FIX_LOG.md (per item: finding id, re-verification result, tests added, commit hash, status FIXED / REFUTED / ALREADY-FIXED / DEFERRED, notes). Update and commit after EVERY finished item, so an interrupted session (the owner has a 5-hour limit) resumes from the first unchecked item. At the start of every session read FIX_PROMPT.md, FIX_PROGRESS.md and FIX_LOG.md.
- Tag before and after every step: qa-step-N-before, qa-step-N-done. Push to origin ui-redesign is allowed (never --force, never other branches). Before the first push, check that no deploy hook or CI auto-deploys on push; if anything could deploy, do not push and tell the owner.

THE WORKFLOW FOR EVERY FINDING (mandatory)
1 RE-VERIFY: line numbers in the audit have drifted. Open the current code and reproduce or prove the finding. If it is no longer true, mark REFUTED or ALREADY-FIXED with evidence and move on.
2 TEST FIRST: for bugs, security, money, permissions and data findings write a failing test (or a characterization test that pins current correct behavior) BEFORE the fix. For pure UI/wording items use Playwright screenshots before and after.
3 MINIMAL FIX: change only what the finding requires. No drive-by refactors, no reformatting of untouched lines, no renames, no dependency changes outside Step 2.
4 PROVE: run the targeted tests, then the FULL suite. Compare with the baseline recorded in Step 0.
5 RECORD: update FIX_LOG.md and FINDINGS_INDEX.md (status and commit hash). Problems you discover on the way become new findings (Qx-NEW-nnn) and are NOT fixed unless the owner approves.
6 One finding (or one tightly related group) per commit. Message format: "fix(Q3-001): short description".

NON-NEGOTIABLE RULES
- NO PRODUCTION: never SSH to, log in to, browse, deploy to, migrate or read data from the production server or database. At the start of every server session run an identity check (hostname, whoami, pwd, git branch and HEAD, APP_ENV, APP_URL, database name only). If APP_ENV is production, or APP_URL or the database name equals the production values the owner gave, STOP. Only if the owner writes exactly "PRODUCTION READ-ONLY CHECK APPROVED" may you run, showing each command first, php artisan migrate:status, app:preflight, webhooks:check-secrets, SELECT COUNT(*) queries and HTTP GET of public pages. You never deploy to production; the owner does.
- HIGH-RISK AREAS: orders, order creation entry points, stock, points, invoices, billing, WooCommerce, courier booking, SMS sending, webhooks, authentication. Tests first, smallest possible change. WooCommerce is untouched unless a finding strictly requires it AND the owner approves. No schema change except additive migrations explicitly named in a step; NOTHING touches the orders table without owner approval.
- DESIGN: visual design is unchanged except where Step 6 or Step 7 explicitly says so. Reuse existing components and Tailwind classes. Every visible change gets before/after screenshots at 1440 and 390 widths in THREE contexts: seller, platform admin, admin in view-as-seller.
- THREE CONTEXTS: every route or page you touch is tested as seller (own shop only), platform admin (sees everything; no admin page may 404 or 403 for an admin) and admin in view-as-seller (full seller power). A seller never sees another shop's data, admin-only controls, or the word "Zernio" (case-insensitive) anywhere (HTML, Inertia props, errors, notifications, emails).
- SECRETS: never print, log, store or commit keys, tokens, passwords, .env contents or encrypted settings. Do not edit .env or crontab. No full message bodies or personal data in logs; mask phone numbers.
- HONESTY: report only what you actually ran, with real numbers. Never claim a browser view you did not do (headless Playwright is fine if you say so). Anything unverified goes under "owner must test".
- No auto-formatters over the whole repo. Format only the lines you changed.
- Legacy shops, Messenger, WhatsApp (own-token) and TikTok behavior must not regress.

LOCAL GATE (before any server contact in a step)
Write docs/quality/GATE_STEP_N.md with real results: full PHPUnit suite green (the only accepted failure is the known WebPushTest local OpenSSL error; after Step 0 NO other failure is accepted), npm run build ok, JS tests ok, ai:eval --validate ok, every step checklist item passes locally, git diff reviewed.

SIMULATION DEPLOY RULES (only when told "deploy")
- Use only the owner's SSH alias. First commands: the identity check above. Take a database backup outside the web root before migrating (record path and size; if mysqldump is not allowed, stop and ask). Record pre-deploy HEAD. Follow docs/DEPLOY_CHECKLIST.md exactly (migrate --pretend then migrate, build with Node 22, optimize:clear, app:preflight). Smoke tests after deploy; if they fail, revert to the recorded HEAD and roll back only this step's migrations after showing the list; restore the DB only with owner approval.
- Allowed: read-only inspection, repo artisan commands, SELECTs and writes only on Demo Shop and [AI-TEST] rows (log every id; delete them at the end). Forbidden: migrate:fresh, migrate:reset, db:wipe, DROP, TRUNCATE, DELETE outside logged test rows, git push --force, git reset --hard without approval, editing crontab or .env, installing system packages, touching other shops, messaging real customers or real channels, heavy load tests (shared cPanel host), connecting extra paid accounts.
- Record the original value of every setting before changing it and restore it. Final simulation state = starting snapshot plus the deployed code and migrations.

STEP 0: SAFETY NET AND BASELINE (build the floor before touching anything)
0.1 Ask the owner in ONE message: SSH alias, simulation path and URL; production URL and database name (only so you REFUSE if you land there); test accounts via environment variables (seller, second seller, admin); and the decisions: (a) invoice numbering: keep global or per shop; (b) hide task/support placeholder menus from sellers (recommended yes); (c) friendly Bangla "inactive" page instead of a raw 403 for sellers without the Call Center pack (recommended yes); (d) FEST10/RETURN50 coupons: leave unchanged for now (recommended); (e) brand color is #411550 and the standard button style; (f) are composer updates beyond patch/minor allowed (recommended: no major jumps without approval). Then continue with the items below that do not depend on the answers.
0.2 Baseline: git status must be clean; tag qa-baseline; run the full PHPUnit suite, npm run build, JS tests, ai:eval --validate; record real numbers in docs/quality/BASELINE.md including every failure and its cause.
0.3 SERVER DRIFT (read-only on simulation, deploy-ready only if told): list git status on the server; show git stash list and the diffs of public/dev-autofill.js, resources/js/Components/PhoneHost.jsx and resources/js/Layouts/AppLayout.jsx against the repo; classify each diff as DEV-ONLY, LOCAL FIX or UNKNOWN; propose how to reconcile (commit what is wanted, drop what is dev-only) and write docs/quality/SERVER_DRIFT.md. Do NOT change the server without the owner's approval. This must be settled before Step 3 touches PhoneHost.jsx.
0.4 Make the red tests green for the RIGHT reasons: Q9-001 (AiPhase3PipelineTest lock test: find out whether it exposes a real concurrency bug that could cause double AI replies or is an environment/cache-driver problem; fix the code if it is a bug, never weaken the assertion), Q9-002 (/settings 173 queries: remove the N+1 with eager loading or caching until under the test limit, behavior identical), Q9-003 (the two stale Ads tests: update them only after confirming the CODE is the correct behavior, explain each), Q0-001 (stale orderHelpers JS test: same rule).
0.5 CHARACTERIZATION TESTS (Wave 0) for money-critical paths BEFORE any later step touches them. Pin the current correct behavior with tests: for EVERY order entry point (dashboard, POS, public storefront /order, WooCommerce import, AI order flow, call center) assert server-side price recomputation, discount and delivery math, stock reservation and release on cancel, points deducted exactly once and the zero-points behavior, invoice uniqueness, refund and cancellation effects, rounding. Add concurrency-style tests (two orders for the last unit; two invoice numbers requested together). Add permission and tenancy tests for sensitive routes (seller to admin, seller A to seller B, view-as boundaries, call-center gate). Add a test that no seller-facing output contains "zernio". If a test exposes a real bug, record it as a new finding; do not fix it in this step unless it is already in the list.
Deliverables: BASELINE.md, SERVER_DRIFT.md, a green suite, new tests, GATE_STEP_0.md. Tag qa-step-0-done.

STEP 1: SECURITY P0 AND P1 (smallest safe changes)
1.1 Q4-001 / Q8-004 (P0 SSRF): InventoryController::storeRemoteImage must use the existing SafeHttp/IpGuard. Tests: loopback, private ranges, link-local and cloud metadata addresses, redirects to internal hosts, non-image content types, oversize bodies, timeouts, IPv6, hostnames resolving to private IPs. Audit every other server-side fetch of a user-supplied URL (grep Http::, curl, file_get_contents) and report each as guarded or not; fix only unguarded ones that are user-controlled.
1.2 Q4-002: add throttle middleware to the 16 unthrottled API/webhook routes (6 couriers, 2 WooCommerce, sms/nishchit, 7 storefront webhooks). Limits must be GENEROUS (providers send bursts from few IPs; a dropped webhook is lost money). Use named limiters with high ceilings keyed by ip plus route. Tests: a burst of 100 legitimate requests passes; an abusive flood returns 429; signature checks still run first or alongside.
1.3 Q4-005 security headers via ONE middleware driven by config (each header switchable): X-Content-Type-Options nosniff; Referrer-Policy strict-origin-when-cross-origin; X-Frame-Options SAMEORIGIN (NOT DENY: the storefront wizard embeds same-origin iframes); Permissions-Policy that still allows microphone for same origin (the browser phone needs it) and camera for same origin; HSTS ONLY when APP_ENV=production over HTTPS, max-age 300 initially, NO includeSubDomains, NO preload (document the ramp-up plan in docs); Content-Security-Policy in REPORT-ONLY mode only, applied only to the seller/admin app routes and NOT to public storefront pages or the static storefront html (sellers load third-party pixels there). Verify with Playwright that the wizard iframe, the browser phone, Facebook/Meta flows, file uploads and the storefront all still work, and list the CSP violations seen in Report-Only for the owner to review. Do NOT enforce CSP in this program.
1.4 DEV BACKDOORS (not in the findings; verify): list every dev-login route, dev helper script (public/dev-autofill.js and similar), impersonation or debug route; prove from code how each is gated; make the gate fail closed (enabled only when APP_ENV is local or simulation, never by a lone flag); tests proving they return 404 under production config and that no dev asset is served in production. Report the result even if nothing is wrong.
1.5 Q4-006 targeted (NOT a global change): do NOT change $guarded on 122 models. Instead scan every controller create/update/fill/insert for $request->all(), unvalidated input or user-controlled keys reaching models with $guarded = []; fix each real case with validated()/only(); list the models where this is a real risk. Add tests for the highest-risk ones.
1.6 Q4-008 (SUSPECTED): verify whether the {!! !!} outputs in home.blade.php and page.blade.php can contain seller- or user-controlled text. If yes, sanitize with an allow-list HTML sanitizer; if they only render trusted static content, mark REFUTED. Q4-009: replace the dangerouslySetInnerHTML pagination label with a normal React render.
1.7 Q4-007: document that AmarSMS cannot sign callbacks; ensure the lookup is scoped and ignores unmatched logs; add the throttle; use a shared-secret token or IP allow-list only if the provider supports it (say which).
1.8 Q4-010: do not change session behavior blindly. Make the config read production-safe defaults where that cannot log users out, and put the exact production .env values the owner must verify (SESSION_SECURE_COOKIE, SESSION_SAME_SITE, SESSION_HTTP_ONLY, APP_DEBUG=false, APP_ENV=production, config cached) into docs/quality/OWNER_ENV_CHECKLIST.md.
Deliverables: fixes with tests, GATE_STEP_1.md, updated FIX_LOG. Tag qa-step-1-done.

STEP 2: DEPENDENCY ADVISORIES (isolated and careful)
Q4-003 (85 composer advisories, 17 HIGH) and Q4-004 (axios). Work in small, separate commits: first list each advisory with whether the vulnerable code path is reachable here. Update ONLY the affected packages within current version constraints (composer update vendor/package --with-dependencies); no major-version jumps without the owner's approval; keep PHP 8.4 compatibility; review the composer.lock diff and summarize it. Then: full PHPUnit suite, npm run build, JS tests, a Playwright smoke of the main flows in three contexts, a queue and scheduler smoke, and a check that every webhook route still verifies signatures. Check whether the simulation server can run composer install (or what the owner must do; cPanel often lacks composer) and write docs/quality/DEPENDENCY_UPDATE_NOTES.md including the rollback (restore composer.lock and package-lock.json from the tag). Tag qa-step-2-done.

STEP 3: LIVE BUGS AND RUNTIME PERFORMANCE
3.1 Q7-002 (P1) PhoneHost/phone.js 403 polling loop: the server passes an entitlement flag as a shared Inertia prop and the client does NOT poll or fetch phone-config unless the shop has the Call Center pack and the user has permission. Any 401/403 stops polling for the rest of the session. Timers are cleared on unmount and when the tab is hidden. Entitled users keep identical behavior (test it). Build on the reconciled drift from Step 0.3. Acceptance: Playwright over 60 seconds on a seller page without the pack shows zero call-center requests and zero console errors; with the pack the phone still registers and rings (use the existing test tooling; no real calls).
3.2 Q8-003: fix the timer leak in phone.js (every setInterval has a matching clear on all exit paths); add a unit test.
3.3 Q8-002: Inbox polling 3.5s to 8-12s with pause when the tab is hidden and resume on focus; WooConnectSection polling 8s to 15-20s and only while the connect panel is open. Keep Inbox freshness acceptable (document the choice).
3.4 Q7-003 (P1) View-as: reproduce in Playwright why "View shop" on /admin/sellers (POST /admin/sellers/{id}/view) does not start a view-as session and why view-as /dashboard stays on "Create Storefront" while Settings shows 6 of 6 done. Find the root cause (session, redirect, StoreSetupGate reading the admin's shop instead of the viewed shop, middleware order) and fix it. Tests: admin starts view-as from the sellers list, sees the seller's dashboard (not the setup gate), banner shown, write actions work with full seller power, exit works, no admin page 404s, a seller can never start view-as.
3.5 Q2-007: add withoutOverlapping(N) to the 7 scheduled commands with an explicit expiry (a few minutes, NOT the 24h default, so a killed process cannot block the schedule for a day); test the schedule list.
3.6 Q2-006: jobs: add $tries, $backoff and failed() handlers where missing. Jobs that cause external side effects (SMS sends, courier bookings, messages) must be idempotent or set tries=1; do not add retries that could double-send. Document per job.
3.7 Q2-005: the 58 swallowed catch blocks: add structured logging (no secrets or message bodies) without changing control flow; where swallowing hides a user-visible failure, report it as a finding instead of changing behavior.
Deliverables, GATE_STEP_3.md, tag qa-step-3-done.

STEP 4: MONEY AND DATA CORRECTNESS (only after Step 0.5 tests exist)
4.1 Q3-001 invoices: write the concurrency test first. Fix ONLY the race: make number allocation atomic (row lock or DB-side increment) per the owner's decision from 0.1 (a); do NOT change the invoice number format or break continuity; check the unique constraint; no change to the orders table. If the decision is "per shop", implement it in a way that cannot produce a duplicate or a gap in existing sequences, and explain the migration of the counter.
4.2 Q2-008: replace the direct env() read (PlatformDynamicSettings.php) and any other env() outside config files with config(); add a test with config cached semantics; list every env() call outside /config.
4.3 Q3-002 and Q3-003: remove the double accountsPayload query; compute unsettled payouts in SQL rather than loading all delivered orders into memory; identical numbers before and after (compare on seeded data).
4.4 Q3-005 (Auto Pick claim lock) is DEFERRED: it needs orders-table columns. Write a one-page design note with options that do not touch orders (for example a separate claims table) in docs/quality/AUTOPICK_CLAIM_DESIGN.md and stop.
4.5 Re-run all Step 0.5 characterization tests: they must pass unchanged.
Tag qa-step-4-done.

STEP 5: SETTINGS, MESSAGING AND MENU CLEANUP (low risk, high clarity)
5.1 Q2-004 stored-only forms (ai_limits, sms_otp, courier_platform, call_center_pricing): do NOT delete the "Platform AI Quota" card or any form. Add a clear badge "এখনো সক্রিয় নয় — শুধু সংরক্ষিত" (and English) to admin-only forms whose values nothing reads; verify each claim with a code search before badging; hide none from admins; sellers never see these.
5.2 Q1-003: remove the duplicate SELLER_CATALOG/PLATFORM_CATALOG in Settings/Index.jsx by using the single catalog in settingsSearch.js; keep settingsSearch.test.mjs passing and extend it.
5.3 Q6-003: add the Bangla search keyword "টাকা" (payment gateway, billing, finance, points) and other missing Bangla terms found by testing (ফেসবুক, ডেলিভারি, পয়েন্ট, কুরিয়ার, এসএমএস); fix the duplicate Facebook Page card on the Messaging tab so ONE card represents one connection (respect "one page, one DM door"; the seller never sees the word Zernio). Tests for search results and for a single card.
5.4 Q1-006: per owner decision 0.1(b) hide the task and support placeholder menus from sellers (keep routes), tested in three contexts.
5.5 Q1-005 coupons: no change unless the owner decided otherwise; list every location in docs.
5.6 Q4-007 follow-ups and Q2-004 findings that remain: update the log.
Tag qa-step-5-done.

STEP 6: UX FOR NON-TECHNICAL SELLERS (wording approved by the owner first)
6.1 Q6-001 jargon: produce docs/quality/UX_WORDING_PROPOSAL.md: table of every seller-visible jargon string found (token, window, API, webhook, WABA, PBX, handoff, pipeline, shadow, intent, SLA, template, etc.): file and key, current text, proposed plain Bangla (and English), why. STOP and wait for the owner's approval of the wording. Only then apply approved strings through the existing language files (no logic change). Admin-only screens may keep technical words.
6.2 Q3-004: create one helper that turns exceptions into short friendly Bangla messages with a safe reference code, logs the raw exception server-side, and replace the 46 raw $e->getMessage() leaks in batches with tests that assert no stack text, file path, SQL or provider detail reaches the seller.
6.3 Call Center without the pack (decision 0.1(c)): render the existing CallCenter/Inactive (or Setup) page in friendly Bangla with what to do next, instead of a raw 403, for sellers; admin unaffected.
6.4 Q0-003 Bangla font: add Hind Siliguri (self-hosted woff2 subset in public/fonts with font-display: swap, or a Google Fonts link with preconnect if self-hosting is impossible) and check line-height clipping of Bangla text on key pages; no layout shift beyond what is needed.
6.5 Q8-005 and Q0-002: page titles via <Head> for /inventory, /messages, /delivery and any page without one (Bangla and English); stop the favicon 404 on error pages; compare the server's public/.htaccess (read-only) with a standard Laravel one and commit the IDENTICAL working copy to the repo so deployment no longer depends on a file outside git (never change rewrite behavior).
6.6 Q5-003 mobile overlap in /storefront/wizard (public/scalenow-bd-storefront-v2.html at 390px) and Q5-004 dashboard chart date labels clipped on mobile: fix with the smallest CSS/chart option changes; before/after screenshots at 390 and 1440.
6.7 Empty, loading and error states: for the 10 most-used pages list any that show a blank or raw error and fix only the clear gaps with existing components.
Tag qa-step-6-done.

STEP 7: DESIGN CONSISTENCY (largest visual change; strict control)
7A PROPOSAL (no migration yet): from DESIGN_SYSTEM_PROPOSAL.md and the owner's answer 0.1(e), produce docs/quality/DESIGN_STANDARD.md and screenshots of the proposed standard set: primary, secondary, danger, ghost buttons; sizes; inputs; badges; alerts; modals; tables; cards; with the brand color. Choose the dominant existing style per primitive from the data in COMPONENT_INVENTORY.md unless the owner overrides. STOP and wait for the owner's approval.
7B FOUNDATION: after approval create the shared primitives (Button, Input, Badge, Alert, Modal etc. as needed) and the design tokens in the existing Tailwind config, with unit tests and a hidden internal preview page for admin only. No page changes yet.
7C MIGRATION IN WAVES (one page group per commit group, each with before/after screenshots at 1440 and 390 in three contexts and a Playwright check that every button still works): (1) Orders and POS, (2) Inventory, (3) Messaging, (4) Settings, (5) Delivery and Finance, (6) Marketing, Ads, Customers, (7) Call Center, (8) Storefront builder UI, (9) Admin/platform pages, (10) public pages. Replace only styling, never behavior; do NOT mass search-and-replace; keep a mapping table old class set to new variant in docs. Consolidate hard-coded hex and inline color styles into tokens where visually identical; list colors that need an owner decision. Stop after each wave if the owner asks; otherwise stop after wave 10 and report.
Acceptance: the count of distinct button class strings drops from 381 to the agreed handful; no page uses a non-standard primary color; no visual regression found in screenshot comparison.
Tag qa-step-7-done.

STEP 8: PERFORMANCE
8.1 Q8-001: lazy-load PhoneHost/JsSIP so AppLayout no longer carries it for sellers without the pack; check other large dependencies in the shared chunk; report bundle sizes before and after.
8.2 Q8-005: find why / and /pricing issue about 333 asset requests (production build not using the manifest correctly, no chunk grouping, preloading everything, dev assets served?); fix it; measure.
8.3 Lighthouse (mobile and desktop) on the 10 most important pages before and after on simulation; report LCP, CLS, TBT/INP, transfer size, request count. Image sizes and dimensions where they are the cause.
8.4 Polling budget: compute requests per minute per open tab after Step 3 and what that means for 100 sellers.
Tag qa-step-8-done.

STEP 9: SAFE CLEANUP
9.1 Q1-004: delete the 7 unused Breeze components only after proving no import, no dynamic import and a clean build.
9.2 Q1-002: consolidate the xsrf()/call() helper copied in 5 storefront partials into one module with tests (storefront only; WooCommerce untouched).
9.3 Q6-002: leave "SkaleUp" in localStorage keys and event names if renaming would lose user state; if renamed, migrate with a fallback read of the old key; user-visible text must never say SkaleUp.
9.4 Other duplicates (Q1-001) and big files (Q0-004): DO NOT refactor now; produce a ranked list for later.
9.5 Explicitly NOT in this program: Q2-001 legacy RuleBrain removal, Q2-002 global tenant scopes, Q2-003 policies, Q4-006 global $guarded rewrite, Q3-005 auto-pick lock, large file splits. Write docs/quality/NEXT_PROGRAM.md with the preconditions for each.
Tag qa-step-9-done.

STEP 10: FINAL REGRESSION AND READINESS
10.1 Full PHPUnit, JS tests, build, ai:eval, and the whole characterization suite.
10.2 Re-run the audit's checks: route crawl in four roles (seller, second seller, admin, view-as): no 500, no unexpected 403/404, no console errors, no failed network requests; link integrity; CRUD smoke with [AI-TEST] data; Playwright smoke of 25 key scenarios; accessibility scan (axe) on main pages with before and after counts; Lighthouse; mobile overflow check on 390 and 360; security header check by HEAD; the "zernio" string scan for sellers; dev routes 404 under production config; messaging regression of 5 turns each on Messenger, WhatsApp and TikTok (simulation commands, no real sends).
10.3 Update FINDINGS_INDEX.md with the final status of EVERY finding (FIXED, REFUTED, ALREADY-FIXED, DEFERRED with reason and commit hash) and update PRODUCTION_READINESS_CHECKLIST.md item by item with GREEN, YELLOW or RED and evidence.
10.4 docs/quality/PRODUCTION_STEPS_FOR_OWNER.md: the exact owner-only steps for production in order (backup and restore test, preflight, webhooks:check-secrets on production data, the .env checklist, composer and npm build on the server, migrations list with locking warnings, cron and worker lines, smoke tests, rollback commands, what to watch in the first 24 hours). You never run any of it.
10.5 Cleanup of simulation test data and restore of settings; git status clean.
Tag qa-step-10-done.

REPORT FORMAT AFTER EVERY STEP (write in Bangla, plain and complete)
1 সারাংশ (২-৩ লাইন)
2 কোন Step ও কোন finding-গুলো করা হলো (প্রতিটার স্ট্যাটাস: FIXED / REFUTED / ALREADY-FIXED / DEFERRED, commit hash)
3 প্রতিটা fix-এর প্রমাণ: কোন টেস্ট আগে ব্যর্থ ছিল এখন পাস, বা আগে-পরে স্ক্রিনশটের নাম
4 আসল টেস্ট সংখ্যা (PHPUnit মোট/পাস/ফেল/স্কিপ/ত্রুটি, JS, build, eval) এবং baseline-এর সাথে তুলনা
5 যা সম্পূর্ণ হয়নি বা বাদ পড়েছে ও কারণ
6 নতুন পাওয়া সমস্যা (Qx-NEW) ও ঝুঁকি, গুরুত্বসহ
7 Gate ফল
8 (শুধু deploy হলে) সার্ভার ধাপ: identity check, backup path ও size, HEAD আগে-পরে, migrations, smoke, রোলব্যাক লেগেছে কি না
9 (শুধু deploy হলে) লাইভ যাচাইয়ের ছক: ধাপ | প্রত্যাশা | আসল | পাস/ফেল | প্রমাণ
10 ক্লিনআপ ও সেটিং ফেরতের নিশ্চিতকরণ
11 পরিবর্তিত ফাইল ও migrations (rollback নোটসহ)
12 Owner-কে যা নিজে করতে বা অনুমোদন দিতে হবে
13 পরবর্তী Step শুরুর আগে owner-এর সিদ্ধান্ত
14 tag ও commit hash তালিকা
Never start the next step. Never touch production. Tag, push, report, stop.
