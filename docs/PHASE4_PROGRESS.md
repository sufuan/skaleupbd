# Phase 4 Progress Tracker

- **Branch:** `ui-redesign`
- **Prompt archive:** `docs/prompts/PHASE4_PROMPT.md`
- **Resume rule:** Always read `docs/prompts/PHASE4_PROMPT.md` and this file, then continue from the first unchecked item.

## First Actions
- [x] Pull `origin ui-redesign` and read settled docs (`AUDIT.md`, `ARCHITECTURE.md`, `OPEN_QUESTIONS.md`, `ZERNIO_PHASE2_NOTES.md`, `PHASE3_NOTES.md`, `DEPLOY_CHECKLIST.md`)
- [x] Save verbatim prompt to `docs/prompts/PHASE4_PROMPT.md` and create `docs/PHASE4_PROGRESS.md`

## Part A — Phase 3 Shadow-Test Corrections
- [x] **A1**: Reproduce all 8 shadow-test cases in fixture regression tests & document exact `file:line` root causes in `docs/PHASE4_NOTES.md`
- [x] **A2**: Deterministic `ProductResolver` (typo tolerance, focus override rules, context_source priority, ambiguity -> `needs_clarification`, drop unknown LLM `product_id`s)
- [x] **A3**: Deterministic `LanguageDetector` + maintained Banglish lexicon file (`bn` / `banglish` / `en` / `mixed`; `"dam?"` = `banglish`)
- [x] **A4**: Evidence-backed entity verifier (verbatim quote in customer messages required; drop invented entities like `"blue"`)
- [x] **A5**: Voice root-cause diagnosis & fix (`transcript_status=failed` + reason + placeholder + risk flag for honest reply)
- [x] **A6**: Image root-cause diagnosis & fix (`product_image_hashes` backfill command with `--dry-run` + cost note, no guessing -> `needs_clarification`, preserve payment-proof flag)
- [x] **A7**: Post DM root-cause diagnosis & fix (Zernio/Meta exact fields documented in `docs/PHASE4_NOTES.md`, `context_sources` / `products.post_ids` resolution, `post_unmapped` signal)
- [x] **PART A GATE**: All 8 regression cases pass, `ai:eval --stage=understand` verified, full PHPUnit suite green (1274/1276 passed, 0 failures)

## Part B — Phase 4 Reply Engine Build
- [x] **B1**: `PolicyEngine` (deterministic hard handoffs, seller `ai_mode`, business hours, `outside_hours_action`, human pause, panic switch, opt-out pause, spam/abuse silence-only)
- [x] **B2**: `ReplyGenerator` + `prompts/reply_generator/v2.md` (bounded <=5 tool loop, language mirror, channel quick-reply/carousel caps from Zernio docs, grounded-only facts, bot honesty)
- [x] **B3**: `ReplyValidator` (extends `AiGuardService`: numbers match tools, no invented entities/policies/URLs/phones, language match, prompt-leak guard, tenant check, regenerate-once then fallback)
- [x] **B4**: `FallbackResponder` (Levels 1–5, ZERO SILENCE, 2h holding-line throttle after immediate first reply, deterministic templates even when LLM/provider down)
- [x] **B5**: `HandoffService` + `EscalateToHumanTool` + `php artisan ai:handoff-sla` (SLA alerts & Level 5 closing-window holding message)
- [x] **B6**: Order flow (`CreateOrderDraftTool` reusing existing server-side `OrderService`, step-by-step collection, summary confirmation, idempotency key, zero-points hold + holding reply, out-of-stock alternatives, commit negotiation state ONLY after successful send)
- [x] **B7**: Sending & pipeline modes (`legacy` unchanged, `shadow` switchable draft generation, `ai_first` cleanly bypasses legacy reply path — zero double replies; WindowGuard, Idempotency-Key, echo-loop & One-Page-One-DM-Door dedupe, `ai_runs` & `usage_meter` updates, async summary trigger)
- [x] **B8**: `php artisan ai:shadow-report --business= --days=` (plain text & CSV side-by-side legacy vs new draft, silence count, validator fail rate, fallback distribution, handoff rate, avg cost & latency)
- [x] **B9**: `ai:eval --stage=full` (fixture CI + `--live` cost confirmation) & 126 golden cases covering all Part A + Part B scenarios
- [x] **Tests & Verification**: Part B comprehensive tests, full PHPUnit suite (1282/1284 passed, 0 failures), `npm run build`, JS tests (8/8), `ai:eval --validate` (126 golden), `ai:eval --stage=full` (`response_rate=1.0`, `hallucinated_fact_rate=0.0`, `cross_tenant_leakage=0.0`)
- [x] **Release**: Tag `phase-4-reply-engine`, push to `origin ui-redesign`, deliver complete Bangla report
