# Scalenow Bd — AI Messaging & Zernio Codebase Audit (Phase 0)

- **Date:** 2026-12-22
- **Workspace:** `c:\laragon\www\scalenowbd_latest\scalenowbd`
- **Repository / Branch / HEAD:** `sufuan/skaleupbd` · branch `ui-redesign` · HEAD `d28927c` (clean working tree)
- **Runtime:** PHP `8.4.26` · Laravel `^13.17` · Inertia.js `^2.0` · React `^18.2` · Vite `^8.0` · MySQL (simulation/production) / SQLite (local tests) · Queue `database` (cPanel 1-min cron `queue:work --stop-when-empty --max-time=50 --tries=2`, no Redis/Reverb/Pusher)
- **Source-of-Truth Hierarchy:** Where any specification conflicts with `zernio-antigravity-handoff.md`, the handoff file takes precedence (specifically: branch `ui-redesign`, encrypted DB settings instead of `.env`, never deploy to production, zero UI redesign, WooCommerce one-click connect untouched).

---

## 0. Baseline Verification (Before Any Code Changes)

- **PHPUnit Full Suite** (`php -d extension=pdo_sqlite -d memory_limit=1536M vendor/bin/phpunit`):
  - **1,213 tests · 13,791 assertions · 692.9s**
  - **1,211 PASSED · 1 SKIPPED · 1 ERROR**
  - Pre-existing local Windows environment error: `Tests\Feature\WebPushTest::test_push_keys_command_sets_once_and_never_overwrites` (`tests/Feature/WebPushTest.php:118` -> `ECKey.php:160`: `Unable to create the key`, caused by Windows/Laragon OpenSSL EC keygen configuration, unrelated to messaging).
  - 1 deprecation notice: `tests/Feature/StorefrontBuilderWiringTest.php:41` (implicitly nullable `$sub`).
- **Frontend Unit Tests** (`node --test resources/js/Pages/Messages/messagesHelpers.test.mjs`):
  - **5/5 PASSED (0 failures, 685ms)**.
- **Linting / Static Analysis:** `laravel/pint ^1.27` is installed (`composer.json:27`) without a custom `pint.json`. No `phpstan.neon`, `psalm.xml`, ESLint, Prettier, or TypeScript config exists.

---

## 1. Current Architecture Map

### 1.1 End-to-End Message & Comment Flow (As Built Today)

```mermaid
flowchart TD
    Cust["Customer (Messenger / IG / WA / Comment)"] -->|"DM (Zernio-linked Page) or Zernio-only Comment"| ZW["POST /api/webhooks/zernio\nZernioWebhookController"]
    Cust -->|"Direct Meta DM / WA / Direct Comment"| MW["POST /api/webhooks/meta\nMetaWebhookController"]

    ZW -->|"HMAC X-Zernio-Signature\n(fail-open if no secret)\nFile cache lock dedupe"| Store["RuleBrainService::storeIncoming()\n+ ChatMessage / Comment row"]
    MW -->|"HMAC X-Hub-Signature-256\n(CROSS-TENANT BUG)\nDrops DM if Page linked in Zernio"| Store

    Store -->|"image"| ImgJob["ProcessMediaMessageJob\n(ImageMatchService: pHash + Gemini Vision)"]
    Store -->|"audio/voice"| VoiceJob["ProcessVoiceMessageJob\n(AiTalkerService::transcribe)"]
    Store -->|"text (debounced or sync)"| ReplyJob["ProcessAiReplyJob\n(+ 1-min cron ai:process-pending)"]

    ImgJob --> Brain
    VoiceJob --> Brain
    ReplyJob --> Brain["RuleBrainService::handleIncoming()\n(6,364 lines — RULE-FIRST ENGINE)"]

    Brain -->|"1. Keyword/Intent regex"| Match["matchRule() -> AiRule (27+ static intents)"]
    Brain -->|"2. Runs BEFORE Stage 2!"| Prod["resolveProduct() (ORDER BUG :4947 vs :5007)"]
    Match -->|"No rule matched"| Cls["Stage 2: AiClassifierService\n(LLM closed 27-intent JSON, DM only)"]
    Cls -->|"Maps back to AiRule or null"| Branch{"Matched rule / state?"}

    Branch -->|"No rule + no product\n(or knowledge title miss)"| Silent1["needs_human = true\nRETURN NULL (SILENCE)"]
    Branch -->|"No rule + product in focus"| Draft1["Forced DRAFT + needs_human = true\n(even in full_auto -> SILENCE)"]
    Branch -->|"Angry / Abuse / Bargain-no-product /\nOrder-no-product / Zero-points"| Silent2["needs_human = true\nMostly NULL or 24h-throttled holding line"]
    Branch -->|"Template / Negotiation / Order collect"| Slot["buildReply() with opaque ⟦slots⟧"]

    Slot -->|"Bypassed for 12+ flows"| Guard["RuleBrainService::moneyCheck()\n+ AiGuardService::claimViolations()"]
    Slot -->|"Only eligible flows"| Talker["AiTalkerService::phrase()\n(Slotted rewriter ONLY;\ndiscards if ANY digit appears)"]
    Talker --> Guard

    Guard -->|"Violation"| Flagged["status = flagged (Draft in Inbox)"]
    Guard -->|"draft mode / outside hours"| Draft2["status = draft (Waits in Inbox)"]
    Guard -->|"auto / full_auto + pass"| Out["MetaGraphService::dispatch()"]

    Out -->|"Thread stamped with Zernio conn"| ZOut["ZernioService::dispatch()\nPOST api.zernio.com/v2/messages"]
    Out -->|"Direct Meta thread"| MOut["Meta Graph API\n(Blocked for non-role Messenger users)"]

    Draft1 --> UI["Inbox.jsx (8s Inertia polling)\nComments.jsx / AiActivity.jsx (no polling)"]
    Draft2 --> UI
    Flagged --> UI
    Silent1 --> UI
```

