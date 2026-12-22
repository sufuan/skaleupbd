# Zernio Phase 2 API Verification Notes (Step 0)

- **Verified Date:** 2026-12-22
- **Primary Sources Read Directly (not guessed):**
  - `https://docs.zernio.com/llms.txt`
  - `https://zernio.com/openapi.json` (OpenAPI 3.1.0, production server `https://zernio.com/api`, plus v2 inbox endpoint `https://api.zernio.com/v2/messages` proven live in commit `c8d628e`)
  - `https://docs.zernio.com/multi-tenant.md`
  - `https://docs.zernio.com/platforms/facebook.md`
  - `https://docs.zernio.com/guides/connecting-accounts.md`
  - `https://docs.zernio.com/connect/get-connect-url.md`
  - `https://docs.zernio.com/accounts/get-account.md`
  - `https://docs.zernio.com/accounts/delete-account.md`
  - `https://docs.zernio.com/v2/accounts/list-accounts.md`
  - `https://docs.zernio.com/webhooks.md`
  - `https://docs.zernio.com/webhooks/accounts.md`
  - `https://docs.zernio.com/webhooks/accounts/account-connected.md`
  - `https://docs.zernio.com/webhooks/accounts/account-disconnected.md`
  - `https://docs.zernio.com/webhooks/inbox/message-delivered.md`
  - `https://docs.zernio.com/webhooks/inbox/message-failed.md`
- **Scope of Phase 2:** Facebook Page (Messenger) ONLY. Instagram, WhatsApp, and Comment-to-DM are explicitly out of scope for Phase 2.

---

## (a) Exact Connect Endpoint, Parameters & Callback Contract

