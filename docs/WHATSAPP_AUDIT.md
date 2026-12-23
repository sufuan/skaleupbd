# WhatsApp Direct (Seller-Own-Token) — Step 0 Codebase Audit

- **Date:** 2026-12-23
- **Branch:** `ui-redesign` (read-only audit; zero code or migration changes in Step 0)

## 1. Current State Verification Table

| Item | Status | File & Line | Note |
|---|---|---|---|
| `channel_connections` table & `ChannelConnection` model & `ChannelConnectionService` | **exists** | `app/Models/ChannelConnection.php`, `app/Services/ChannelConnectionService.php` | Multi-tenant per-shop channel rows (`facebook`, `whatsapp`, `instagram`, `zernio`), encrypted token (`token_enc`). |
| Settings > Channels page + seller Facebook/Zernio card + admin channel cards | **exists** | `resources/js/Pages/Settings/Index.jsx`, `resources/js/Components/ZernioMessengerCard.jsx` | Seller channel cards live in Settings > API Connection > Messaging Channels; admin switches live alongside. |
| `webhook_events` table & `WebhookEventStore` | **exists** | `app/Models/WebhookEvent.php`, `app/Services/Ai/WebhookEventStore.php` | Verifies, dedupes by `(provider, event_id)`, encrypts `payload_enc`, returns 200 fast, marks processed/failed. |
| Queued webhook processing jobs | **exists** | `app/Jobs/Ai/ProcessZernioWebhookJob.php`, `app/Services/Zernio/ZernioWebhookProcessor.php` | Pattern to mirror for `ProcessWhatsAppWebhookJob` + `WhatsAppWebhookProcessor`. |
| `MetaWebhookController` (per-shop encrypted app secrets & signature checks) | **exists** | `app/Http/Controllers/MetaWebhookController.php:106-740` | Handles Messenger/IG/legacy WhatsApp via `/api/webhooks/meta`; direct WhatsApp will get dedicated `/api/webhooks/whatsapp/{webhookKey}`. |
| `conversations` & `chat_messages` (`delivery_status`, `normalized_text`) | **exists** | `app/Models/Conversation.php`, `app/Models/ChatMessage.php` | `conversations` already keyed by `(business_id, channel, external_id)` with `channel='whatsapp'` supported in `Inbox.jsx:54`. |
| Contacts / Customers table | **partial** | `app/Models/Customer.php` | Codebase uses `customers` table (not `contacts`); `whatsapp_opt_in_at` and `whatsapp_opt_in_source` columns are **missing** (to be added in Step 1). |
| `context_sources`, `handoffs`, `ai_runs`, `usage_meter`, `seller_settings`, `policies`, `knowledge_chunks`, `conversation_summaries` | **exists** | `app/Models/ContextSource.php`, `Handoff.php`, `AiRun.php`, `SellerSetting.php`, `Policy.php`, `ConversationSummary.php` | `seller_settings` already has `ai_pipeline_mode`, `channel_modes_json` (including `whatsapp`), `daily_llm_cap`, `business_hours_json`, `tone`, `ai_disclosure_enabled`. Missing: `whatsapp_direct_enabled`, `whatsapp_order_updates_enabled`. |
| AI-first pipeline (`RunAiPipelineJob` -> `AiPipelineOrchestrator` -> Normalizer, ContextBuilder, Understanding, HybridRetriever, ToolRegistry, ReplyGenerator, ReplyValidator, FallbackResponder, PolicyEngine, HandoffService, SummaryUpdater) | **exists** | `app/Services/Ai/Pipeline/AiPipelineOrchestrator.php`, `ContextBuilder.php`, `OutboundReplySender.php` | Fully operational for `ai_first` shops; `OutboundReplySender` currently dispatches via `MetaGraphService` (which delegates to Zernio for Facebook/IG). |
| `WindowGuard` (strict 24h) | **exists** | `app/Services/Zernio/WindowGuard.php` | Enforces strict 24h from `last_inbound_at`; `HUMAN_AGENT` disabled behind config flag. |
| `AppNotification` & `AiAuditService` & `SchemaGuard` | **exists** | `app/Models/AppNotification.php`, `app/Services/Ai/AiAuditService.php`, `app/Services/Ai/SchemaGuard.php` | `SchemaGuard` caches `hasTable`/`hasColumn` checks so un-migrated DBs never 500. |
| `ai:simulate-inbound` & `ai:simulate-meta-deletion` | **exists** | `app/Console/Commands/AiSimulateInbound.php`, `AiSimulateMetaDeletion.php` | Strictly refuses `production` and non-Demo shops. |
| Retention purges & `ContactDataDeletionService` & Meta data-deletion callbacks | **exists** | `app/Services/Ai/ContactDataDeletionService.php`, `app/Http/Controllers/MetaComplianceController.php` | Covers conversations, messages, summaries, handoffs; Step 9 will extend to WhatsApp media cache & `whatsapp_notification_log`. |
| `Inbox.jsx` with channel badges | **partial** | `resources/js/Pages/Messages/Inbox.jsx:53-55` | Has `CH.whatsapp` badge definition, but no platform filter dropdown/tab for WhatsApp yet (Step 4). |
| Unified queue worker & scheduler | **exists** | `routes/console.php`, cPanel cron (`QUEUE_CONNECTION=database`) | Continuous worker (`flock -w 5 ... queue:work --max-time=55 --sleep=1`) active on simulation. |
| WhatsApp credentials storage (`whatsapp_accounts`) | **missing** | — | To build in Step 1. |
| WhatsApp webhook endpoint (`/api/webhooks/whatsapp/{webhookKey}`) | **missing** | — | To build in Step 2. |
| `WhatsAppCloudClient` (dedicated Graph API client) | **missing** | — | To build in Step 3 (`MetaGraphService` exists for legacy Messenger/WA, but new direct flow gets dedicated `WhatsAppCloudClient`). |
| WhatsApp inbound normalization (all types + media download/cache) | **missing** | — | To build in Step 4. |
| `WhatsAppSender` (dedicated outbound + window + template + allowlist + dedupe) | **missing** | — | To build in Step 5. |
| Template registry & sync (`whatsapp_templates`, `WhatsAppTemplateService`, `WhatsAppTemplatesPanel.jsx`) | **missing** | — | To build in Step 6. |
| Order-update WhatsApp notifications (`whatsapp_notification_log`, `WhatsAppOrderNotifier`) | **missing** | — | To build in Step 7. |
| Seller setup guide page (`/help/whatsapp-setup`) & `whatsapp:check-links` | **missing** | — | To build in Step 8. |
| WhatsApp token health command (`whatsapp:health`) | **missing** | — | To build in Step 3. |
| `WhatsAppConnectCard.jsx` in Settings > Channels | **missing** | — | To build in Step 3. |

