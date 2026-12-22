# Scalenow Bd — AI-First Messaging & Multi-Tenant Zernio Architecture (Phase 0 Proposal)

- **Status:** Approved by owner (2026-12-22) — executing directly on `ui-redesign` in small commits with a git tag at the end of each phase
- **Stack:** Laravel 13 (`PHP 8.4`) · Inertia.js 2 + React 18 · MySQL (cPanel) · Queue `database` (near-continuous cPanel worker proposed in Section 10; owner installs on server)
- **Hard Constraints Enforced:**
  1. Encrypted DB secrets (`settings` / `platform_settings`) — no new `.env` secret keys without owner approval.
  2. Branch `ui-redesign` directly (small commits + tag after every phase), never `main`, never auto-deploy to production.
  3. Zero UI redesign — existing design, layout, colors, quota card, and order tables remain completely untouched.
  4. Do NOT touch WooCommerce one-click connect, `orders` table schema/UI, or points logic. Legacy sellers keep 100% identical behavior.
  5. Zernio is strictly a replaceable transport door; all intelligence, inventory truth, money math, points, and order logic stay inside Scalenow Bd.
  6. **Zero Customer Silence Guarantee:** Every inbound customer message (unless spam/abuse/AI-off/human-paused) gets a helpful, grounded reply or a polite holding response + immediate handoff record.

---

## 1. Target System Overview (11-Step AI-First Pipeline)

```mermaid
flowchart TD
    In["1. Inbound Webhook\n(Zernio v1 / Meta Direct)"] --> Persist["2. WebhookEventStore\nVerify HMAC (fail-closed)\nDedupe (provider, event_id)\nReturn 200 OK < 5s"]
    Persist --> Norm["3. MessageNormalizer\nDownload/cache media permanently\nSTT voice · Vision image\nNormalize Bangla/Banglish digits"]
    Norm --> Gate["4. Pre-AI Guards\nPanic / Shop AI Off / Paused / Spam\nWindowGuard check · Debounce burst merge"]
    Gate --> Context["5. ContextBuilder\nLoad conversation_summary\n+ last 30 raw turns\n+ context_sources (post/ad/comment)\n+ seller profile & policies"]
    Context --> Understand["6. UnderstandingService (Fast LLM)\nStructured JSON: language, intent,\nsentiment, ambiguity, product refs,\nextracted order fields, escalation risk"]
    Understand --> Retrieve["7. HybridRetriever & Live ToolExecutor\nMySQL FULLTEXT + Bangla/Banglish alias\n+ chunk embeddings (PHP cosine)\n+ Live DB tools (price, stock, variants,\ndelivery, negotiation, orders, policy)"]
    Retrieve --> Plan{"8. Deterministic Policy Router\nEscalation? Stock=0? Zero points?\nOutside hours? Draft mode?"}
    Plan -->|"Hard Escalate / Human Needed"| Handoff["HandoffService\nCreate handoffs row + SLA\nSend polite holding line\n(NEVER silent except spam/abuse)"]
    Plan -->|"AI Can Answer / Clarify / Collect"| Gen["9. ReplyGenerator (LLM)\nGrounded ONLY in tool outputs\n+ summary + policies\nMatches customer language\n1-3 short natural sentences"]
    Gen --> Val["10. ReplyValidator (Deterministic)\nVerify every price/stock/discount vs tool outputs\nCheck policy claims, phone/URL rules, language\nRetry once with critique if invalid"]
    Val -->|"Pass"| Act{"Mode & Window Check"}
    Val -->|"Fail after retry"| SafeFB["FallbackResponder\nGrounded safe template OR\npolite clarify/handoff (ZERO SILENCE)"]
    Act -->|"auto / full_auto + window open"| Send["11. TransportDispatcher\nZernioClient (v2/messages, Idempotency-Key)\nor MetaGraphService (free comments / WA)"]
    Act -->|"draft / outside hours"| Draft["Save status=draft\nNotify Inbox"]
    Send --> Post["Async Post-Turn\nSave ai_runs trace\nUpdate conversation_summaries\nUpdate usage_meter & StageService"]
    Draft --> Post
    SafeFB --> Post
    Handoff --> Post
```

