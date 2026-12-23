# TikTok DM & Comments (via Zernio) — Target Architecture & Data Model

**Date:** 2026-12-23  
**Repo / Branch:** `sufuan/skaleupbd` / `ui-redesign`

---

## 1. Architecture Adapted to Existing Codebase

1. **One Shared Zernio Transport (`ZernioClient` + Platform Adapter):**
   - Reuse `App\Services\Zernio\ZernioClient` and `App\Jobs\Ai\SendZernioMessageJob` — do **not** create a duplicate HTTP client or a separate sender stack.
   - Add a lightweight platform adapter method on `ZernioClient`:
     - `facebook` (Messenger): continues calling `POST https://api.zernio.com/v2/messages` (byte-for-byte unchanged).
     - `tiktok`: calls `POST https://zernio.com/api/v1/inbox/conversations/{conversationId}/messages` with `{ accountId, message }` (text only) OR `{ accountId, attachmentUrl, attachmentType: "image" }` (single image only — enforced before calling HTTP so text+image never triggers `400 PLATFORM_LIMITATION`).
   - Same `Idempotency-Key` reused across 429 retries (`Retry-After`), 402 `billing_blocked` circuit breaker shared across both platforms.

2. **Unified Inbound Webhook (`ZernioWebhookController` + `ZernioWebhookProcessor`):**
   - Route `/api/webhooks/zernio` unchanged (HMAC-SHA256 fail-closed + `WebhookEventStore` dedupe + `ProcessZernioWebhookJob`).
   - Extend `ZernioWebhookProcessor::channel()` to recognize `'tiktok'`.
   - Extend `ZernioWebhookProcessor` event switch to handle `message.sent`, `message.read`, `comment.updated`, and `comment.deleted` alongside `message.received`, `comment.received`, `message.delivered`, `message.failed`, and `account.*`.
   - Unknown/unmapped accounts ignored and logged cleanly; strict `business_id` isolation.

3. **TikTok Send Guard (`WindowGuard` + `TikTokSendLedger`):**
   - Extend `WindowGuard` (or delegate to `TikTokWindowGuard` when `$conversation->channel === 'tiktok'`) so **every** outbound path (AI, human Inbox reply, system holding line) checks:
     1. `billing_blocked` (from `ZernioClient`) -> block `billing_blocked`.
     2. Connection checks: `tiktok_connection_type === 'developer_app'` -> block `wrong_connection_type`; `tiktok_access_level === 'standard'` -> block `no_advanced_access`.
     3. Customer-first check: must have at least one `direction = 'in'` message on the conversation -> else block `no_customer_message`.
     4. 48-hour window: `now < last_inbound_at + 48h` -> else block `window_expired`.
     5. 10-message outbound cap since `last_inbound_at`:
        - AI sends (`!$isHumanReply`): allowed only when outbound count since `last_inbound_at` is `< 8` (reserves last 2 of 10 for human replies / holding lines).
        - Human sends (`$isHumanReply`): allowed when outbound count since `last_inbound_at` is `< 10`.
        - Exceeded -> block `send_cap_reached`.
   - Simulation safety: in `APP_ENV=simulation`, real TikTok sends are allowed ONLY when the conversation's TikTok `external_id` is in `config('services.zernio.tiktok_simulation_allowlist')`. Local never sends real HTTP calls.

4. **AI Behavior on TikTok:**
   - Reuses the exact shared AI pipeline (`RunAiPipelineJob`, `ReplyGenerator`, `ReplyValidator`, `OrderService`).
   - TikTok formatting rules: single short plain-text reply (no markdown, max 1 emoji, well under 6,000 chars), never text+image together, answer price + stock + next question in the first reply to conserve the 8-AI budget.
   - When blocked by guard: do NOT call Zernio, mark conversation needs-human (`"মানুষের সাহায্য দরকার"`), create handoff with reason code, alert seller, save draft.

