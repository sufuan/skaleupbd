# WhatsApp Cloud API — Official Meta Documentation Notes

- **Verified Date:** 2026-12-23
- **Default Graph API Version Constant:** `v21.0` (single config constant `config('whatsapp.graph_version', 'v21.0')`; to be confirmed against the owner's Meta App version in Step 0 questions).

## 1. Webhooks (`messages`, `message_template_status_update`, `account_update`, `phone_number_quality_update`)
- **Official Docs:** https://developers.facebook.com/docs/whatsapp/cloud-api/webhooks/components
- **GET Verification Handshake:**
  - Query params: `hub.mode=subscribe`, `hub.verify_token`, `hub.challenge`.
  - If `hub.verify_token` matches the account's stored verify token, respond HTTP `200` with `hub.challenge` as `text/plain`. Otherwise HTTP `403`.
- **POST Signature Verification:**
  - Header: `X-Hub-Signature-256: sha256=<hex_hmac>` computed over the **raw HTTP request body** using the Meta App's `app_secret`. Verify with `hash_equals()`.
- **Payload Envelope:**
  - `object`: `"whatsapp_business_account"`
  - `entry[0].id`: **WABA ID** (must match stored `whatsapp_accounts.waba_id`).
  - `entry[0].changes[0].field`: `"messages"`, `"message_template_status_update"`, `"message_template_quality_update"`, `"phone_number_quality_update"`, `"account_update"`.
  - `value.metadata.phone_number_id`: **Phone Number ID** (must match stored `whatsapp_accounts.phone_number_id`).
  - `value.contacts[0]`: `wa_id`, `profile.name` (and optional `user_id` for privacy-scoped users).
  - `value.messages[]`: `id` (`wamid.*`), `from`, `timestamp`, `type` (`text`, `image`, `audio`, `video`, `document`, `sticker`, `location`, `contacts`, `reaction`, `interactive`, `order`, `button`, `unsupported`), optional `referral` (Click-to-WhatsApp ad/post context).
  - `value.statuses[]`: `id` (`wamid.*`), `status` (`sent`, `delivered`, `read`, `failed`), `timestamp`, `recipient_id`, optional `errors[]`.

## 2. Media Retrieval
- **Official Docs:** https://developers.facebook.com/docs/whatsapp/cloud-api/reference/media
- Step 1: `GET https://graph.facebook.com/{version}/{media_id}` with `Authorization: Bearer {token}` -> returns temporary `url`, `mime_type`, `sha256`, `file_size`.
- Step 2: `GET {url}` with the same `Authorization: Bearer {token}` -> downloads binary file.
- Temporary media URLs expire quickly (~5 minutes); must download immediately on inbound webhook and cache in local storage.

## 3. Outbound Message & Interactive Limits
- **Official Docs:** https://developers.facebook.com/docs/whatsapp/cloud-api/reference/messages
- **Endpoint:** `POST https://graph.facebook.com/{version}/{phone_number_id}/messages` (`messaging_product: "whatsapp"`).
- **Plain Text:** max **4,096 characters** (our AI pipeline enforces concise 1–3 sentences, `<= 650` chars, no markdown, max 1 emoji).
- **Interactive Reply Buttons:**
  - Max **3 buttons**; button title max **20 characters** (unique); button `id` max **256 characters**; body max **1,024 characters**; header/footer max **60 characters**.
- **Interactive List Messages:**
  - Max **10 sections**, max **10 rows total**; row title max **24 characters**, description max **72 characters**; button label max **20 characters**; body max **4,096 characters**.
- **No Idempotency-Key:** Meta Cloud API `/messages` does NOT support an `Idempotency-Key` header -> **NEVER blind-retry a send**; enforce per-conversation lock + local dedupe key (`ai_run_id` / `notification_event_id`) before calling Meta.

## 4. Official Error Codes (Verified)
- **Official Docs:** https://developers.facebook.com/docs/whatsapp/cloud-api/support/error-codes
- `190` — Access token expired, revoked, or invalid (`OAuthException`). Action: mark account `needs_attention`, alert seller, do not retry.
- `130429` — Rate limit hit (throughput exceeded). Action: backoff/alert, no blind duplicate send.
- `131047` — Re-engagement message: more than 24 hours have passed since the customer last replied. Action: require approved template or open `window_closed` handoff.
- `131026` — Message undeliverable (recipient not on WhatsApp, blocked, or out of window/unsupported).
- `131042` — Business eligibility / payment issue (missing/failed payment method on WABA) or template/parameter issue. Action: alert seller to check WABA billing/template.
- `131056` — Pair rate limit hit (too many messages to same recipient in short time).
- `132000` / `132001` / `132012` — Template parameter count mismatch / template does not exist / template parameter format mismatch.

## 5. Token Health, Phone Number & App Subscription Endpoints
- **Token Inspection:** `GET https://graph.facebook.com/{version}/debug_token?input_token={token}&access_token={app_id}|{app_secret}` (verifies `is_valid`, `expires_at`, and `scopes` including `whatsapp_business_messaging` & `whatsapp_business_management`).
- **Phone Number Details:** `GET https://graph.facebook.com/{version}/{phone_number_id}?fields=display_phone_number,verified_name,quality_rating,messaging_limit_tier,status`.
- **WABA App Subscription:** `GET` / `POST https://graph.facebook.com/{version}/{waba_id}/subscribed_apps` (targets **WABA ID**, NOT Phone Number ID).
- **Templates Sync:** `GET https://graph.facebook.com/{version}/{waba_id}/message_templates?limit=100`.

## 6. Policy, Opt-In, Utility Templates & Messaging Limits
- **Official Docs:** https://developers.facebook.com/docs/whatsapp/messaging-limits , https://developers.facebook.com/docs/whatsapp/overview/getting-opt-in
- **24-Hour Customer Service Window:** Free-form and AI replies allowed ONLY within 24 hours of the customer's last inbound message. Outside 24 hours, ONLY pre-approved templates are permitted.
- **Automated / AI Replies Policy:** Allowed for customer support/commerce inside the 24h window; must provide an easy escalation path to a human agent when requested.
- **Utility Templates:** Strictly transactional (order confirmation, shipping/delivery status). Must NOT include promotional/marketing upsells.
- **Opt-In:** Explicit user consent naming the business is required before business-initiated template messages; an existing customer-initiated WhatsApp conversation also establishes active contact context.
- **Portfolio Messaging Tiers (outside 24h window):** Tier 1 = **250** unique users/24h (unverified start) -> Tier 2 = **2,000** -> Tier 3 = **10,000** -> Tier 4 = **100,000** -> Unlimited.

## 7. Unverified Items (To Confirm with Owner / Meta Dashboard Agent)
- Exact `Graph API` version configured on the owner's live Meta App (e.g., `v21.0` vs `v22.0`).
- Exact `app_id` needed for `debug_token` (or whether `app_id` should be stored alongside `waba_id`, `phone_number_id`, `app_secret_enc` on `whatsapp_accounts` — recommended!).
- Exact approved `order_update` template name, language code (e.g., `bn` or `en_US`), and parameter order (`{{1}}`, `{{2}}`, ...).
- Direct Meta Business Suite / WhatsApp Manager deep-link URLs for Step 8 (to be verified live by Muse task M4 and `php artisan whatsapp:check-links`).