### 1.2 Tenancy & Platform Admin Flow
- `ShopContext::id($request)` (`app/Support/ShopContext.php:1-205`) resolves the active business in order: `view-as` session (12h sliding TTL via `ViewAsReadOnly.php:45-83`) -> `$user->business_id` -> `adminShopId()` (`public_id = 'scalenow-admin'`) for platform admins.
- `PermissionGate` (`app/Http/Middleware/PermissionGate.php:1-82`) enforces default-deny route permissions via `RouteRegistry` (`app/Support/RouteRegistry.php:1-1195`).
- Points deduction (`1 point` on DB order insert, non-refundable; zero balance = read-only in Scalenow while external website orders are never blocked) is enforced server-side in order creation / `TokenGate`.

---

## 2. What Works Today (Verified Strengths)

1. **Multi-tenant Commerce Core & Server-Side Money Truth:**
   - `products`, `product_variants`, `orders`, `order_items`, `customers`, `product_image_hashes` are mature, tested, and enforce server-side totals, stock reservations, and points deduction.
   - `NegotiationService` (`app/Services/NegotiationService.php:1-155`) cleanly computes per-shop discount ladders (`max_discount`, `step`, `free_delivery_min`) with deterministic floor enforcement.
2. **Deterministic Safety Guards Already Built:**
   - `AiGuardService` (`app/Services/AiGuardService.php:1-286`) normalizes Bangla/English digits, extracts monetary figures, and validates claims (availability, unbacked promises, free delivery, URLs, foreign phone numbers) before send and on draft approval.
   - `RuleBrainService::moneyCheck()` (`app/Services/RuleBrainService.php:4625-4653`) prevents fabricated prices and math errors.
3. **Working Zernio Transport Door (Proven Live on 1 Test Page):**
   - `ZernioService` (`app/Services/ZernioService.php:1-271`) and `ZernioWebhookController` (`app/Http/Controllers/ZernioWebhookController.php:1-268`) already deliver live Messenger DMs to non-role customers via `POST https://api.zernio.com/v2/messages` with `Idempotency-Key` and encrypted DB credentials (`zernio.api_key_enc`, `zernio.webhook_secret_enc`).
   - Commit `d28927c` implemented cross-transport deduplication ("One Page, One DM Door": Zernio owns DMs when mapped; direct Meta owns free public comment replies when directly connected).
4. **Encrypted DB Multi-Model AI Config & Telemetry:**
   - `PlatformAiIntegration.jsx` + `AiTalkerService` (`app/Services/AiTalkerService.php:1-1232`) already store Gemini/Claude keys encrypted in `platform_settings` (`ai_integration`), support primary -> fallback model chains, log per-call token/latency/cost metrics to `ai_usage_logs`, and enforce per-seller overrides in `ai_seller_limits`.
