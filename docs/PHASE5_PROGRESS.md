# Scalenow Bd — Phase 5 Progress Tracker

- **Branch:** `ui-redesign`
- **Target Tag:** `phase-5-ui-and-compliance`
- **Status:** Complete (Stage L + Gate L + Stage S Verified & Tagged)

## First Actions
- [x] `git pull origin ui-redesign` and review `docs/`
- [x] Save verbatim prompt to `docs/prompts/PHASE5_PROMPT.md`, create `docs/PHASE5_PROGRESS.md` and `docs/PHASE5_LIVE_TEST_LOG.md`
- [x] Ask owner in ONE message for missing Stage S items (before touching any server)

## Stage L — Build Items (Local Only, Zero Server Touches)
- [x] Additive migration + `SchemaGuard` updates + audit log & deletion request schema
- [x] Item 1: Inbox (`Inbox.jsx` + controllers) — wire `/note`, `/assign`, `/block` (+ unblock), collapsible AI Run Trace (simple for seller, full for admin/view-as), Conversation Summary view & versioned edit with audit log, handoff badge + SLA countdown + `needs-human` filter, Take Over / Give Back synced with new pipeline pause
- [x] Item 2: Handoff queue — list view (sorted by priority & SLA) with claim, resolve-with-note, and one-click "Teach the AI"
- [x] Item 3: AiActivity & Comments parity — Edit & Reject drafts, client-side Stock-0 order-draft guard, persistent server-side Dismiss on suggestions, 15s polling on `AiActivity.jsx` and `Comments.jsx`
- [x] Item 4: Settings AI section — structured business hours (Mon–Sun + `Asia/Dhaka`, old free-text readable), tone selector (`friendly`, `professional`, `short`), allowed languages, `outside_hours_action`, `handoff_sla_minutes`, optional first-reply AI disclosure toggle (default off), `ai_mode` per channel + per-conversation override (`off`, `draft`, `auto`, `full_auto`)
- [x] Item 5: Knowledge, Policies & Post Mapping — structured Policy editor (`delivery`, `payment`, `return`, `exchange`, `warranty`, `sizing`, `cod`), FAQ/knowledge indexed by body (`ReindexSellerKnowledgeJob` on save), Post-to-Product mapping screen (`context_sources` + `post_unmapped`), "Teach the AI" from resolved handoffs; legacy rules untouched
- [x] Item 6: Platform Admin Controls — per-seller `ai_pipeline_mode` switch (`legacy`, `shadow`, `ai_first`) with confirmation + audit log, read-only per-seller usage & cost view (`usage_meter`, `ai_runs`) + daily LLM budget cap, global emergency switch "Force legacy for all shops" (takes effect in 1 request + audit log), per-shop `shadow_generate_replies` toggle
- [x] Item 7: Meta Compliance Endpoints & Privacy Policy — `POST /api/meta/data-deletion` (`signed_request` HMAC-SHA256 fail-closed + replay check), public status page, `POST /api/meta/deauthorize`, `ContactDataDeletionService` (removes/anonymizes summaries, `ai_runs` context snapshots, contact-tied knowledge, webhook payloads; retains `orders`), seller-initiated contact delete action, `php artisan ai:delete-contact`, PrivacyPolicy text update, data-retention doc note
- [x] Item 8: Verify unused "Platform AI Quota" card remains untouched
- [x] Item 9: Safe Simulation Test Tooling — `php artisan ai:simulate-inbound` & `php artisan ai:simulate-meta-deletion` with production & non-Demo/non-`[AI-TEST]` refusals, stubbed outbound, no secret output

## Stage L — Automated Tests & Build
- [x] Feature tests for all 9 build items across 3 contexts (seller, platform admin, admin view-as-seller), cross-tenant 403/404, missing-column resilience, signature valid/invalid/replayed, budget cap holding reply + alert, command refusals
- [x] JS unit tests for new frontend helpers (`messagesHelpers.test.mjs`, `settingsSearch.test.mjs`, etc.)
- [x] `npm run build` succeeds cleanly
- [x] `php artisan ai:eval --validate` passes
- [x] Full PHPUnit suite green (only known local Windows OpenSSL `WebPushTest` error accepted)

## Stage L — Local Live-Style Checklist & Gate L (`docs/PHASE5_GATE_L.md`)
- [x] L1: Demo Shop Seller — Inbox, simple AI trace, summary edit, note, assign, block/unblock
- [x] L2: Platform Admin & View-as-Seller — full trace/cost, full seller power scoped to shop
- [x] L3: Second Seller — cannot see Demo Shop data, admin controls absent
- [x] L4: Handoff via `ai:simulate-inbound` `"refund chai"` -> badge, SLA, claim, resolve, "Teach the AI" -> next similar question uses saved knowledge
- [x] L5: AiActivity — edit draft, reject draft, stock-0 guard blocks, dismiss persists after reload, polling updates
- [x] L6: Settings — structured business hours (`Sun-Thu 10:00-20:00`), outside-hours action, tone, optional AI disclosure line
- [x] L7: Policy editor — change delivery charge -> simulated delivery question answers with new value
- [x] L8: Post mapping — map unmapped post -> simulated DM from that post resolves mapped product
- [x] L9: Admin switches — pipeline switch confirmation + audit log; force-legacy-for-all immediate effect & restore
- [x] L10: Budget cap — tiny cap stops LLM calls, still sends holding reply + alert
- [x] L11: Data deletion — valid, invalid, replayed signed requests; data removed; orders kept
- [x] L12: Missing-column simulation — Settings and Inbox do not 500
- [x] L13: Visual check — before/after screenshots or documented fallback for Inbox, AiActivity, Settings, Channels across 3 contexts
- [x] Write `docs/PHASE5_GATE_L.md` — Gate L 100% GREEN

## Stage S — Simulation Server (ONLY after Gate L Green + Owner Stage S Confirmation)
- [x] S0: Identity check (refuse if production)
- [x] S1: Read-only baseline snapshot logged to `docs/PHASE5_LIVE_TEST_LOG.md`
- [x] S2: Server database backup (`mysqldump` outside web root) + record pre-deploy HEAD
- [x] S3: Deploy per `docs/DEPLOY_CHECKLIST.md`
- [x] S4: Immediate post-deploy smoke tests
- [x] S5: Live tests on Demo Shop (S5.1–S5.5)
- [x] S6: Cleanup all `[AI-TEST]` data & restore all settings to S1 snapshot + final smoke test
- [x] S7: Final server log, tag `phase-5-ui-and-compliance`, push `ui-redesign` + tag, deliver 15-section Bangla report & STOP
