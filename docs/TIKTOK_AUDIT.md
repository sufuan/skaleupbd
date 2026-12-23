# TikTok DM & Comments (via Zernio) — Step 0 Codebase Audit

**Date:** 2026-12-23  
**Repo / Branch / HEAD:** `sufuan/skaleupbd` / `ui-redesign` / `39fd3c4`  
**Mode:** Read-only audit (zero feature code or migrations written in Step 0).

---

## 1. Current State Verification Table

| Item | Status | File & Line | Notes |
|---|---|---|---|
| Zernio HTTP client | **exists** | `app/Services/Zernio/ZernioClient.php:24-351` | Central client with `V1_BASE = https://zernio.com/api/v1`, `V2_BASE = https://api.zernio.com/v2`, timeouts (15s), `Idempotency-Key`, 429 (`Retry-After`) & 5xx exponential backoff, 402 `billing_blocked` circuit breaker + admin alert. |
| Zernio profile service | **exists** | `app/Services/Zernio/ZernioProfileService.php` | 1 shop = 1 Zernio profile (`externalId = business_id`), ownership assertions. |
| Zernio connect service | **partial** | `app/Services/Zernio/ZernioConnectService.php:31-574` | Built for Facebook Messenger (`/connect/facebook`, `scopes=messaging`). No TikTok connect flow yet (`/connect/tiktok`). |
| Zernio webhook controller | **exists** | `app/Http/Controllers/ZernioWebhookController.php:23-70` | Verifies `X-Zernio-Signature` (HMAC-SHA256, fail-closed when secret saved or in prod), dedupes via `WebhookEventStore` on `(zernio, event_id)`, dispatches `ProcessZernioWebhookJob`, returns 200 OK within 5s. |
| Zernio webhook processor | **partial** | `app/Services/Zernio/ZernioWebhookProcessor.php:36-644` | Handles `message.received`, `referral.received`, `comment.received`, `account.connected/disconnected/error/restricted/permissions_changed`, `message.delivered`, `message.failed`. Does **NOT** yet handle `platform = tiktok` (`channel()` line 182 only allows `facebook/instagram/whatsapp`), `message.sent`, `message.read`, `comment.updated`, or `comment.deleted`. |
| `SendZernioMessageJob` & Zernio sender | **partial** | `app/Jobs/Ai/SendZernioMessageJob.php:24-151`, `app/Services/ZernioService.php:48-245` | Uses `POST https://api.zernio.com/v2/messages` via `ZernioClient::sendMessage()` for Messenger DMs. Needs platform adapter to support TikTok's `POST /api/v1/inbox/conversations/{conversationId}/messages` (text OR single image, never both). |
| `WindowGuard` | **partial** | `app/Services/Zernio/WindowGuard.php:15-72` | Enforces strict 24h window for Messenger/WhatsApp. Needs TikTok 48h window + 10-message outbound cap (8 AI + 2 human reserve) + customer-first check. |
| `channel_connections` | **partial** | `app/Models/ChannelConnection.php`, `database/migrations/*channel_connections*` | Stores Zernio rows with `channel='zernio'`, `external_id=accountId`, `parent_external_id=profileId`, `meta` JSON. Missing TikTok columns: `tiktok_access_level`, `tiktok_connection_type`, `last_verified_at` (and platform discriminator inside `meta` or column for multi-platform Zernio accounts per shop). |
| Billing gate (self-connect switch & global cap) | **partial** | `app/Services/Zernio/ZernioConnectService.php:55-96` | Global cap (`zernio.max_connected_accounts`, default 2) & Facebook `zernio_connect_enabled` exist. Needs per-seller `tiktok_enabled` switch and estimated monthly Zernio cost calculator in admin UI. |
| Disconnect rules (7-day grace; never delete on token expiry) | **exists** | `app/Services/Zernio/ZernioDisconnectService.php`, `app/Console/Commands/DeleteExpiredZernioAccounts.php` | Explicit seller disconnect or subscription end sets `zernio_delete_after_at = now()+7d`; unintentional account events never schedule deletion. |
| Shared AI pipeline & order service | **partial** | `app/Services/Ai/*`, `app/Services/OrderService.php` | Shared across Messenger & WhatsApp. Price, stock, 1-point-per-order, zero-points hold intact. Needs Step 1.1 deterministic order breakdown builder & OB325 challenge fix. |
| Inbox with platform badges & Comments page | **partial** | `resources/js/Pages/Messages/Inbox.jsx`, `app/Http/Controllers/MessagesController.php`, `app/Models/Comment.php` | Messenger & WhatsApp badges exist. TikTok badge, TikTok filter, and TikTok comment moderation buttons (hide/unhide/delete/pin/like) are missing. |
| Handoffs, AI-run trace, retention & deletion | **exists** | `app/Services/Ai/ContactDataDeletionService.php`, `app/Console/Commands/PurgeAiRetentionData.php`, `app/Models/AiRun.php` | Covers Messenger & WhatsApp; needs Step 3/6 extension for TikTok contacts & comment authors. |
| Simulate commands | **partial** | `app/Console/Commands/AiSimulateInbound.php` | Supports Messenger & WhatsApp; needs `--platform=tiktok` and comment simulation options (Step 3). |
| TikTok platform mapping / send ledger / moderation / connect UI / `/help/tiktok-setup` | **missing** | — | To be built in Steps 2–6. |
| Admin Zernio status endpoint (`/admin/settings/zernio/status`) | **partial** | `routes/web.php:661`, `app/Http/Controllers/ZernioSettingsController.php:24-36`, `app/Support/RouteRegistry.php:214` | Fixed in commit `2bde2c1` as a JSON endpoint (`200` for admin, `403` for seller). Needs Step 1.2 upgrade to include 24h errors, per-platform/per-seller breakdown, estimated monthly Zernio cost, webhook last received, and optional Inertia/admin view if opened in browser. |
| Seller-side Zernio leak cleanup | **partial** | See Section 2(e) below | Commit `2bde2c1` closed `/settings/zernio/status` for sellers and scrubbed error strings, **but** several Inertia prop keys & DOM IDs still contain the literal string `"zernio"` (e.g. `myChannels.zernio`, `zernioReconnect`, `seller-zernio-messenger-card`, `/settings/zernio/connect`). Must be completely cleaned in Step 1.3. |
| WhatsApp Message Templates panel | **exists** | `resources/js/Components/WhatsAppTemplatesPanel.jsx`, `resources/js/Pages/Settings/Index.jsx:881` | Built in `19a0c17` and deployed to simulation in `2bde2c1` (verified live: 2 templates synced from WABA `2724898441313799`: `hello_world` APPROVED, `order_update` PENDING). |