5. **Sales Funnel & Inbox UI Foundation:**
   - `StageService` (`app/Services/StageService.php:1-267`) tracks monotonic funnel stages (`conversation_stage` / `stage_events`).
   - `Inbox.jsx`, `Comments.jsx`, `AiActivity.jsx` provide complete visual layouts, draft approval cards with client+server Money Guard checks, negotiation ladder display, 24h window badges, and Take Over / Give Back to AI toggles.
6. **WooCommerce One-Click Connect:** Working in production and isolated from messaging (must remain untouched).

---

## 3. What Is Broken or Missing — Root Causes with Code Evidence

### 3.1 Root Cause of "AI Auto-Reply Does Not Work Properly"

The system is fundamentally **rule-first with a constrained template rewriter**, not an AI-first conversational agent. Customers are dropped into silence or generic failures whenever they phrase questions outside static keyword patterns.

| Defect | Exact Code Location | Proven Behaviour & Root Cause |
|---|---|---|
| **1. `AiTalkerService` is only a slotted rewriter** | `app/Services/AiTalkerService.php:19-20, 1126-1174`<br>`app/Services/RuleBrainService.php:1727-1766, 5851-5860` | `RuleBrainService` generates a static template with `⟦product⟧`/`⟦price⟧` placeholders and asks the LLM only to rephrase it. `outputIsSafe()` (`:1126-1152`) **discards the LLM output if ANY digit or number word appears**, falling back to robotic templates. Twelve+ major flows (`order_summary`, `variant_question`, `collect_question`, `out_of_stock`, `product_clarify`, `insufficient_stock`, `variant_list`, `acknowledgement`, `presence`, handovers) bypass the LLM completely (`:5851-5860`). |
| **2. Unmatched message + no product = TOTAL SILENCE** | `app/Services/RuleBrainService.php:5799-5817`<br>`app/Services/RuleBrainService.php:2015-2040` | When no `AiRule` matches, `knowledgeFor()` (`:2015-2040`) scans `knowledge_entries` using **ONLY `title` words** (never searches `body`!). If it misses and `!$product`, it sets `needs_human = true` and returns `null` (**total customer silence**). |
| **3. Unmatched message + product in focus = Forced Draft (Silence)** | `app/Services/RuleBrainService.php:5818-5828, 5960-5973` | Even in `full_auto` mode, if no rule matched (`meta['no_rule'] = true`), the brain dumps `short_description`, forces `status = 'draft'`, sets `needs_human = true`, and sends nothing to the customer until a human intervenes. |
| **4. Lone `"dam?"` / `"rate?"` / `"how much?"` + Execution-Order Bug** | `app/Services/RuleBrainService.php:35, 1518-1556, 4947, 5007, 5506-5517, 5577-5584` | `"dam"` alone, `"rate?"`, `"how much?"`, `"tk?"` are missing from `INTENTS['price']` (`:35`). Worse, `resolveProduct()` executes at `:4947` **BEFORE** Stage 2 `classifyFallback()` at `:5007`. Because `$rule === null` at `:4947`, `$productDependent` is `false`, so `category_multi` candidate listing is skipped. If Stage 2 then classifies the turn as `bargain` or `order_intent` with `product_id = null`, it hits `:5506-5517` or `:5577-5584`, sets `needs_human = true`, and **returns `null` (silence)**. Even when `"price"` matches directly, `category_multi` (`:1541-1548`) blindly dumps the oldest 5 products (`orderBy('id')->take(5)`). |
| **5. Stage 2 (`AiClassifierService`) blind spots** | `app/Services/AiClassifierService.php:15-98`<br>`app/Services/RuleBrainService.php:1995-2012, 6272-6274` | (a) Never runs on Facebook/IG comments (`handleComment:6272-6274`); (b) closed 27-intent taxonomy returns `'other'` -> no `AiRule` -> silence; (c) returns `null` on missing key/budget/timeout/parse failure; (d) calls `$talker->complete($biz, $prompt)` without `conversation_id` (`:80`), breaking per-conversation monthly limit counting (`AiTalkerService.php:273-279`). |
| **6. Multiple silent handover & media/voice failure traps** | `RuleBrainService.php:170-182, 1886-1942, 3766-3790, 5080-5089, 5160-5204`<br>`ProcessMediaMessageJob.php:111-116`<br>`ProcessVoiceMessageJob.php:55-68, 82-89` | `angry` is silent by default (`angry_holding` defaults `false`); holding replies throttle to 1 per 24h (`:1938`); zero-points order hold (`:3766-3783`) is silent to the customer; failed voice download/transcription and non-product photos (e.g., bKash payment screenshots!) set `needs_human = true` with **zero customer acknowledgment**. |
| **7. Severe context amnesia (no memory, no post/ad source)** | `app/Services/RuleBrainService.php:1954-1988` | `conversationContext()` loads only the last 10 messages truncated to 300 characters each. There is no rolling structured summary, no long-thread memory, no tracking of which Facebook post/ad/comment started the DM, and no persistent customer preferences/objections. |