5. **Comments & Moderation (Step 6):**
   - Reuse `comments` & `comment_replies` tables and existing Comments UI.
   - Ingest `comment.received`, `comment.updated`, `comment.deleted`.
   - Optional AI public reply gated by `seller_settings.tiktok_comment_auto_reply` (default `false`); never includes price unless `tiktok_public_reply_allow_price` is `true` (default `false`); never takes an order in a comment.
   - Moderation actions (`hide`, `unhide`, `delete`, `pin`, `like`) are **seller-only buttons with confirmation** calling Zernio `/api/v1/inbox/comments/...` with `accountId`; AI NEVER invokes moderation actions.
   - Write comment-to-product link to `context_sources` so a subsequent DM `"dam?"` resolves the product.

6. **Billing Gate, Error Mapping & Privacy:**
   - Per-seller `tiktok_enabled` (default `false`), admin-enabled, counted in global `zernio.max_connected_accounts` (default `2`).
   - Admin Zernio status page displays graduated monthly cost estimate (`1-2: $0`, `3-10: $6`, `11-100: $3`, `101+: $1`).
   - Every Zernio/TikTok error maps to a machine-readable code (admin) + plain Bangla seller guidance with **zero mention of `"Zernio"`**.
   - Extend `ContactDataDeletionService` and `PurgeAiRetentionData` to cover TikTok contacts and comment authors (orders strictly retained).

---

## 2. Additive Guarded Data Model (No Migrations in Step 0)

All migrations in Step 3 will be additive, guarded (`Schema::hasTable` / `Schema::hasColumn`), and paired with `SchemaGuard` checks:
- **`channel_connections`** (additive columns):
  - `tiktok_access_level` (`string(32)`, nullable, default `null` -> `unknown|standard|advanced|verified`)
  - `tiktok_connection_type` (`string(32)`, nullable, default `null` -> `unknown|business_app|developer_app`)
  - `last_verified_at` (`timestamp`, nullable)
  - Note: platform stored in `meta['platform']` (`'facebook'` / `'tiktok'`) so one shop can hold both Messenger and TikTok Zernio rows without conflict.
- **`seller_settings`** (additive columns):
  - `tiktok_enabled` (`boolean`, default `false`)
  - `tiktok_comment_auto_reply` (`boolean`, default `false`)
  - `tiktok_public_reply_allow_price` (`boolean`, default `false`)
- **`conversations` & `chat_messages`**:
  - Reuse existing `conversations.channel` (`'tiktok'`), `external_id` (TikTok user ID), `state_data['zernio_conversation_id']`, `last_inbound_at`, and `chat_messages` (`direction`, `sender`, `created_at`, `delivery_status`, `external_id`).
  - Add `tiktok_send_log` (`business_id`, `conversation_id`, `chat_message_id` nullable, `direction`, `sent_at`, `anchor_inbound_at`, `source`, `zernio_message_id` nullable, `outcome`) in Step 3 so 48h/10-cap accounting is atomic and immune to message deletion or anonymization.
- **`comments`**:
  - Reuse existing `comments` table (`channel = 'tiktok'`, `external_id`, `post_ref`, `author_ref`, `author_name`, `hidden_by_ai`, `liked`), adding `pinned` (`boolean`, default `false`) and `deleted_externally_at` (`timestamp`, nullable) if missing.

---

## 3. Key Risks & Mitigations

| Risk | Severity | Mitigation |
|---|---|---|
| `@scalenowbd5` may lack TikTok Advanced Access (DM send returns `400 PLATFORM_LIMITATION`) | High | Step 2 live probe verifies before building full outbound; if blocked, stop DM steps and document exact TikTok Business Center steps; comments-only still works. |
| Connecting a 3rd Zernio account triggers paid billing ($6/mo) | High | Global cap stays `2`; all cap tests use `Http::fake`; live tests use ONLY existing Facebook + TikTok accounts. |
| Seller sees `"Zernio"` in HTML/props/errors | Medium | Step 1.3 removes all prop keys (`myChannels.zernio`, `zernioReconnect`, DOM IDs, error strings) + automated case-insensitive `"zernio"` scan test. |
| OB325-style product swap in multi-product order breakdown | High | Step 1.1 builds breakdowns deterministically in PHP from DB `order_items` and validates every item/number before sending. |
| Messenger or WhatsApp regression | High | Shared `ZernioClient` uses platform adapter; full Messenger + WhatsApp PHPUnit suites run on every commit. |