---

## 2. Deep-Dive Audit Items (a) through (h)

### (a) Existing Messenger Zernio Endpoint vs TikTok Endpoint
- **Messenger today:**
  - `SendZernioMessageJob::handle()` (`app/Jobs/Ai/SendZernioMessageJob.php:103`) calls `ZernioClient::sendMessage($body, $idempotencyKey)` which posts to **`POST https://api.zernio.com/v2/messages`** (`ZernioClient.php:101`) with `accountId`, `conversationId` (or `platformConversationId`), `message`, optional `messageTag`, and `Idempotency-Key` header.
  - Legacy Messenger fallback (`ZernioService.php:129-184`) also calls `POST https://api.zernio.com/v2/messages`.
- **TikTok via Zernio OpenAPI / Docs:**
  - TikTok replies use **`POST https://zernio.com/api/v1/inbox/conversations/{conversationId}/messages`** with JSON body `{ accountId, message }` (text only, up to 6,000 chars) OR `{ accountId, attachmentUrl, attachmentType: "image" }` (single JPG/PNG <= 3 MB; sending text + image together returns `400 PLATFORM_LIMITATION`), plus `Idempotency-Key` header.
  - Reading messages: `GET /api/v1/inbox/conversations/{conversationId}/messages`.
  - Mark read: `POST /api/v1/inbox/conversations/{conversationId}/read`.
  - Starting a conversation (`POST /api/v1/inbox/conversations`) is **not supported** on TikTok (`400 PLATFORM_NOT_SUPPORTED`).
- **Reconciliation for Step 4:** Wrap both Messenger (`v2/messages`) and TikTok (`v1/inbox/conversations/{id}/messages`) behind ONE `ZernioClient` + platform adapter inside `SendZernioMessageJob` so Messenger stays byte-for-byte untouched while TikTok uses its exact v1 inbox contract.