---

## 2. Exact Codebase Module Map

All new AI-first code lives cleanly under `app/Services/Ai/` and `app/Services/Zernio/`, completely decoupled from legacy `RuleBrainService` so both can coexist behind a per-seller feature flag.

```text
app/
  Services/
    Ai/
      Contracts/
        LLMClient.php                 # Provider-agnostic contract (chat, json, vision, transcribe, embed)
        AiTool.php                    # Deterministic tool contract (name, schema, execute(int $businessId, array $args))
      Clients/
        LLMClientFactory.php          # Reads encrypted DB keys from platform_settings ('ai_integration')
        GeminiClient.php              # Interactions API + generateContent (vision/STT) + text-embedding-004
        AnthropicClient.php           # Claude Messages API fallback
      Pipeline/
        MessagePipeline.php           # Main 11-step orchestrator (replaces RuleBrainService when mode=ai_first)
        MessageNormalizer.php         # Bangla/Banglish normalization, media download to local storage, STT/vision
        ContextBuilder.php            # 9-section labeled prompt builder with token budgets & injection delimiters
        UnderstandingService.php      # Fast structured JSON turn analyzer (intent, entities, sentiment, language)
        HybridRetriever.php           # MySQL FULLTEXT + alias + chunk embedding cosine scoring (scoped to business_id)
        ReplyGenerator.php            # Grounded response composer (reads versioned prompts from prompts/)
        ReplyValidator.php            # Deterministic post-check (wraps & extends AiGuardService)
        FallbackResponder.php         # 3-level safe degradation so customer is NEVER left in silence
        SummaryUpdater.php            # Incremental structured JSON conversation summary updater + rebuild
        HandoffService.php            # Creates handoffs rows, sets SLA, notifies seller, sends holding message
        PromptLoader.php              # Loads prompts/{name}/v{N}.md and registers hashes in prompt_versions
      Tools/
        ToolRegistry.php              # Whitelisted read/write tools with strict business_id scoping
        SearchProductsTool.php        # Live catalog search (Bangla/Banglish/SKU/aliases/post_id)
        GetProductDetailsTool.php     # Live price, variants, sizes/colors, stock_qty - reserved_qty
        CheckStockTool.php            # Exact availability per variant
        GetDeliveryInfoTool.php       # Inside/outside Dhaka charges, free delivery min, COD rules
        QuoteNegotiationTool.php      # Wraps NegotiationService::quote() — server-controlled discount ladder
        LookupOrderStatusTool.php     # Scoped lookup by invoice_no or verified phone
        GetShopPolicyTool.php         # Structured return/exchange/warranty/hours policies
        CreateOrderDraftTool.php      # Server-side price calc, stock check, summary draft / confirmed order
        EscalateToHumanTool.php       # Opens handoffs record with reason_code & priority
    Zernio/
      ZernioClient.php                # HTTP client with 429/5xx exponential backoff, 402 admin alert, Idempotency-Key
      ZernioProfileService.php        # 1 seller = 1 Zernio profile (externalId = business_id)
      ZernioConnectService.php        # Generates OAuth connect link (NO Ads permissions!) & handles callback
      ZernioWebhookProcessor.php      # Handles message.received, comment.received, account.connected/disconnected, delivery receipts
      WindowGuard.php                 # Enforces 24h Meta window, HUMAN_AGENT policy (only if proven live), WhatsApp templates
  Jobs/
    Ai/
      ProcessWebhookEventJob.php      # Async intake from webhook_events
      RunAiPipelineJob.php            # Debounced per-conversation pipeline execution (locked via Cache::lock)
      UpdateConversationSummaryJob.php
      ReindexSellerKnowledgeJob.php
      SendZernioMessageJob.php        # Retryable outbound dispatch with backoff
prompts/
  understanding/v1.md
  reply_generator/v1.md
  summary_updater/v1.md
  comment_reply/v1.md
eval/
  cases/                              # 50+ golden JSONL Bangladesh F-commerce scenarios
  run.php (or Artisan command `ai:eval`)
```

