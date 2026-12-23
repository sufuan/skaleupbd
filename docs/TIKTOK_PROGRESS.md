# TikTok DM & Comments (via Zernio) — Progress Checklist

- [x] Pre-Step: Pull `ui-redesign`, save `docs/prompts/TIKTOK_PROMPT.md`, read `docs/prompts/COMMON_RULES.md`, create `docs/TIKTOK_PROGRESS.md`

## Step 0: Audit, Verification and Plan (read-only; NO code, NO migrations)
- [x] 0.1 Codebase audit -> `docs/TIKTOK_AUDIT.md` (CURRENT STATE table + items a–h)
- [x] 0.2 Verify Zernio OpenAPI/docs & TikTok official docs -> `docs/TIKTOK_META_NOTES.md` (+ update `docs/OPEN_QUESTIONS.md`)
- [x] 0.3 Adapt target architecture & data model -> `docs/TIKTOK_ARCHITECTURE.md`
- [x] 0.4 Tag `tiktok-step-0`, push, report in Bangla, ask owner for Step 0 confirmations

## Step 1: Fix the Four Open Bugs First
- [x] 1.1 Deterministic order breakdown (OB325) + validator + challenge re-read across Messenger & WhatsApp
- [x] 1.2 Admin Zernio status page (`/admin/settings/zernio/status` HTML/JSON, cap & estimated cost, 24h errors)
- [x] 1.3 Full seller-side Zernio leak audit & removal + automated HTML/props/translation leak scan test
- [x] 1.4 Verify WhatsApp Message Templates panel on local & simulation (3 contexts, APPROVED mapping, MARKETING block)

## Step 2: Verify TikTok Connection Facts with Real Probe (deploy required)
- [ ] 2.1 `php artisan tiktok:verify-connection {business}` + live probe on `@scalenowbd5` -> `docs/TIKTOK_PROBE_RESULT.md`

## Step 3: Schema and Inbound (DM and Comments)
- [ ] 3.1 Additive guarded migrations, models, `SchemaGuard`, Zernio webhook TikTok DM & comments ingest, `ai:simulate-inbound --platform=tiktok`, Inbox TikTok badge & filter

## Step 4: Outbound, TikTok Window Rules and AI Replies
- [ ] 4.1 `TikTokSendLedger` / `WindowGuard` (48h + 10-msg cap, 8 AI + 2 human reserve), Zernio TikTok sender adapter with Idempotency-Key & 429 retry, error mapping, AI rules, kill switches, tests

## Step 5: Seller Connect, Instruction Page, Admin Controls
- [ ] 5.1 Seller TikTok connect card (zero Zernio text), `/help/tiktok-setup`, `tiktok:check-links`, admin per-seller switch & cost estimate, tests

## Step 6: Comments and Moderation
- [ ] 6.1 Comments page TikTok support, optional AI public reply (default off, no price), seller-only hide/unhide/delete/pin/like actions, context_sources, privacy deletion, tests

## Step 7: Evaluation and Quality Sample
- [ ] 7.1 60+ TikTok eval cases + fixture eval + live 20-turn quality sample -> `docs/QUALITY_SAMPLE_TIKTOK.md`

## Step 8: Full Simulation Live Test and Runbook (deploy required)
- [ ] 8.1 Full simulation live test + `docs/TIKTOK_RUNBOOK.md` + cleanup & restore