### (b) Zernio Webhook Events & Payload Fields
- **Currently handled in `ZernioWebhookProcessor.php:55-64`:**
  - `message.received`, `referral.received`, `comment.received`, `account.connected`, `account.disconnected`, `account.error`, `account.restricted`, `account.permissions_changed`, `message.delivered`, `message.failed`.
- **Available in Zernio Docs (for TikTok + unified inbox):**
  - Messages: `message.received`, `message.sent`, `message.edited`, `message.deleted`, `message.delivered`, `message.read`.
  - Comments: `comment.received`, `comment.updated` (edit/hide/unhide), `comment.deleted`.
  - Conversations: `conversation.started`.
  - Key payload fields on `message.received`: `event`, `id`, `account.accountId`, `account.platform`, `account.profileId`, `message.id`, `message.conversationId`, `message.direction`, `message.text`, `message.attachments[]`, `message.sender.{id,name,username,picture}`.
  - Key payload fields on `comment.*`: `event`, `id`, `account.{accountId,platform}`, `comment.{id,postId,platformPostId,text,author.{id,name,username,picture,isOwnAccount}}`.

### (c) How `ZernioWebhookProcessor` Decides Platform & Maps Account to Business
- **Account-to-business mapping (`ZernioWebhookProcessor.php:111-155`):**
  1. Exact match on `channel_connections` where `channel = 'zernio'` and `external_id = accountId` (via `ZernioService::resolveMapping()`).
  2. Fallback to unique `meta.page_id` or unique `parent_external_id = profileId`.
  3. Fallback to `profiles[].externalId` (which stores our `business_id`).
  4. Unknown/ambiguous accounts return `null`, log a warning, and are ignored (never guessed).
- **Platform detection (`ZernioWebhookProcessor.php:176-183`):**
  - Reads `$payload['account']['platform'] ?? $payload['message']['platform'] ?? $payload['comment']['platform'] ?? 'facebook'`.
  - **Bug for TikTok:** Line 182 strictly whitelists `['facebook', 'instagram', 'whatsapp']`, so `'tiktok'` currently falls back to `'facebook'`! Must add `'tiktok'` in Step 3.
  - Also note: if one shop connects BOTH a Facebook Page and a TikTok account via Zernio, both rows have `channel = 'zernio'` with distinct `external_id` (`accountId`). `meta['platform']` (`'facebook'` vs `'tiktok'`) must be stored on `channel_connections` so Messenger and TikTok never collide inside one shop!

### (d) How Comments Are Ingested and Stored Today
- Stored in the `comments` table (`App\Models\Comment`) with columns: `business_id`, `channel`, `channel_connection_id`, `post_label`, `post_ref`, `external_id`, `author_name`, `author_ref`, `body`, `status`, `hidden_by_ai`, `liked`, `private_reply_at`. Replies stored in `comment_replies` (`App\Models\CommentReply`).
- `ZernioWebhookProcessor::handleComment()` (`lines 511-565`) currently ingests `comment.received`, hardcodes `'Facebook post '` prefix in `post_label` and `'Facebook user'` fallback in `author_name`, and sends replies via `ZernioService::replyToComment()` (`POST /v2/comments/{composite}/replies`).
- No ingestion yet for `comment.updated` / `comment.deleted`, no TikTok moderation endpoints (`hide`, `unhide`, `delete`, `pin`, `like` via `/v1/inbox/comments/...`), and no `context_sources` write from comments.

### (e) Complete Seller-Facing `"zernio"` Leak Audit (to fix 100% in Step 1.3)
Grep across `resources/js/`, `app/Http/Controllers/`, `app/Services/`, and `lang/` found the following places where `"zernio"` (case-insensitive) can still appear in seller HTML, Inertia props, or seller-accessible URLs:
1. **`app/Services/ChannelConnectionService.php:419`:** `$out['zernio'] = ...` — sends prop key `"zernio"` inside `myChannels` Inertia prop on `/settings`! (Must rename to `messenger_oauth` or `facebook_messenger` for seller props.)
2. **`app/Http/Controllers/MessagesController.php:424` & `resources/js/Pages/Messages/Inbox.jsx:412,676-681`:** Passes Inertia prop key `'zernioReconnect'` to seller Inbox! (Must rename to `messengerReconnect`.)
3. **`resources/js/Pages/Settings/ZernioMessengerCard.jsx:94,54,86` & `resources/js/Pages/Settings/settingsSearch.js:33`:**
   - DOM `id="seller-zernio-messenger-card"` appears in seller HTML! (Rename to `seller-messenger-connect-card`.)
   - Fetch/router URLs `/settings/zernio/connect` and `/settings/zernio/disconnect` appear in compiled JS and seller network tab! (Add neutral seller route aliases `/settings/channels/messenger/connect`, `/settings/channels/messenger/disconnect` while keeping legacy callback route `/settings/zernio/callback` server-side for OAuth compatibility.)