### 3.2 Zernio Multi-Tenant & Messaging Protocol Gaps

| Gap | Code / Operational Evidence | Impact |
|---|---|---|
| **Single-profile API key & webhook** | `zernio-antigravity-handoff.md` Section 6 (`profileId=6b28ac869d02b0f643df193e`, `webhookId=6b28b4b96b4f09f904da73b1`) | Second seller cannot receive webhooks or send messages until an all-profiles API key + all-profiles webhook (or per-profile provisioning) is configured. |
| **No seller self-connect OAuth flow** | `ZernioSettingsController.php`, `ZernioSettingsCard.jsx` | Platform admin must manually paste `accountId`, `profileId`, `pageId`. No `POST /v1/profiles` (`externalId = business_id`), no `GET /v1/connect/{platform}` (without Ads scopes!), no OAuth callback handler, and no seller-facing "Marketing Connector" notice. |
| **Missing lifecycle & delivery webhooks** | `ZernioWebhookController.php:57-67` | Only handles `message.received` and `comment.received`. Ignores `account.connected`, `account.disconnected`, `account.error`, `message.delivered`, `message.failed`. Expired Facebook tokens silently halt messaging without notifying the seller. |
| **Missing `WindowGuard` & messaging features** | `ZernioService.php:167-169, 217-237` | Hardcodes 24h block only; no structured `WindowGuard` supporting platform rules (`HUMAN_AGENT` tag for human replies after 24h once verified live, WhatsApp approved templates). Comment-to-DM (`POST /v2/comments/{id}/private-replies`) and quick-reply buttons are not wired. |
| **No 402 / 429 / 5xx retry/backoff or billing alert** | `ZernioService.php:196-204` | Single synchronous `Http::timeout(12)->post(...)` with no retry on 429/5xx and no platform-admin alert on `402 PAYMENT_REQUIRED` (which affects the whole Zernio workspace!). |

### 3.3 Database Schema & Indexing Gaps

- **Missing tables for target AI-first platform:** `knowledge_chunks`, `policies`, `ai_runs`, `handoffs`, `webhook_events` (for Meta/Zernio messaging), `conversation_summaries`, `context_sources`, `seller_settings`, `usage_meter`, `prompt_versions`, `eval_cases`.
- **Missing critical columns & indexes on existing tables:**
  - `conversations`: missing `customer_id` FK, `last_ai_run_id`, `handoff_reason`; **ONLY** `IDX(business_id)` exists — missing `IDX(business_id, channel, external_id)`, `IDX(business_id, last_message_at)`, `IDX(business_id, needs_human)` (and `MessagesController.php:68-73` notes duplicate conversation rows exist).
  - `chat_messages`: missing `normalized_text`, `ai_run_id`, `delivery_status`, `IDX(conversation_id, direction, id)`, `IDX(business_id, status)`.
  - `comments`: missing `UNIQUE(business_id, external_id)`.
  - `orders`: missing `conversation_id` FK (currently inferred via phone or `state_data['last_order']`).
  - `ai_activity`: missing `IDX(business_id, created_at)` and `IDX(conversation_id, id)`.
  - `ai_rules` & `ai_rule_proposals`: missing `IDX(business_id, active, trigger_type)` and indexed `pattern_key` (currently loads all proposals into PHP memory at `RuleBrainService.php:6179-6182` and `MessagesController.php:598-601`).
  - `products`: missing `post_ids` / post-to-product mapping and fulltext/search columns for Bangla/Banglish retrieval.

