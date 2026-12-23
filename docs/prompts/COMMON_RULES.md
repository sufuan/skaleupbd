# Scalenow Bd — Common Rules (Environments, SSH Safety & General)

## ENVIRONMENTS AND GATES
- **STAGE L (local):** build and test everything; no server contact. Meta/Graph API calls are ALWAYS faked locally (`Http::fake`).
- **GATE L:** write `docs/WHATSAPP_GATE_L_STEP{N}.md` with real results. Only after it is green may you touch a server, and only when the owner said "deploy": full PHPUnit suite green (only the known `WebPushTest` local env error accepted), `npm run build` ok, JS tests ok, `ai:eval --validate` ok, the step's local checklist passes.
- **STAGE S (simulation over SSH):** identity check, baseline, backup, deploy, smoke tests, live tests, evidence export, cleanup, restore.
- **STAGE P (production):** FORBIDDEN. No SSH, login, deploy, migrate or reads of customer data. Exception only if the owner writes exactly `"PRODUCTION READ-ONLY CHECK APPROVED"`: then, showing each command first, you may run only `webhooks:check-secrets`, `migrate:status`, `app:preflight` and `SELECT COUNT(*)` checks.

## SSH SAFETY (Stage S)
- Use only the owner's SSH alias. Never ask for, print, copy, store or commit keys, passwords, tokens, app secrets or webhook secrets. Never print `.env` or encrypted settings. Never put a real WhatsApp token in a command, a log, a test file or a report.
- First commands: `hostname`, `whoami`, `pwd`, `git branch` and `HEAD`, `APP_ENV`, `APP_URL`, DB name (name only). If `APP_ENV` is `production`, or `APP_URL` or DB name equals the production values the owner gave, STOP.
- Allowed: read-only inspection; `docs/DEPLOY_CHECKLIST.md` steps in order (backup outside web root first, `migrate --pretend` then `migrate`, `npm build` with Node 22, `optimize:clear`, `app:preflight`); repo artisan commands; `SELECT`s and writes only on Demo Shop and `[AI-TEST]` rows.
- Forbidden: `migrate:fresh`, `migrate:reset`, `db:wipe`, `DROP`, `TRUNCATE`, `DELETE` outside rows you created and logged, `git push --force`, `git reset --hard` without approval, `rm -rf` outside your own temp dir, editing `.env` or `crontab`, installing packages or workers, touching other shops, messaging real customers, downloading dumps.
- Real WhatsApp sends from simulation are allowed ONLY to numbers on a simulation allowlist setting (owner's own test numbers). Any other recipient: block, log, no call to Meta. Local environment never sends.
- Tokens are entered by the OWNER through the platform's own form. You never see them. Test with a clearly fake token on local; on simulation use only what the owner entered.
- Test data prefixed `[AI-TEST]`; log every id; record the ORIGINAL value of each setting before changing and restore after each test; before live tests assert `daily_llm_cap` null, `force_legacy_all` off, `ai_panic` off. Export an evidence summary before cleanup. Final state = starting snapshot plus deployed code and migrations. All shops except Demo Shop stay legacy.

## GENERAL
- Small commits; full suite green after each commit group. Three contexts for every route or page touched, tested in each: seller (own shop only), platform admin (all), admin in view-as-seller (full seller power).
- Routes go through `RouteRegistry`/`PermissionGate`; rate limits on public and LLM routes; missing columns must never crash a page (`SchemaGuard`). Bangla and English labels via the existing language mechanism.
- Secrets only encrypted in the database. No tokens, app secrets, verify tokens or full message bodies in logs, reports or commits. Mask phone numbers in logs.
- Do not guess Meta fields or limits: read Meta's CURRENT official documentation and write what you verified (with the doc URL and date) in `docs/WHATSAPP_META_NOTES.md`; anything unconfirmed goes to `docs/OPEN_QUESTIONS.md` and you ask the owner. Graph API version is one config constant taken from the current docs.
- Honesty: report only what you actually ran, with real numbers; everything else goes under "owner must test". Never claim a browser view you did not do.