4. **`app/Services/Zernio/ZernioClient.php:115,127,141,163,349`:** Raw error strings start with `"Zernio HTTP ..."` or `"Zernio transport is paused..."` which could bubble into `chat_messages.meta.send_error` or `channel_connections.last_error` shown in seller Inbox/Settings! Must map every seller-visible error to a neutral Bangla/English message without `"Zernio"`.
5. **`app/Services/ZernioService.php:209,220,242`:** Error strings like `'Zernio HTTP ...'` and `'This comment carries no Zernio post/comment id...'`.
6. **`app/Jobs/Ai/SendZernioMessageJob.php:66,85,107,118,139`:** `meta.transport = 'zernio'`, `meta.send_status = 'delivered_to_zernio'`, and `send_error = 'No active Zernio connection...'` — must never surface `"zernio"` to seller UI/props.

### (f) `/admin/settings/zernio/status` Status
- **Earlier bug:** Returned 404 because no GET route existed.
- **Current state (after commit `2bde2c1`, deployed to simulation):** `GET /admin/settings/zernio/status` now exists (`routes/web.php:661`, `RouteRegistry.php:214` `['platform', 'settings', 'view']`, `ZernioSettingsController::status()`) and returns HTTP `200` JSON for Platform Admin and `403` for sellers.
- **Remaining gap for Step 1.2:** Currently returns JSON only (no dedicated Inertia HTML admin page if an admin navigates directly in a browser), and does not yet include `webhook_last_received_at`, `errors_last_24h`, per-platform connected account counts, or `estimated_monthly_cost_usd`. Step 1.2 will enrich this payload AND render a clean existing-style admin status page when accessed via browser (while still returning JSON for `Accept: application/json`).

### (g) OB325 Order-Breakdown Path & Why Product Swap / Handoff Happened
- **Where breakdown is built today:** `LookupOrderStatusTool::execute()` (`app/Services/Ai/Tools/LookupOrderStatusTool.php:116-168`) returns structured `orders[].items[]` (`name`, `variant`, `qty`, `unit_price`, `effective_unit_price`, `line_subtotal`, `line_net`, `delivery_charge`, `discount`, `grand_total`) — **but** the final text is still composed freehand by the LLM (`ReplyGenerator`), with `ReplyValidator` (`missing_order_item_breakdown`) only checking substring presence rather than deterministic generation!
- **Why a product could be swapped:** When two items have the same price (`1250` BDT for both `Cotton Panjabi - Blue` and `T-Shirt Pack (3 pcs)`), the LLM hallucinated a product name from earlier conversation turns (`OB324` had Cotton Panjabi - Blue) while the math still summed to `5960`.
- **Why a challenge led to handoff:** Although `7774016` relaxed `PolicyEngine` for factual discrepancy checks, there is still no deterministic PHP breakdown renderer or strict item-by-item validator that re-reads the order and guarantees exact DB items on challenge (e.g., `"ei product ta to chai nai"`).
- **Step 1.1 fix plan:** Build a deterministic `OrderBreakdownFormatter` in PHP from exact DB `order_items` rows, inject/enforce it in `ReplyGenerator` + `ReplyValidator` (blocking any item/price mismatch), and handle customer challenges by re-reading the order and showing the exact DB breakdown + offering correction before ever handing off.

### (h) WhatsApp Message Templates Panel Status
- **Location:** `resources/js/Components/WhatsAppTemplatesPanel.jsx`, rendered in `resources/js/Pages/Settings/Index.jsx:881` directly below `<WhatsAppConnectCard />` in `Settings > API Connection > Messaging Channels`.
- **Current status:** Built in `19a0c17`, deployed to `simulation.scalenowbd.com` in `2bde2c1`, and live-verified against WABA `2724898441313799` (2 templates synced: `hello_world` `APPROVED`, `order_update` `PENDING`; `MARKETING` templates strictly blocked). Step 1.4 will re-verify all 3 contexts (Seller, Admin, View-as-Seller) and confirm live visibility.