### 3.4 Frontend & Settings Gaps (Without Touching Visual Design)
- **Unwired backend routes:** `POST /messages/conversations/{conversation}/note`, `/assign`, `/block` (`routes/web.php:446-448`) and `POST /messages/activity/{activity}/correct` (`:452`) exist in controllers but are not wired in `Inbox.jsx` / `AiActivity.jsx`.
- **Draft queue parity:** `AiActivity.jsx:148-221` lacks Edit, Reject, and client-side Stock-0 order-draft guard (present in `Inbox.jsx:69,172-196`); Dismiss on suggested rules (`AiActivity.jsx:35,253-258`) is ephemeral React state.
- **No polling on Comments & Activity:** `Inbox.jsx:284-300` polls every `8s`; `Comments.jsx` and `AiActivity.jsx` have zero polling.
- **Unstructured working hours & missing tone control:** `Settings/Index.jsx:1414-1415` uses a free-text `working_hours` input; `BehaviorForm` (`:1522-1558`) has `honorific` but no explicit tone/language controls.
- **Duplicate stored-only AI quotas:** `PlatformDynamicSettings.jsx:900-937` (`POST /admin/settings/ai-limits`) stores settings that are never read by `AiTalkerService` (`routes/web.php:554-559`).
- **Missing Meta compliance endpoints:** `GET /privacy-policy` exists (`PrivacyPolicy.jsx:213-214`), but no programmatic Meta Data Deletion Callback or Deauthorize Callback route exists.

---

## 4. Reuse / Modify / Replace Matrix

| Area / File / Table | Decision | Rationale & Specific Action |
|---|---|---|
| `businesses`, `products`, `product_variants`, `product_image_hashes`, `orders`, `order_items`, `customers`, `channel_connections`, `conversation_stage`, `stage_events`, `ai_usage_logs`, `ai_seller_limits`, `platform_settings` | **REUSE** | Solid multi-tenant commerce, funnel, and usage foundations. Add only additive nullable columns and missing composite indexes. |
| `ShopContext`, `PermissionGate`, `RouteRegistry`, `TokenGate`, `NegotiationService`, `HonorificService`, `StageService`, `ImageMatchService` | **REUSE** | Keep intact; wrap `NegotiationService`, `Order` creation, and `Product` lookups behind deterministic AI tool classes. |
| `WooCommerce*` services & routes | **REUSE (DO NOT TOUCH)** | Owner hard rule: one-click WooCommerce connect works in production and must not be modified. |
| `AiGuardService` (`app/Services/AiGuardService.php`) | **MODIFY / EXTEND** | Already enforces Bangla/English digit extraction, money checks, and claim validation. Evolve into the deterministic `ReplyValidator` (grounded prices/stock, no invented policies, no leaked internal instructions, language match, concise formatting). |
| `ZernioService` & `ZernioWebhookController` | **MODIFY / EXTEND** | Keep DB-encrypted credentials (`zernio.api_key_enc`, `zernio.webhook_secret_enc`) and v2 DM/comment send. Add `ZernioClient` (retries/402/429 backoff), multi-tenant profile provisioning, seller OAuth connect (no Ads scopes), `account.connected/disconnected`, `message.delivered/failed`, Comment-to-DM, quick replies, and `WindowGuard`. |
| `MetaWebhookController` & `MetaGraphService` | **MODIFY (SECURITY + COEXISTENCE)** | Fix CRITICAL cross-tenant signature spoofing (`:56-77`), enforce fail-closed signature in production, persist to `webhook_events`, keep free Meta comment path and cross-transport dedupe (`d28927c`). |
| `AiTalkerService` (`app/Services/AiTalkerService.php`) | **MODIFY -> WRAP/REPLACE INTERNALS** | Keep reading encrypted DB keys from `platform_settings` (`ai_integration`) and logging to `ai_usage_logs`. Extract provider-agnostic `LLMClient` interface (`GeminiClient`, `AnthropicClient`) supporting structured JSON output, tool-calling, prompt caching, vision, and STT. Keep legacy `phrase()` callable only for shops on `legacy` flag during rollout. |
| `RuleBrainService` (`app/Services/RuleBrainService.php`, 6,364 lines) & `AiClassifierService` | **REPLACE FOR `ai_first` SHOPS (FEATURE-FLAGGED)** | Do NOT keep patching a 6,364-line rule engine. Keep intact behind per-seller flag `ai_pipeline_mode = legacy` for safe rollback; build the new modular AI-first pipeline under `app/Services/Ai/` (`MessagePipeline`, `UnderstandingService`, `ContextBuilder`, `KnowledgeRetriever`, `ToolRegistry`, `ReplyGenerator`, `ReplyValidator`, `SummaryUpdater`, `HandoffService`, `FallbackResponder`) for `shadow` and `ai_first` modes. |
| `knowledge_entries` & `ai_rules` | **REUSE + MIGRATE DATA** | Keep tables intact for legacy/backwards compatibility; add a backfill command syncing `knowledge_entries` and seller rules into `knowledge_chunks` + structured `policies` for hybrid retrieval. |
| `Inbox.jsx`, `Comments.jsx`, `AiActivity.jsx`, `Settings/Index.jsx`, `PlatformAiIntegration.jsx`, `ZernioSettingsCard.jsx` | **MODIFY MINIMALLY (ZERO REDESIGN)** | Preserve 100% of layout, colors, spacing, typography, and order tables. Only add approved, existing-style controls (seller Zernio Connect button, AI-run trace drawer, summary view/edit, handoff badges, wiring `/note`, `/assign`, `/block`, `AiActivity` edit/reject/stock-0 guard). |