---

## 2. Key Codebase Integration Points (Verified)

1. **Order Status Change Hook (`app/Services/OrderService.php:662-887`):**
   - Every order status change funnels through `OrderService::changeStatus(Order $order, string $to, User $actor, ?string $reason = null)` inside a `DB::transaction` with `lockForUpdate()`.
   - Currently there is NO dedicated Laravel Event class dispatched; instead lines `863–872` call `AutomationService::onShipped($order)` / `onDelivered($order)` inside a `try/catch` right after `$order->save()` and `$order->logHistory(...)`.
   - **Integration plan (Step 7):** Dispatch a queued `SendWhatsAppOrderUpdateJob::dispatch($order->id, $to)->afterCommit()` (wrapped in `try/catch` so it can NEVER alter or block `OrderService::changeStatus`) right after `$order->logHistory(...)`, OR fire a lightweight `OrderStatusChanged` event listened to by `WhatsAppOrderNotifier` (queued, `afterCommit`). Zero writes to `orders` or `order_items`.
2. **AI Pipeline Outbound Transport (`app/Services/Ai/Pipeline/OutboundReplySender.php:43-199`):**
   - `OutboundReplySender::deliver()` enforces `WindowGuard` (line 64), business hours (line 81), `ai_mode === 'draft'` (line 97), and live send via `$this->graph->dispatch($msg)` (line 112+).
   - **Integration plan (Step 5):** When `$conversation->channel === 'whatsapp'` and the shop has an active `WhatsAppAccount` (direct mode), route outbound delivery through `WhatsAppSender` instead of `MetaGraphService`, enforcing simulation allowlist, per-send dedupe key (`ai_run_id`), interactive button/list limits, and 24h window/template rules. Legacy Messenger/Zernio paths stay 100% untouched.
3. **Conversation & Contact Keying:**
   - `conversations`: keyed by `(business_id, channel, external_id)` where `channel = 'whatsapp'` and `external_id = normalized E.164 wa_id` (digits only or `+E.164` consistent with `PhoneNormalizer`).
   - `customers`: keyed by `(business_id, phone)` (we will add `whatsapp_opt_in_at` and `whatsapp_opt_in_source` to `customers`).
4. **Guards, Routes & Permissions:**
   - `SchemaGuard` (`app/Services/Ai/SchemaGuard.php`): static cached `hasTable()` / `hasColumn()` used across Settings, Inbox, and Pipeline so un-migrated DBs never 500.
   - `RouteRegistry` (`app/Support/RouteRegistry.php`) & `PermissionGate` (`app/Http/Middleware/PermissionGate.php`): all new `/settings/whatsapp/*` and `/help/whatsapp-setup` routes will be registered in `RouteRegistry` and respect `ShopContext::id($request)` for all 3 contexts (seller, platform admin, admin view-as-seller).
   - CSRF exclusion: `bootstrap/app.php:18` already excludes `api/webhooks/*` — `/api/webhooks/whatsapp/{webhookKey}` is automatically covered without weakening CSRF on any other route.
5. **Language Mechanism (i18n):**
   - `HandleInertiaRequests.php:34-37` loads `lang/en.json` and `lang/bn.json` and shares translations to React via `t('...')`. All new WhatsApp UI labels will be added to both `lang/en.json` and `lang/bn.json`.
6. **Simulate Commands:**
   - `app/Console/Commands/AiSimulateInbound.php`: checks `app()->environment('production')` and refuses non-Demo/non-`[AI-TEST]` shops. `whatsapp:simulate-webhook` (Step 2) will follow the exact same safety pattern.
