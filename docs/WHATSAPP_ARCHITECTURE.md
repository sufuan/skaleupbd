# WhatsApp Direct (Seller-Own-Token) — Target Architecture

- **Date:** 2026-12-23
- **Scope:** Direct Meta WhatsApp Cloud API per seller (Facebook Messenger & Instagram remain on Zernio untouched).

## 1. Data Model (Additive, `SchemaGuard`-Protected Migrations — Step 1)

1. **`whatsapp_accounts`**
   - `id`, `business_id` (indexed; unique per active account), `channel_connection_id` (nullable FK), `app_id` (nullable string — needed for `debug_token`), `waba_id`, `phone_number_id` (unique), `display_phone_number`, `verified_name`, `quality_rating` (nullable), `messaging_limit_tier` (nullable), `access_token_enc` (`encrypted` cast, hidden), `app_secret_enc` (`encrypted` cast, hidden), `verify_token_enc` (`encrypted` cast, hidden), `webhook_key` (unique, 48-char random), `status` (`pending|connected|needs_attention|disconnected`), `token_last_checked_at`, `token_status`, `app_subscribed_at`, `last_webhook_at`, `connected_by`, `disconnected_at`, `timestamps`.
2. **`whatsapp_templates`**
   - `id`, `business_id`, `whatsapp_account_id`, `meta_template_id`, `name`, `language`, `category`, `status`, `components_json`, `rejected_reason` (nullable), `quality_score` (nullable), `purpose` (nullable, e.g., `order_update`), `param_map_json` (nullable), `last_synced_at`, `timestamps`; unique `(whatsapp_account_id, name, language)`.
3. **`whatsapp_notification_log`**
   - `id`, `business_id`, `order_id`, `status_event`, `template_id`, `customer_id`, `wamid` (nullable), `state` (`queued|sent|failed|skipped`), `skip_or_error_reason` (nullable), `timestamps`; unique `(order_id, status_event)`.
4. **Additive Columns:**
   - `customers`: `whatsapp_opt_in_at` (nullable timestamp), `whatsapp_opt_in_source` (nullable string).
   - `seller_settings`: `whatsapp_direct_enabled` (boolean, default `false`), `whatsapp_order_updates_enabled` (boolean, default `false`).
   - Reuse existing `conversations` (`channel='whatsapp'`), `chat_messages` (`delivery_status`, `normalized_text`), `webhook_events` (`provider='whatsapp'`), `context_sources`, `handoffs`, `ai_runs`, `usage_meter`, `ai_audit_logs`.

## 2. Services & Jobs (`app/Services/WhatsApp/` & `app/Jobs/WhatsApp/`)

- `WhatsAppCloudClient`: single HTTP client for Graph API (`config('whatsapp.graph_version')`), Bearer token from encrypted `WhatsAppAccount`, retry with backoff ONLY on idempotent GETs (`429`/`5xx`), NEVER blind-retry `POST /messages`, central Meta error-code parser.
- `WhatsAppConnectionService`: save/validate credentials, generate 48-char `webhook_key` + `verify_token`, 5-check `testConnection()`, `subscribeApp()`, `reconnect()`, `disconnect()` (keeps history, stops sending).
- `WhatsAppWebhookProcessor` + `ProcessWhatsAppWebhookJob`: processes queued `webhook_events` (`provider='whatsapp'`), normalizes all message types, downloads/caches media via `WhatsAppMediaService`, updates `delivery_status`, template status/quality, phone quality alerts, opt-out handling, and feeds `RuleBrainService::storeIncoming()` -> `RunAiPipelineJob` (for `ai_first` shops).
- `WhatsAppSender`: unified outbound transport called by `OutboundReplySender` (AI replies) and `WhatsAppOrderNotifier` (utility templates). Enforces:
  - Simulation send allowlist (`config('whatsapp.simulation_allowlist')` / admin setting) — blocks any non-allowlisted number on simulation; local NEVER calls Meta.
  - `WindowGuard` (strict 24h; outside 24h -> approved utility template only, else `window_closed` handoff + draft + seller alert).
  - Per-conversation send lock + local dedupe key (`ai_run_id` / `notification_event_id`).
- `WhatsAppTemplateService`: sync from `/{waba_id}/message_templates`, handle status/quality webhooks, map purposes & parameter order, strictly block `MARKETING` category templates from AI use.
- `WhatsAppOrderNotifier` + `SendWhatsAppOrderUpdateJob`: triggered `afterCommit` from `OrderService::changeStatus()` inside `try/catch`; checks preconditions, idempotent via `whatsapp_notification_log(order_id, status_event)`.
- Artisan commands: `whatsapp:health` (daily scheduled), `whatsapp:simulate-webhook` (local/Demo only, signed in-process), `whatsapp:check-links` (Step 8).

## 3. Routes & UI

- **Public Webhook (CSRF-excluded via `api/webhooks/*`, generous dedicated throttle):**
  - `GET /api/webhooks/whatsapp/{webhookKey}` -> `WhatsAppWebhookController@verify`
  - `POST /api/webhooks/whatsapp/{webhookKey}` -> `WhatsAppWebhookController@receive`
- **Seller & Admin Settings (`WhatsAppSettingsController`, registered in `RouteRegistry`):**
  - `POST /settings/whatsapp/connect`, `POST /settings/whatsapp/test`, `POST /settings/whatsapp/reconnect`, `DELETE /settings/whatsapp`
  - `GET /settings/whatsapp/templates`, `POST /settings/whatsapp/templates/sync`, `POST /settings/whatsapp/templates/{id}/purpose`, `POST /settings/whatsapp/order-updates`
  - Admin per-seller toggle `whatsapp_direct_enabled` (with `AiAuditService` log)
- **Pages & Components (existing card/Tailwind style only):**
  - `resources/js/Components/WhatsAppConnectCard.jsx` (Settings > API Connection > Messaging Channels)
  - `resources/js/Components/WhatsAppTemplatesPanel.jsx`
  - `resources/js/Pages/Help/WhatsAppSetupGuide.jsx` (`/help/whatsapp-setup`)
  - `resources/js/Pages/Messages/Inbox.jsx` (WhatsApp platform filter)

## 4. Risks & Mitigations

| Risk | Severity | Mitigation |
|---|---|---|
| Accidental WhatsApp send to real customers from simulation | **High** | Hard `simulation_allowlist` check in `WhatsAppSender` + local hard-block (zero real Meta calls). |
| Cross-tenant webhook spoofing | **High** | Per-account 48-char `webhook_key` + mandatory `X-Hub-Signature-256` HMAC with account's `app_secret_enc` + `waba_id` & `phone_number_id` match check. |
| Duplicate outbound messages (no Meta Idempotency-Key) | **High** | Per-conversation `Cache::lock` + local dedupe key (`ai_run_id` / `order_id+status_event`), never blind-retry `POST /messages`. |
| Un-migrated deploy crashing Settings or Inbox | **Medium** | All new table/column reads guarded via `SchemaGuard::hasTable()` / `hasColumn()`. |
| Token / secret leakage in logs or Inertia props | **High** | `encrypted` casts + `$hidden` on model, masked tail only in UI, phone numbers masked in logs. |
| `debug_token` requires Meta `app_id` | **Low** | Store optional `app_id` on `whatsapp_accounts` (if omitted, Check 1 falls back to `/me` token verification and notes `app_id` missing). |