- **Endpoint:** `GET https://zernio.com/api/v1/connect/facebook`
- **Auth:** `Authorization: Bearer <all-profiles Zernio API key>` (decrypted at runtime from `settings` key `zernio.api_key_enc`)
- **Query Parameters Used:**
  - `profileId` *(required)*: Zernio profile `_id` for this seller (`1 seller = 1 profile`, `externalId = (string) $businessId`).
  - `redirect_url` *(required)*: Absolute `https://` callback URL on Scalenow Bd. Zernio preserves custom query parameters on our `redirect_url` and appends its own params (`connected`, `profileId`, `accountId`, `username` on success; `error`, `platform`, `error_message`, `error_reason` on failure). Because Zernio overwrites any parameter with the same name as its own, our signed, expiring, single-use state token is passed in a non-colliding parameter **`connect_state`**.
  - `scopes`: **`messaging`** (see `(b)` below — strictly excludes Ads).
  - `reconnectAccountId` *(optional)*: Existing Zernio `accountId` when reconnecting an expired/disconnected Page so Zernio refreshes in place without changing `accountId`.
  - `welcome`: `true` (optional branded welcome screen; note that Meta's own OAuth dialog still displays **"Marketing Connector"**).
- **Success Response (`200`):**
  ```json
  { "authUrl": "https://...", "state": "..." }
  ```
- **Callback Metadata Fetch:**
  - `GET https://zernio.com/api/v1/accounts/{accountId}` returns `account` (`ListedAccount` / `SocialAccount`) containing:
    - `_id` (`accountId`), `platform` (`facebook`), `profileId`, `platformUserId` (Facebook Page ID), `displayName`, `username`, `profilePicture` (Page photo URL), `profileUrl`, `scopeAreas`, `isActive`, `needsReconnection`, `metadata`.

---

## (b) Excluding Ads Permissions / Scope Control — CONFIRMED SUPPORTED

**YES — the Zernio API explicitly controls requested scopes and excludes all Ads permissions via the `scopes` query parameter.**

From `https://docs.zernio.com/connect/get-connect-url.md` (official per-platform scope matrix) and `https://docs.zernio.com/platforms/facebook.md`:

| Area | Facebook Scopes Requested | Included in Phase 2 (`scopes=messaging`)? |
|---|---|---|
| `messaging` | `pages_messaging`, `pages_manage_metadata` | **YES** |
| Always requested | `pages_show_list`, `pages_read_engagement` | **YES** |
| `ads` | `ads_management`, `ads_read`, `leads_retrieval`, `pages_manage_ads`, `instagram_basic`, `business_management`, `pages_manage_metadata` | **NO (EXCLUDED)** |
| `posting` | `pages_manage_posts`, `pages_manage_metadata` | **NO (EXCLUDED)** |
| `analytics` | `read_insights`, `pages_read_user_content` | **NO (EXCLUDED)** |
| `comments` | `pages_manage_engagement`, `pages_read_user_content`, `pages_manage_metadata` | **NO (EXCLUDED — direct Meta handles free comments)** |

- **Proof quote from `facebook.md`:** *"A connect whose `scopes` leaves out `ads` does not ask for it. Pass `scopes` to ask for fewer areas."*
- **Proof quote from `get-connect-url.md`:** *"Scopes never asked for are absent from the account's `permissions`. The account keeps the requested areas in `scopeAreas`. The health endpoints judge the account against those areas: an area never asked for reads `not_requested` and does not make it unhealthy."*
- **Hard guarantee in code:** `ZernioConnectService` ALWAYS sends `scopes=messaging` and asserts `ads` is never present in the requested scopes.

---

## (c) Deleting a Connected Account

- **Endpoint:** `DELETE https://zernio.com/api/v1/accounts/{accountId}` (optional `?purge=true` to delete immediately without Zernio's 1-hour grace window).
- **Behavior:**
  - Returns `200` with `{ "message": "...", "gracePeriodEndsAt": "..." }` (or `"purged": true` with `purge=true`).
  - Fires `account.disconnected` webhook with `disconnectionType: "intentional"`.
  - Calling `DELETE` again on an already-disconnected/deleted account returns `404` — our scheduled deletion command treats `404` as idempotently already removed.
- **Scalenow Lifecycle Rule (Owner-Approved):**
  - Seller clicks **Disconnect** (or subscription ends): mark `channel_connections.status = 'disconnected'` locally and set `zernio_delete_after_at = now()->addDays(7)`. Reconnecting before the 7-day deadline clears `zernio_delete_after_at`. After 7 days, our scheduled Artisan command calls `DELETE /v1/accounts/{accountId}` (supports `--dry-run`, logs every deletion).
  - Event-driven disconnect (`account.disconnected` with `unintentional`, `account.error`, `account.restricted`, token expiry): **NEVER** sets `zernio_delete_after_at` and NEVER deletes the Zernio account — marks disconnected/needs reconnect, notifies seller, and displays the reconnect banner.

---

## (d) Webhook Payload Shape & Tenant Mapping

- **Transport:** v1 webhooks (`POST /api/webhooks/zernio`), signed with `X-Zernio-Signature` (lowercase hex HMAC-SHA256 of raw body using our encrypted `zernio.webhook_secret_enc`), headers `X-Zernio-Event` and `X-Zernio-Event-Id`. Must return `2xx` within **5 seconds**.
- **Envelope:**
  - `id` (string, stable dedupe key, identical on every retry/redelivery)
  - `event` (string)
  - `timestamp` (ISO-8601 UTC)
  - `profiles`: `[{ "id": "<profileId>", "externalId": "<business_id|null>" }]`
  - `account`: `{ "accountId": "...", "id": "...", "profileId": "...", "platform": "facebook", "username": "...", "displayName": "...", "pageId": "..." }`
- **Event Mapping Priority (Never Guess a Shop):**
  1. Exact match on `account.accountId` (`channel_connections.external_id` where `channel='zernio'`).
  2. `profiles[0].externalId` -> integer `business_id` (verified existing `businesses.id`).
  3. Unique match on `account.pageId` or `account.profileId` / `profiles[0].id` (backwards-compatible with existing manual mappings).
  4. If unknown/ambiguous -> record as `ignored`, log warning (no secrets/body), return `200 OK`.
- **Events Handled in Phase 2:**
  - `message.received` & `comment.received`: preserves existing "One Page, One DM Door" dedupe (`d28927c`) and legacy inbound handling with zero double processing.
  - `account.connected`: upserts/refreshes `channel_connections` (`status = 'connected'`, clears `zernio_delete_after_at` and `disconnected_at`).
  - `account.disconnected`: checks `account.disconnectionType` (`unintentional` vs `intentional`). For unintentional (or missing), marks `status = 'disconnected'`, sets `last_error = reason`, NEVER sets `zernio_delete_after_at`, creates seller `AppNotification`, shows reconnect banner.
  - `account.error` / `account.restricted` / `account.permissions_changed`: Note that Zernio's official event list (`webhooks/accounts.md`) uses `account.disconnected` + `account.restricted` + `account.permissions_changed` (no standalone `account.error` page), so we handle `account.error` defensively alongside `account.restricted` and `account.permissions_changed` — marking status / error, notifying seller, NEVER scheduling deletion.
  - `message.delivered`: updates matching outbound `chat_messages.delivery_status = 'delivered'` (and `meta['send_status'] = 'delivered'`).
  - `message.failed`: updates matching outbound `chat_messages.delivery_status = 'failed'`, `meta['send_status'] = 'failed'`, and `meta['send_error']` from `payload.error` (`code` + `title`/`message`) so it renders immediately in `Inbox.jsx`.

---

## (e) All-Profiles API Key & Webhook Behavior

- **Profiles:** `POST https://zernio.com/api/v1/profiles` with `{ "name": "<shop name>", "externalId": "<business_id>", "timezone": "Asia/Dhaka" }`. Lookup before create: `GET /v1/profiles?externalId=<business_id>`. Duplicate returns `409 profile_external_id_conflict` (treated idempotently by looking up the existing profile).
- **All-Profiles API Key:** By default, a Zernio workspace API key has access to **every profile** in the workspace unless restricted with `scope: "profiles"`. One workspace-wide key (stored encrypted in `settings` as `zernio.api_key_enc`) serves all sellers.
- **All-Profiles Webhook:** By default, a v1 webhook endpoint (`POST /v1/webhooks/settings`) receives events for **every profile** in the workspace unless `profileIds` or `accountIds` filter is set. Setting `profileIds: []` clears the filter.
- **Rate Limits & 402 Billing Guard:**
  - Workspace shares rate limits across all sellers; on `429` respect `Retry-After` with exponential backoff; on `5xx` retry with exponential backoff.
  - On `402 PAYMENT_REQUIRED` (e.g. connecting a 3rd account without card on file, or empty prepaid balance), `ZernioClient` immediately sets `zernio.billing_blocked = true` in settings, halts further API calls until admin clears it, and creates a deduplicated (max once/hour) Platform Admin `AppNotification` (`business_id = null`, `kind = 'zernio_billing_blocked'`).