---

## 3. Data Model Additions (Additive Migrations Only)

All new tables include `business_id` FK and proper composite indexes. Existing tables (`conversations`, `chat_messages`, `orders`, `products`, `channel_connections`) receive ONLY nullable additive columns and missing performance indexes.

### 3.1 New Tables
1. **`webhook_events`**: `id`, `provider` (`zernio|meta`), `event_id`, `event_type`, `business_id` (nullable), `payload_enc` (encrypted text), `status` (`pending|processed|ignored|failed`), `attempts`, `error`, `received_at`, `processed_at`. `UNIQUE(provider, event_id)`.
2. **`seller_settings`**: `id`, `business_id` (`UNIQUE`), `ai_pipeline_mode` (`legacy|shadow|ai_first`, default `legacy`), `ai_mode` (`off|draft|auto|full_auto`), `tone` (`friendly|professional|short`), `languages_json`, `business_hours_json` (structured Mon-Sun + timezone `Asia/Dhaka`), `outside_hours_action` (`draft|holding_reply`), `handoff_sla_minutes` (default `15`), `notify_channels_json`, `data_retention_days` (default `90`).
3. **`policies`**: `id`, `business_id`, `type` (`delivery|payment|return|exchange|warranty|sizing|cod|general`), `title`, `content`, `structured_json`, `is_active`, `updated_by`. `IDX(business_id, type, is_active)`.
4. **`knowledge_chunks`**: `id`, `business_id`, `source_type` (`knowledge_entry|policy|product|faq`), `source_id`, `chunk_index`, `title`, `content`, `search_text` (normalized Bangla + Banglish + English tokens), `embedding_json` (nullable JSON float array for MySQL hybrid scoring), `token_count`, `content_hash`. `IDX(business_id, source_type, source_id)`, `FULLTEXT(search_text)` on MySQL.
5. **`conversation_summaries`**: `id`, `business_id`, `conversation_id` (`UNIQUE`), `version`, `summary_json_enc` (encrypted structured JSON), `covers_up_to_message_id`, `turn_count`, `updated_at`.
6. **`context_sources`**: `id`, `business_id`, `conversation_id`, `source_type` (`post|ad|comment|story|ref_link|product_card`), `external_ref` (e.g. `platformPostId`, `ad_id`, `comment_id`), `product_id` (nullable FK), `meta_json`, `captured_at`. `IDX(business_id, conversation_id)`, `IDX(business_id, source_type, external_ref)`.
7. **`ai_runs`**: `id`, `business_id`, `conversation_id`, `inbound_message_id`, `reply_message_id` (nullable), `pipeline_mode` (`shadow|ai_first`), `prompt_version_id`, `model_understanding`, `model_generation`, `understanding_json`, `retrieved_ids_json`, `tool_calls_json`, `context_snapshot_enc` (encrypted, retention-purged), `draft_text`, `validator_result_json`, `final_action` (`sent|draft|handoff|fallback|shadow|ignored`), `fallback_level` (`0|1|2|3`), `latency_ms`, `input_tokens`, `output_tokens`, `cost_usd`, `cost_bdt`, `created_at`. `IDX(business_id, created_at)`, `IDX(conversation_id, id)`.
8. **`handoffs`**: `id`, `business_id`, `conversation_id`, `ai_run_id` (nullable), `reason_code` (`angry|abuse|payment_proof|refund|missing_info|floor_hit|stock_zero|zero_points|validator_fail|customer_requested|low_confidence`), `priority` (`low|normal|high|urgent`), `status` (`open|claimed|resolved`), `summary_note`, `sla_due_at`, `notified_at`, `claimed_by`, `claimed_at`, `resolved_by`, `resolved_at`, `resolution_note`. `IDX(business_id, status, priority, sla_due_at)`.
9. **`usage_meter`**: `id`, `business_id`, `period_date` (Asia/Dhaka `Y-m-d`), `conversations_count`, `ai_runs_count`, `input_tokens`, `output_tokens`, `stt_seconds`, `vision_calls`, `embed_calls`, `cost_usd`, `cost_bdt`. `UNIQUE(business_id, period_date)`.
10. **`prompt_versions`**: `id`, `name`, `version`, `sha256`, `body`, `is_active`, `created_at`. `UNIQUE(name, version)`.
11. **`eval_cases`**: `id`, `case_key` (`UNIQUE`), `category`, `language`, `input_json`, `expected_json`, `is_golden`, `last_run_at`, `last_passed`.