---

## 5. Technical Debt & Security Findings

| Severity | Finding | Exact Location | Required Fix |
|---|---|---|---|
| **CRITICAL** | **Cross-Tenant Meta Webhook Signature Spoofing:** `shopAppSecrets()` gathers secrets across ALL `entry[]` items; matching ANY one secret processes ALL `entry[]` items in the POST body. Shop A can sign with its own `app_secret` and spoof messages/echoes into Shop B. | `app/Http/Controllers/MetaWebhookController.php:56-77, 86-119, 133-159` | Verify signature against each entry's own secret (or map matched secret(s) and ONLY process `entry[]` items belonging to the matched app secret / global platform secret). |
| **HIGH** | **Fail-Open Webhook Signature Verification:** When no secret is saved, both Meta and Zernio webhooks log a warning and process unsigned requests anyway. | `MetaWebhookController.php:71-76`<br>`ZernioWebhookController.php:52-54` | Fail closed (HTTP 403) in production whenever secret is missing or signature fails; allow unsigned only in local/testing with explicit config. |
| **HIGH** | **Unauthenticated Cross-Tenant SMS DLR Webhook:** Zero auth/HMAC check; looks up `SmsLog` globally across all businesses. | `app/Http/Controllers/SmsWebhookController.php:23-62` | Add shared secret/token or IP allowlist + scope validation (out of AI core, flag for security hardening). |
| **HIGH** | **No Eloquent Global Tenant Scope:** All core messaging/commerce models rely solely on manual controller `where('business_id', $biz)`. | `app/Models/Conversation.php:11`, `ChatMessage.php:9`, `Product.php`, `Order.php`, `AiRule.php`, `KnowledgeEntry.php` | Add tenant-scoping guardrails/assertions in all new AI services & tools (every tool requires explicit `int $businessId` and asserts row ownership), plus cross-tenant automated tests. |
| **MEDIUM** | **Missing Rate Limiters on Webhooks & LLM Endpoints:** Zero `throttle` middleware on Meta/Zernio/Woo/courier webhooks and expensive seller/admin LLM routes (`aiTalker.test`, `aiTraining.test`, `aiTraining.learn`, `activity.correct`, `comments.aiDraft`, `aiIntegration.testMessage`). | `routes/web.php:466-560, 710-738` | Add named rate limiters (`webhooks`, `ai-interactive`, `ai-admin`) in `AppServiceProvider`. |
| **MEDIUM** | **Hardcoded `Cache::store('file')->lock(...)`:** Breaks coordination if workers scale across >1 container/server. | `RuleBrainService.php:4747`, `MetaWebhookController.php:250`, `ZernioWebhookController.php:123` | Use default `Cache::lock(...)` (supports `database` or `redis` transparently). |
| **MEDIUM** | **Missing Meta Data Deletion & Deauthorize Endpoints:** Manual email/phone only in `PrivacyPolicy.jsx:213-214`. | `routes/web.php`, `PrivacyPolicy.jsx` | Add signed-request `POST /api/meta/data-deletion` + status lookup URL and `POST /api/meta/deauthorize`. |
| **MEDIUM** | **Duplicate Stored-Only Platform AI Quota Form:** `/admin/settings/ai-limits` saves values never read by `AiTalkerService`. | `PlatformDynamicSettings.jsx:900-937`, `routes/web.php:554-559` | Clarify or unify with `PlatformAiIntegration` (`ai_seller_limits`) in Phase 5 after owner confirmation. |
| **LOW** | **N+1 Queries, UTC vs `Asia/Dhaka` Drift, View-As Audit Attribution, In-Memory Proposal Dedupe:** | `CommentsController.php:49,53`; `SettingsController.php:1530`; `MessagesController.php:788-791`; `SettingsService.php:159`; `RuleBrainService.php:6179-6182` | Eager-load relations, standardize `Asia/Dhaka` boundaries, use `ShopContext::id()` in `setLogged()`, index `pattern_key`. |