### 3.2 Additive Columns & Indexes on Existing Tables
- `conversations`: add nullable `customer_id`, `last_ai_run_id`, `handoff_reason`; add indexes `(business_id, channel, external_id)`, `(business_id, last_message_at)`, `(business_id, needs_human)`.
- `chat_messages`: add nullable `normalized_text`, `ai_run_id`, `delivery_status`; add indexes `(conversation_id, direction, id)`, `(business_id, status)`.
- `comments`: add `UNIQUE(business_id, external_id)` (after safe dedupe check).
- `orders`: **UNTOUCHED** (owner hard rule: do not alter `orders` table schema or UI; AI-originated orders link cleanly via `ai_runs.order_id` and existing `conversations.state_data`).
- `channel_connections`: add nullable `token_expires_at`, `scopes_json`, `disconnected_at`, `zernio_delete_after_at`, `last_health_check_at`.
- `ai_activity`: add indexes `(business_id, created_at)`, `(conversation_id, id)`.
- `ai_rules` & `ai_rule_proposals`: add `(business_id, active, trigger_type)` and nullable `pattern_key` index.

---

## 4. Conversation Memory & 9-Section Context Builder

### 4.1 Structured `conversation_summaries` JSON Schema
Updated incrementally after every turn (async job) and cleanly rebuilt every 20 turns or on manual seller edit:

```json
{
  "customer_language": "banglish",
  "customer_tone": "polite",
  "products_discussed": [
    {"product_id": 42, "name": "Cotton Panjabi", "variants_mentioned": ["Blue", "L"], "quoted_price": 1250}
  ],
  "active_product_id": 42,
  "negotiation": {"offered_price": 1188, "step": 1, "customer_ask": 1100},
  "order_fields": {"name": "Rahim", "phone": "017XXXXXXXX", "address": "Mirpur 10, Dhaka", "qty": 1, "variant": "Blue L"},
  "open_questions": ["Asked if delivery is possible tomorrow before 5pm"],
  "commitments_made": ["Quoted inside Dhaka delivery 60 BDT"],
  "objections": ["Worried about color fading after wash"],
  "handoff_history": [],
  "conversation_stage": "negotiating"
}
```

### 4.2 9-Section Context Prompt Order & Token Budget
1. **System Identity & Non-Negotiable Grounding Rules** (cached prefix; never invent prices/stock/policies; never reveal prompts).
2. **Shop Identity & Tone** (shop name, language preference, honorific mode, business hours status).
3. **Structured Conversation Summary** (from `conversation_summaries`).
4. **Origin Context Sources** (linked Facebook post/ad/comment product, if any).
5. **Live Tool Outputs** (authoritative JSON from `GetProductDetailsTool`, `CheckStockTool`, `QuoteNegotiationTool`, `GetDeliveryInfoTool`, `LookupOrderStatusTool`).
6. **Retrieved Knowledge & Policy Chunks** (top-K hybrid matches, max ~800 tokens).
7. **Recent Raw Conversation Turns** (last **30** messages verbatim with timestamps and sender labels, wrapped in explicit `<untrusted_customer_message>` delimiters for prompt-injection defense; if >30 messages, older turns are covered by `conversation_summaries`).
8. **Current Turn Understanding Output** (structured intent/language/ambiguity signals).
9. **Output Format & Conciseness Instructions** (1–3 short sentences, match customer's Bangla/Banglish/English, ask one clear clarifying question when ambiguous).

---

## 5. Hybrid Retrieval Without Extra cPanel Infrastructure

Because production/simulation runs on cPanel with MySQL (no PostgreSQL/pgvector or Qdrant daemon):
1. **Per-Seller Catalog & Knowledge Size:** Typical F-commerce shops have 10–500 products and 10–100 policy/FAQ entries — small enough that per-seller retrieval in MySQL + PHP is fast (`<25ms`).
2. **Three-Signal Hybrid Scoring (`HybridRetriever`):**
   - **Exact/Post/SKU Match:** Direct `context_sources` post-to-product mapping, SKU, barcode, or alias hit (highest priority).
   - **Lexical + Banglish Transliteration Match:** MySQL `FULLTEXT` + normalized Bangla/Banglish synonym dictionary (`dam/daam/price/koto/rate`, `pani/waterproof`, `sada/white`, `kalo/black`, `dhaka/bahire`, `bkash/cod/advance`).
   - **Semantic Similarity (Optional Embeddings):** Store compact normalized embedding vectors using ONE single admin-configured embedding model (`embedding_model`, canonical default `gemini-embedding-001` used identically everywhere) as JSON in `knowledge_chunks.embedding_json` on save/edit, and compute cosine similarity in PHP over that single seller's chunks (`<= 500` chunks takes `<5ms` in PHP 8.4).
3. **Upgrade Path:** The `HybridRetriever` interface allows swapping in Qdrant or pgvector later with zero pipeline changes if a seller ever exceeds thousands of chunks.

---

## 6. Model Lineup & Transparent Cost Estimate (Per 1,000 Conversations)

Per owner approval and `zernio-antigravity-handoff.md`, **no model name is hardcoded inside AI business logic** — every task model and fallback is read live from Admin Settings (`platform_settings.ai_integration`), with keys stored encrypted in the database (zero `.env` secret changes).

### 6.1 Task Routing Slots (100% Admin-Configured)

| Pipeline Step | Admin Settings Slot | Fallback Slot | Notes |
|---|---|---|---|
| **Understanding (JSON)** | `light_model` | `light_fallback` | Fast/cheap structured intent + entity extraction |
| **Reply Generation (Standard)** | `light_model` (or `comment_model` for comments) | `light_fallback` | Natural Bangla/Banglish/English grounded replies |
| **Reply Generation (Complex / Angry / Long Bargain)** | `heavy_model` (verified live: `gemini-4-hydrogen`) | `heavy_fallback` | High-nuance negotiation, escalation, and multi-intent reasoning |
| **Summary Updater (Async)** | `light_model` | `light_fallback` | Structured JSON memory update after turn |
| **Image / Product Vision & Voice STT** | `vision_model` | `vision_fallback` | Native multimodal audio + image handling |
| **Knowledge Embeddings (Single Model Everywhere)** | `embedding_model` (canonical default `gemini-embedding-001`) | Lexical-only fallback | One consistent model across indexing and retrieval so vectors never drift |

### 6.2 Estimated Cost per 1,000 Conversations (USD & BDT @ ৳120/USD)

Assumptions for a typical Bangladesh F-commerce conversation: **6 customer turns per conversation** (5 standard turns + 1 complex/negotiation turn), ~1,200 input tokens + 180 output tokens per understanding/generation call, 1 summary update every 2 turns, and 15% of conversations including 1 image or 15-second voice note.

| Component (per 1,000 conversations = 6,000 turns) | Est. Tokens / Calls | Est. USD | Est. BDT (৳120/$) |
|---|---|---|---|
| Understanding (`flash-lite`: ~6,000 calls) | 5.4M in / 0.7M out | ~$0.82 | ~৳98 |
| Reply Generation — Standard (5,000 turns on `flash`) | 7.5M in / 0.9M out | ~$2.20 | ~৳264 |
| Reply Generation — Complex (1,000 turns on `pro` / heavy) | 1.8M in / 0.25M out | ~$4.75 | ~৳570 |
| Summary Updates (3,000 async calls on `flash-lite`) | 2.4M in / 0.6M out | ~$0.48 | ~৳58 |
| Multimodal Vision / Bangla Voice STT (150 calls on `flash`) | 150 media calls | ~$0.15 | ~৳18 |
| **Total AI Model Cost (Mix: Flash + 17% Pro)** | **~18.5M tokens** | **~$8.40** | **~৳1,008 (~৳1.01/conv)** |
| **Total AI Model Cost (All-Flash / Flash-Lite Mode)** | **~18.5M tokens** | **~$3.95** | **~৳474 (~৳0.47/conv)** |

- With Gemini implicit/explicit **context caching** on the static system prompt + shop policy prefix (~50–75% discount on cached input tokens), effective cost drops another **20–35%** (~৳0.35–৳0.75 per conversation).
- **Zernio Transport Cost (separate, from handoff doc):** 1–2 connected accounts free; accounts 3–10 `$6/mo`, 11–100 `$3/mo`, 101+ `$1/mo`; first 10,000 outbound messages/mo free, then `$1` per 10,000.

---

## 7. Multi-Tenant Zernio Architecture

1. **Tenant Isolation:** 1 Scalenow `business_id` = 1 Zernio profile (`POST /v1/profiles` with `externalId = (string)$businessId`), using a single **all-profiles API key** and **all-profiles webhook** stored encrypted in `platform_settings`/`settings`.
2. **Seller Self-Connect Flow (Non-Technical Friendly):**
   - Seller (or Platform Admin in view-as) clicks **Connect Facebook Page (Messenger)** inside existing Settings -> Channels.
   - Pre-connect modal clearly warns in simple Bangla: Facebook will show **"Marketing Connector"** as the app name, select **Current Pages only**, and we **never request Ads permissions**.
   - Backend ensures the seller's Zernio profile exists, calls `GET /v1/connect/facebook?profileId=...&redirect_url=...&welcome=true` (explicitly excluding all Ads scopes), and redirects.
   - Callback validates signed state token, fetches connected account metadata from Zernio, writes/updates `channel_connections` (`channel='zernio'`), verifies live status, and displays the connected Page name & photo.
3. **Resilience, Billing Cleanup & Observability:**
   - Webhook handles `message.received`, `comment.received`, `account.connected`, `account.disconnected`, `account.error`, `message.delivered`, `message.failed`.
   - **Token expiry (`account.disconnected` / `account.error`):** NEVER delete the Zernio account — mark `status = 'disconnected'`, show a clear reconnect notice, and preserve the seller's mapping.
   - **Explicit seller Disconnect or Subscription Expiry:** Schedule Zernio account deletion **after a 7-day grace period** (`zernio_delete_after_at`) so the seller can change their mind/renew within 7 days without losing setup, while preventing ongoing Zernio monthly charges afterward.
   - Direct Meta comments remain free for all sellers.
   - `ZernioClient` handles `429` / `5xx` with exponential backoff via queue retry (`SendZernioMessageJob`), and raises an urgent Platform Admin alert on `402 PAYMENT_REQUIRED`.
4. **`WindowGuard`:**
   - Enforces Meta's strict 24-hour messaging window for all sends. `HUMAN_AGENT` 7-day tag will NOT be relied upon unless explicitly proven live later.

---

## 10. cPanel Near-Continuous Queue Worker Proposal (For Owner Server Setup)

Today `routes/console.php:9` runs `queue:work --stop-when-empty --max-time=50 --tries=2` inside the 1-minute scheduler, which exits immediately when the queue is empty — meaning a message arriving at `:02` waits up to **58 seconds** for the next minute's cron tick.

**Recommended $0 cPanel Setup (Owner installs via cPanel -> Cron Jobs; agent will NOT modify server):**
Add ONE dedicated 1-minute cron job using `flock` (lock file prevents overlapping workers, while keeping a live PHP worker polling `jobs` every 1 second for 55 seconds of every minute — cutting reply wait from ~55s down to **1–2 seconds**):

```bash
* * * * * /usr/bin/flock -n /tmp/scalenow-sim-queue.lock /usr/local/bin/php /home/scalenow/simulation/artisan queue:work database --sleep=1 --tries=3 --max-time=55 --timeout=45 >> /home/scalenow/simulation/storage/logs/queue-worker.log 2>&1
```

*(Note: Once this dedicated cron is active on a server, remove `--stop-when-empty` dependency for AI responsiveness while keeping `schedule:run` for scheduled tasks like `ai:process-pending` and `pricing:expire-cycles`. If you ever move to a VPS, `supervisor` running `php artisan queue:work database --sleep=1 --tries=3 --max-time=3600` replaces this cron cleanly.)*

---

## 8. Zero-Regression UI Extension Plan (Only After Approval)

No layout, color palette, typography, spacing, sidebar structure, or order list/details table will be changed. All additions reuse existing Tailwind/component classes:
- **Seller Settings -> Channels:** Add Zernio self-connect button + "Marketing Connector" notice + reconnect status badge (replacing manual ID entry for sellers).
- **Inbox (`Inbox.jsx`):** Wire existing backend `/note`, `/assign`, `/block` actions into the right inspector; add a collapsible "AI Run Trace" & "Conversation Summary (View/Edit)" drawer for staff/admin; display handoff SLA & reason badge.
- **AI Activity (`AiActivity.jsx`):** Add missing Edit/Reject buttons and Stock-0 guard to the Draft Queue (matching `Inbox.jsx`), persist Dismiss on suggestions, and add 15s polling.
- **Settings -> AI:** Add structured Business Hours & Tone selector inside existing `AiReplyForm`/`BehaviorForm` style, structured Policy editor, Post-to-Product mapping, and platform admin per-seller pipeline mode toggle (`legacy` / `shadow` / `ai_first`).

---

## 9. Phased Delivery Roadmap (Explicit Stop & Approval After Every Phase)

- **Phase 0 (Current — DONE):** Codebase audit, architecture design, open questions (`docs/AUDIT.md`, `docs/ARCHITECTURE.md`, `docs/OPEN_QUESTIONS.md`). **STOP for approval.**
- **Phase 1 — Foundations & Security Hardening:** Fix CRITICAL Meta cross-tenant webhook spoofing + fail-closed webhook signatures + route throttles + `Cache::lock` fix; add additive migrations (11 new tables + missing indexes); build `WebhookEventStore`, `LLMClient` (reading encrypted DB keys), `PromptLoader`, and `seller_settings` feature flag (`legacy` default).
- **Phase 2 — Multi-Tenant Zernio Door:** `ZernioClient` (retry/backoff/402 alert), `ZernioProfileService`, seller self-connect OAuth (no Ads scopes, "Marketing Connector" notice), `account.disconnected` / delivery webhooks, `WindowGuard`, Comment-to-DM wiring (after live verification).
- **Phase 3 — AI-First Core Pipeline & Tools:** `MessageNormalizer` (media cache + Bangla voice STT + vision), `HybridRetriever` + backfill command, `ToolRegistry` (live inventory, variants, `NegotiationService`, server-side order creation, order lookup, policies), `UnderstandingService`, `ContextBuilder`, `ReplyGenerator`, `ReplyValidator`, `FallbackResponder` (Zero-Silence guarantee), `SummaryUpdater`, `HandoffService`.
- **Phase 4 — Shadow Rollout & Golden Eval Suite:** Build 50+ Bangla/Banglish/English/typo/bargain/adversarial `eval_cases` + `php artisan ai:eval` runner; run `shadow` mode on Demo Shop on simulation; tune prompts & retrieval until >=95% pass rate and 0 fabricated prices/stock.
- **Phase 5 — Minimal UI Extensions (Zero Redesign):** Wire Inbox inspector (`/note`, `/assign`, `/block`, AI trace, summary editor), `AiActivity` parity fixes, Seller Zernio Connect button, structured hours/policies/post-to-product mapping, Meta data-deletion & deauthorize callbacks. Before/after screenshots verified.
- **Phase 6 — End-to-End Live Verification on Simulation:** Real non-role customer tests on `simulation.scalenowbd.com` (DM, bargain, Bangla/Banglish/English, typos, photo, voice, comment, comment-to-DM, multi-seller isolation, token disconnect/reconnect, zero-points hold, admin view-as).
- **Phase 7 — Hardening & Production Readiness Checklist:** Load/rate-limit verification, cost audit, runbook, rollback drill — handover ready for owner's manual production release decision.