---

## 6. Risks of Changing Each Area

1. **Order Creation & Points Integrity (High Risk):**
   - AI-assisted order creation MUST reuse the exact existing server-side order creation service (server price calculation, live stock check, atomic reservation, 1-point non-refundable deduction, zero-points hold). Never duplicate pricing or order-insert SQL in AI tools.
2. **Zernio + Direct Meta Coexistence (High Risk):**
   - Removing or breaking commit `d28927c`'s "One Page, One DM Door" dedupe would immediately cause double replies and double negotiation steps. Both transports must feed a unified `webhook_events` dedupe key before invoking the AI pipeline.
3. **cPanel Queue Throughput & 5-Second Webhook SLA (Medium-High Risk):**
   - Zernio requires HTTP `2xx` within `5s`; Meta retries on timeout. Because production/simulation runs on cPanel with `database` queue drained every 1 minute by cron (`queue:work --stop-when-empty --max-time=50`), webhook handlers must **immediately persist `webhook_events` + `chat_messages` and dispatch jobs**, and we should evaluate whether a fast inline-after-response or shorter worker cadence is needed so customers don't wait up to 59 seconds for a reply on cPanel.
4. **UI Design Regression (High Risk — Owner Hard Rule):**
   - Any stray Tailwind class, layout restructure, or order-table edit violates the owner's hard constraint. Every frontend touch must be scoped strictly to approved additive controls using existing CSS classes and visually verified via screenshots before and after.
5. **LLM Cost & Latency Spikes (Medium Risk):**
   - Moving from template phrasing to full AI-first understanding + generation increases token usage per turn. Mitigated via tiered models (fast/cheap model for understanding + summarization, stronger model only for complex turns), strict prompt budgets, per-seller usage meters, and graceful fallback levels.

---

## 7. Zero-Downtime Additive Migration & Rollback Plan

1. **Additive-Only Schema Changes:**
   - All new tables (`webhook_events`, `ai_runs`, `conversation_summaries`, `handoffs`, `knowledge_chunks`, `policies`, `context_sources`, `seller_settings`, `usage_meter`, `prompt_versions`, `eval_cases`) are created via new migrations.
   - All columns added to existing tables (`conversations`, `chat_messages`, `orders`, `products`, `channel_connections`) are **nullable** with safe defaults. Zero destructive drops or column renames until the new pipeline is proven in production.
2. **Per-Seller Pipeline Feature Flag (`seller_settings.ai_pipeline_mode`):**
   - `legacy` (default for all existing shops on day 1): 100% existing `RuleBrainService` path — zero behaviour change on deploy.
   - `shadow`: Legacy sends the reply while the new AI-first pipeline runs asynchronously, records full traces in `ai_runs`, and never sends to the customer — enables side-by-side quality, latency, and cost comparison on real traffic.
   - `ai_first`: New AI-first pipeline owns the turn; deterministic `FallbackResponder` guarantees zero silence even if an LLM call fails.
3. **Idempotent Backfill Commands (Non-Blocking):**
   - `php artisan ai:backfill-knowledge` — chunks existing `knowledge_entries`, `products`, and `ai.{biz}.training` rules into `knowledge_chunks` and `policies`.
   - `php artisan ai:backfill-summaries` — builds initial `conversation_summaries` for active threads (last 30 days).
4. **Instant Rollback:**
   - Flipping `seller_settings.ai_pipeline_mode = 'legacy'` (per seller or globally via platform switch) immediately reverts message handling to `RuleBrainService` in `<1s` with zero migration rollback or data loss. All existing `conversations`, `chat_messages`, `orders`, and `channel_connections` remain 100% compatible.
