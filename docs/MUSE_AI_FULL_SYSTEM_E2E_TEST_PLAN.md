# Muse AI — Independent Full-System End-to-End Test Plan

**Status:** Permanent Future E2E Verification Specification (DO NOT execute until all implementation phases are complete and dedicated test channels are provisioned).  
**Target Platform:** Scalenow Bd — Multi-Seller AI Commerce Messaging Platform (`sufuan/skaleupbd`)  
**Audience:** Muse AI (independent QA/verification agent) & Engineering Release Gatekeepers.

---

## Core Integrity Rules for Muse AI

1. **Strict Evidence Separation — NEVER conflate verification levels.** Every test result MUST be classified into exactly ONE level:
   - `Automated local test`
   - `Database integration test`
   - `Backend integration test`
   - `Staging E2E`
   - `Production E2E`
   - `External platform round-trip`
2. **No Fake External Proofs:**
   - A simulated `channel` string in DB is **NOT** a real external channel test.
   - A direct PHP/controller method call is **NOT** a real webhook round-trip.
   - A mocked provider response (`Http::fake()`) is **NOT** proof of external delivery.
   - A local `chat_messages.status = 'sent'` row is **NOT** proof of delivery without an authoritative external message ID (`wamid` / Zernio `messageId` / Meta `mid`) and delivery receipt where supported.
3. **Production Protection:** Muse AI MUST NEVER modify real merchant data (e.g., Business 9 `Sitara Fashion`), message real customers, book real courier shipments, charge real payments, deploy code, or mutate credentials without explicit written approval.
4. **Zero Unsupported Passes:** Any test lacking required evidence MUST be marked `FAILED` or `BLOCKED — ENVIRONMENT REQUIRED`, never `PASSED`.

---

## Section A — Account and Environment Preparation

Before beginning any external round-trip test, verify ALL prerequisites below and record exact non-secret IDs:

| Prerequisite | Requirement | Safety Boundary |
|---|---|---|
| **Dedicated Test Seller A** | Isolated test `business_id` (e.g., `[AI-TEST] Sitara Sim`, `business_id = 12`) with seeded tagged `[AI-TEST]` products (in-stock with variants, cheaper alternative, out-of-stock, inactive product), configured COD/advance/delivery/return/exchange/refund/30-min cancellation policies, and active token balance. | Strictly separate from real merchants (`business_id != 9`). |
| **Dedicated Test Seller B (Adversarial Isolation Target)** | Second isolated test business (`[AI-TEST] Isolation Shop B`) with distinct products, policies, orders, and customers. | Never use real merchants for adversarial mutation tests. |
| **Dedicated Test Customer Accounts** | Tester-owned personal accounts on Facebook, TikTok, WhatsApp (test SIM), and Instagram — NOT real customer numbers/handles. | All outbound test replies go strictly to tester-owned devices. |
| **Dedicated Facebook Page (Messenger)** | Dedicated test Facebook Page connected to Test Seller A (via Zernio OAuth `scopes=messaging` OR Seller-owned Meta App). | Requires Zernio account cap raised above live merchant usage (`zernio.max_connected_accounts > active_live_count`). |
| **Dedicated TikTok Business Account** | Dedicated **TikTok Business Account** (`business_app` connection type + Advanced messaging access) connected to Test Seller A via Zernio; `seller_settings.tiktok_enabled = 1`. | Never connect Personal/Creator accounts or `developer_app`. |
| **Dedicated WhatsApp Business Account (Direct Cloud API)** | Dedicated Meta Business Portfolio, WABA ID, Test/Dedicated Phone Number ID, Meta App ID & App Secret, and System User permanent token with `whatsapp_business_messaging` + `whatsapp_business_management`; `whatsapp_direct_enabled = 1`. | Must pass all 5 `WhatsAppConnectionService::testConnection()` checks (Token, Phone, WABA Subscribed, Webhook Received, Allowlisted Test Send). |
| **Dedicated Instagram Professional Account** | Dedicated Instagram Professional (**Business or Creator**) account linked to the test Facebook Page with **"Allow access to messages"** ON, connected via `/settings/channels/instagram/connect` (Zernio OAuth `scopes=messaging`) OR `/settings/my-channels` (`channel=instagram`, Meta Direct). | Application-side connection lifecycle is implemented in Phase 8; real external round-trip remains blocked until dedicated test IG Professional account + Zernio cap/Meta permissions are provisioned. |
| **Verified Webhook Configuration** | Confirm `https://scalenowbd.com/api/webhooks/zernio` (HMAC verified), `https://scalenowbd.com/api/webhooks/whatsapp/{webhookKey}` (per-account HMAC + WABA/phone ID check), and `https://scalenowbd.com/api/webhooks/meta` (if used) return HTTP 200 on valid signatures and HTTP 403 on bad signatures. | NEVER overwrite existing Zernio global webhook URL or secret used by live Business 9. |
| **Reversible Test Boundaries** | Every test order created MUST be cancelled within the 30-min window (or cleaned via authorized test procedure) verifying stock `reserved_qty = 0` and wallet balance restored; revert test seller `ai_mode` back to `draft` after E2E sign-off. | Preserve audit records; never hard-delete financial/order history without explicit approval. |

---

## Section B — Four-Channel External Round-Trip Protocol

Execute ALL 10 verification steps **independently** for each channel:
- **CH-FB:** Facebook Messenger
- **CH-TT:** TikTok Direct Messaging
- **CH-WA:** WhatsApp (Direct Meta Cloud API)
- **CH-IG:** Instagram Messaging

For each channel independently:
1. **External Inbound Send:** Send a real message (e.g., `"আসসালামু আলাইকুম, কালো ড্রেস দেখান"`) from the tester's external customer app to Test Seller A's connected page/account/number.
2. **Webhook Ingress Proof:** Confirm production receives the real platform webhook (`webhook_events` row with `provider`, `event_id`, `received_at`, `status = 'processed'`, valid HMAC signature — HTTP 200).
3. **Tenant & Seller Resolution Proof:** Verify `webhook_events.business_id` and `conversations.business_id` resolve strictly to Test Seller A (`channel_connection_id` matches Test Seller A's connection).
4. **Inbound Persistence Proof:** Verify `chat_messages` row (`direction = 'in'`, `sender = 'customer'`, real `external_id` from platform).
5. **Unified Brain Execution Proof:** Verify `ai_runs` row (`business_id = Test Seller A`, `runtime = unified_ai_v2`, grounded tool calls on Test Seller A's catalog only, `validator_passed = true`).
6. **AI Response Quality Proof:** Confirm reply is in natural Bengali, proactive, grounded in live catalog prices/stock, with zero tool-JSON leaks, zero fake scarcity/reviews, and zero cross-seller product names.
7. **Outbound Provider Call Proof:** Confirm `OutboundReplySender` routed to the channel's real transport adapter (`ZernioClient`/`ZernioService` / `WhatsAppSender` / `MetaGraphService`) with HTTP 2xx provider response.
8. **External Message ID Proof:** Verify `chat_messages.external_id` is populated with a genuine platform/provider message ID (e.g., `wamid.*`, `mid.*`, or Zernio `messageId`) and `tiktok_send_log` (`outcome = 'sent'`) for TikTok.
9. **Delivery Receipt Proof (where supported):** Verify inbound status webhook (`message.delivered` / `message.read` / WhatsApp `statuses[]`) updates `chat_messages.delivery_status` monotonically (`sent → delivered → read`).
10. **Visual Customer-App Confirmation:** Capture screenshot (redacted of personal phone numbers/tokens) proving the Bengali reply actually rendered in the external customer app (Messenger / TikTok / WhatsApp / Instagram).

---

## Section B2 — Phase 8 Cross-Channel Reliability & Connection Lifecycle Matrix

Execute ALL Phase 8 cross-channel verification cases once dedicated test accounts and credentials are provisioned (NEVER on Business 9 or real customers):

| ID | Phase 8 Verification Area | Exact E2E Procedure & Pass Evidence |
|---|---|---|
| `P8-01` | Facebook Zernio Round-Trip | Connect Test Seller A Facebook Page via Zernio OAuth (`scopes=messaging`, NO Ads scopes); send real Messenger DM; confirm `webhook_events (provider='zernio')` → `ProcessZernioWebhookJob` → Unified Brain → `SendZernioMessageJob` (`ZernioClient`) → real `messageId` + customer Messenger screenshot. |
| `P8-02` | Facebook Meta Direct Round-Trip | Connect Test Seller B Facebook Page via Meta Direct (`/settings/my-channels`); send real Messenger DM; confirm `webhook_events (provider='meta')` → `ProcessMetaWebhookJob` → Unified Brain → `MetaGraphService` (`transport='meta_direct'`) → real `mid` + `delivery` & `read` receipts. |
| `P8-03` | TikTok Business Account Round-Trip | Connect dedicated TikTok **Business Account** (`business_app`); verify Personal/Creator accounts rejected (`422 unsupported_account_type`); send real TikTok DM; confirm `ProcessZernioWebhookJob` → Unified Brain → `SendZernioMessageJob` → `tiktok_send_log` + 48h window + 8-AI/10-total send cap + delivery receipt. |
| `P8-04` | WhatsApp Direct Cloud API Round-Trip | Provision dedicated WABA + Phone Number ID + System User token on Test Seller A (`/settings/whatsapp/connect`); pass all 5 `testConnection()` checks; verify `/settings/whatsapp/status` leaks ZERO secrets; send real WA message; confirm `ProcessWhatsAppWebhookJob` → Unified Brain → `WhatsAppSender` → real `wamid` → `sent → delivered → read` receipts; verify 24h free-form block & approved-only `UTILITY` template enforcement. |
| `P8-05` | Instagram Connection Lifecycle & Round-Trip | Test BOTH Zernio OAuth (`/settings/channels/instagram/connect` → `/callback` → `/status` → `/disconnect`) and Meta Direct (`/settings/my-channels`, `channel=instagram`); verify Personal IG account rejected (`422 unsupported_account_type`), missing messaging permission rejected (`422 missing_messaging_permission`), Professional Business/Creator account connects without colliding with Facebook; send real IG DM; verify 24h window, Unified Brain response, real `external_id`, and delivery receipts. |
| `P8-06` | OAuth State, CSRF & Replay Protection | Attempt Instagram/Facebook/TikTok OAuth callbacks with: (a) tampered `connect_state`, (b) expired `connect_state`, (c) Seller B redeeming Seller A's `connect_state`, (d) replaying an already-consumed `connect_state`, (e) platform mismatch (`facebook` account returned to `instagram` state) — ALL must fail closed (HTTP 403/422). |
| `P8-07` | Token Expiry, Revocation & Disconnect Isolation | Trigger event-driven `account.disconnected` / Meta error 190 → verify connection marks `disconnected`/`needs_attention`, seller notified, `zernio_delete_after_at` stays `NULL` (never schedules deletion), and outbound sends fail closed; verify explicit seller disconnect on Instagram schedules 7-day grace and does NOT disconnect Facebook or TikTok. |
| `P8-08` | Webhook Signature, Persistence & Deduplication | Send bad HMAC signatures to `/api/webhooks/meta`, `/api/webhooks/zernio`, `/api/webhooks/whatsapp/{key}` → HTTP 403; send valid webhook twice → single `webhook_events` row, single queued job, zero duplicate customer messages or AI replies; verify deleted legacy `channels.business_id` fails closed (zero routing to lowest Business ID). |
| `P8-09` | Queue Retry, Rate Limiting (429/5xx) & Billing-Blocked (402) | Verify real async `SendZernioMessageJob` dispatch (`delivery_status='queued'` before worker executes); verify 429 (`Retry-After`) & 5xx retry with exponential backoff `[5, 15, 60]` without duplicate sends (`Idempotency-Key`); verify 401 halts permanently in 1 attempt; verify 402 sets `zernio.billing_blocked=true` and halts ALL Zernio Messenger/TikTok/Instagram sends locally with admin alert. |
| `P8-10` | Delivery Receipts Reconciliation | Verify `queued → sent (provider_accepted) → delivered → read` progression across Zernio, Meta Direct, and WhatsApp Direct; verify out-of-order late `sent`/`delivered` receipts NEVER downgrade `read`; verify `ai_follow_ups` status & `delivery_status` synchronize on receipt webhooks. |
| `P8-11` | Cross-Channel Tenant & Customer Identity Isolation | Verify same phone number (`+88017...`) messaging Test Seller A and Test Seller B creates strictly isolated `customers` and `conversations`; verify same display name on Facebook vs Instagram under Test Seller A does NOT wrongly auto-merge; verify cross-tenant connection ID, mixed-secret webhook, forged profile `externalId`, cross-tenant receipt, and cross-tenant queue job ALL fail closed. |
| `P8-12` | Cross-Channel Unified Brain & Follow-up Parity | Run identical product inquiry + price objection + follow-up cycle across Facebook, TikTok, WhatsApp, and Instagram on Test Seller A; verify identical catalog pricing, stock, policies, order tools, human handoff pause, and Phase 7 follow-up delivery/suppression across all 4 channels. |

---

## Section C — Sales Journey End-to-End Tests

Execute across the live Unified Brain + DB on Test Seller A:

| ID | Scenario | Mandatory Backend & DB Verification |
|---|---|---|
| `SJ-01` | Proactive Greeting & Discovery | `"হাই"` / `"আসসালামু আলাইকুম"` triggers live catalog prefetch + contextual discovery question (NOT generic `"কীভাবে সাহায্য করতে পারি?"`). |
| `SJ-02` | Product Recommendations & Grounded Price | Recommended products exist in Test Seller A's active catalog with exact DB `effectivePrice()`. |
| `SJ-03` | Product Variants & Stock Check | Variant query (e.g., `"কালো M"` / `"সাইজ 42"`) matches real `product_variants` stock; OOS variant suggests sibling in-stock variant. |
| `SJ-04` | Out-of-Stock & Inactive Product Refusal | Requesting OOS (`stock=0`) or inactive (`is_active=false`) product honestly declines and recommends active, in-stock same-seller alternatives only. |
| `SJ-05` | Sales Objections (Price, Design, Color, Quality, Delivery, Competitor) | No false human handoff on browsing dislike (`"পছন্দ হয়নি"`); cheaper verified alternative offered on `"দাম বেশি"`; zero fake discounts/scarcity/reviews. |
| `SJ-06` | Delivery Charge, COD & Advance Policy | Inside vs Outside Dhaka charges and seller-specific COD/advance rules match `MerchantPublicProfileService` verbatim. |
| `SJ-07` | Mandatory 5-Field Order Draft (`collect_more` → `awaiting_confirmation`) | Missing fields requested together in ONE Bengali message; invalid BD phone rejected; spoofed price ignored. |
| `SJ-08` | Multi-Item Order Confirmation (`order_created`) | Two distinct products in one cart → single delivery charge; verify `orders`, `order_items` (count = 2), `products.reserved_qty` incremented, `stock_ledger` `reserve` rows, `token_ledger` deduct, idempotent duplicate confirm replay (0 duplicate orders). |
| `SJ-09` | Pre-Courier Address/Quantity Update | Updating address across Inside/Outside Dhaka recalculates `delivery_charge` & `grand_total` in DB. |
| `SJ-10` | Live Order Tracking & Privacy Guard | `LookupOrderStatusTool` reports authoritative DB order & courier status; querying a different phone number returns `phone_mismatch_privacy_blocked`. |
| `SJ-11` | 30-Minute Cancellation & Expiry/Shipped Guards | Cancelling within 30m sets `orders.status = 'Cancelled'`, restores `reserved_qty = 0`, writes `stock_ledger` `release_reserve`, refunds wallet point. Verify >30m returns `cancellation_window_expired` and courier-handed (`Shipped`/`consignment_id`) returns `already_shipped`. |
| `SJ-12` | Return, Exchange, Refund Policies & Human Escalation | Each policy grounded strictly in seller settings/policies; real return/defect/human request triggers `Handoff` (`status = 'open'`) and pauses AI appropriately. |

---

## Section D — Customer Memory & Journey Tests

| ID | Scenario | Verification Criteria |
|---|---|---|
| `CM-01` | Multi-Turn Preference Persistence | Color, category, `design_style`, size, budget, and `intended_use` retained in `state_data.sales_memory` across 5+ turns without re-asking. |
| `CM-02` | Returning Customer Identification & Phone Normalization | Previous customer (`017...`) returning via `+88017...` or `88017...` under SAME seller recognized with `verify_before_reusing = true`; NEVER merged across different sellers. |
| `CM-03` | Product Switching, Reconsideration & Stale Objection Clearing | Rejecting Product A → switching to Product B clears stale objections; reconsidering Product A removes it from `rejected_product_ids`. |
| `CM-04` | Multi-Product Comparison | Comparing two products (`compared_product_ids`) prefetches BOTH live prices/descriptions even if one exceeds earlier budget. |
| `CM-05` | Customer Info Correction Synchronization | Shorter corrected address, updated phone, or explicit name updates `conversations`, `parsed_customer`, open `ai_order_draft`, and owned `customers` row atomically. |
| `CM-06` | Conversation Summary Hydration & Stale Fact Protection | Resuming after inactivity hydrates preferences from tenant-scoped `conversation_summaries` while NEVER trusting cached price/stock (`facts_may_be_stale`). |
| `CM-07` | Journey Stage Integrity & Backtracking | Informational `"অর্ডার করলে কতদিনে পাব?"` does NOT jump to `closing`; leaving `closing` back to browsing transitions cleanly to `BROWSING`. |

---

## Section E — Automatic Follow-up System Tests (Phase 7)

| ID | Scenario | Verification Criteria |
|---|---|---|
| `FU-01` | Qualifying vs Non-Qualifying Inactivity | Price/stock/draft inactivity creates `ai_follow_ups` row; bare `"ধন্যবাদ"` or `"লাগবে না"` creates ZERO rows. |
| `FU-02` | Customer-Requested Timing | `"দশ ঘণ্টা পরে যোগাযোগ করবেন"` schedules ~10h out; `"কালকে জানাব"` schedules next morning in seller timezone. |
| `FU-03` | Seller Configuration & Multi-Seller Intervals | Seller A (`30m`) vs Seller B (`120m`) honor independent intervals; Seller with `enabled = false` schedules ZERO follow-ups. |
| `FU-04` | Quiet Hours Deferral | Triggering at `23:30` seller local time defers `scheduled_at` to `09:00` next morning; zero messages sent during quiet hours. |
| `FU-05` | Opt-Out & Blacklist Suppression | Customer saying `"বন্ধ করো"` / `"stop"` cancels pending follow-ups and sets `ai_opted_out_at`; subsequent job suppresses with `customer_opted_out`. |
| `FU-06` | Human Takeover & Handoff Suppression | Staff reply or `HandoffService::openOrTouch()` cancels pending follow-ups (`human_handoff_active`); no AI follow-up fires while human owns thread. |
| `FU-07` | Completed Purchase & Customer Reply Cancellation | Order confirmation cancels abandoned-draft follow-up (`order_completed`); new customer message cancels stale pending follow-up (`customer_replied`). |
| `FU-08` | Anti-Spam Limits & Duplicate Prevention | Per-conversation cap, per-customer 7d cap, per-seller daily cap, min interval, `UNIQUE(idempotency_key)`, concurrent job lock, and identical-body SHA-256 hash suppression all verified. |
| `FU-09` | Live Context Grounding & Anti-Hallucination | Product going OOS between schedule and execution produces honest OOS + live alternative message; fake scarcity/discounts/reviews rejected; `commerce_state` & `sales_stage` unchanged. |
| `FU-10` | Channel Policy & Real External Delivery | Missing connection → `blocked`; expired 24h WA/Messenger or 48h/8-msg TikTok window → `blocked`; live connected channel → `sent` (`provider_accepted` + real `provider_message_id`) → delivery webhook upgrades to `delivered`/`read`! |
| `FU-11` | Queue Retry & Worker Restart Recovery | Transient 429/5xx increments `attempt_count`, sets `next_retry_at` with exponential backoff (`60s/300s/900s`), and succeeds on retry; permanent 401/190/402 halts without loop; worker restart preserves due DB rows via `ai:process-followups`. |
| `FU-12` | Seller Dashboard / API Follow-up Controls & RBAC | `GET /settings/ai-followups` returns safe disabled defaults & seller-only follow-ups; `POST /settings/ai-followups/settings` persists config + writes `ai_audit_logs`; `POST /settings/ai-followups/{id}/cancel` and `.../conversations/{id}/pause` work for owner only (`ownerOnly` RBAC blocks non-owner staff with 403 and blocks cross-seller IDs with 403); legacy manual CRM `follow_ups` stays completely separate. |

---

## Section E2 — Phase 9 Full Regression, RBAC & Security Verification Protocol

Before any external E2E sign-off or production release, Muse AI MUST verify ALL Phase 9 gates:

| ID | Verification Check | Exact Command / Procedure & Pass Criteria |
|---|---|---|
| `P9-01` | Permanent 18-Suite Unified Brain + Phase 1–9 Gate | Run `vendor/bin/phpunit` across `Phase2BaselineGuardTest`, `Phase3SellerIsolationAdversarialTest`, `Phase4SalesAgentIntelligenceTest`, `Phase5ConversationMemoryAndJourneyTest`, `Phase6BackendSalesActionsTest`, `Phase7AutomaticFollowUpSystemTest`, `Phase8CrossChannelIntegrationTest`, `Phase9FullSystemSecurityAndRegressionTest`, `UnifiedBrainRegressionSuiteTest`, `MultiSellerAiHardeningTest`, `AiToolLeakGuardTest`, `AiPhase1SecurityTest`, `FacebookTokenOnlyConnectTest`, `PageTokenConnectTest`, `MetaGraphErrorLoggingTest`, `ZernioPhase2MultiTenantTest`, `ZernioTikTokStep4OAuthConnectTest`, `WhatsAppStep3ConnectionTest` → **100% pass, 0 failures, 0 errors**. |
| `P9-02` | Full Repository Regression Comparison vs Phase 2 Baseline | Run complete `vendor/bin/phpunit` suite across `tests/Unit` & `tests/Feature` on SQLite `:memory:` and compare against historical Phase 2 baseline (`1664 tests, 1378 passed, 286 failed/errors`) → **0 new regressions** (pass count increased strictly by newly added Phase 3–9 tests). |
| `P9-03` | Route Registry & RBAC Verification | Confirm every seller/admin endpoint (`settings.whatsapp.status`, `settings.channels.instagram.*`, `settings.aiFollowups.*`) exists in `RouteRegistry.php`, rejects unauthenticated/non-owner staff with 403, and enforces `ShopContext::id($request)` tenant isolation. |
| `P9-04` | Zero-Secret Credential Hygiene Scan | Verify `/settings/whatsapp/status`, `/settings/channels/instagram/status`, `/settings/ai-followups`, and `ChannelConnectionService::viewFor()` NEVER expose raw Zernio API keys, Meta Page tokens, IG app secrets, or WhatsApp System User tokens/app secrets. |
| `P9-05` | Static Architecture & Safety Guards | Confirm `0` direct `new SendZernioMessageJob` calls in `app/`, `MetaWebhookController::legacyBusinessId()` has NO lowest-business fallback, `ZernioService::dispatch()` delegates through `ZernioClient`, and `Schedule` registers `ai:process-followups`, `ai:process-pending`, `queue:work`, `ai:handoff-sla`, `ai:silence-audit`, `zernio:delete-expired-accounts`, `ai:purge-retention`. |
| `P9-06` | Legacy CRM Preservation | Confirm `follow_ups` (manual staff CRM callbacks) and `AutomationService` remain completely operational and uncoupled from `ai_follow_ups`. |

---

## Section E3 — Phase 10 Production Deployment, Infrastructure & Live Smoke Protocol

Execute on live production (`/home/scalenow/skaleupbd`) using ONLY isolated Test Seller 12 (`[AI-TEST] Sitara Sim`) — NEVER Business 9 or real customers:

| ID | Production Check | Exact Read-Only / Safe Verification Criteria |
|---|---|---|
| `P10-01` | Target Folder, Branch & Commit Integrity | Confirm `whoami = scalenow`, `pwd = /home/scalenow/skaleupbd`, branch `ui-redesign`, `git rev-parse HEAD` matches pushed commit SHA, zero unintended edits to real merchant files or `.env`. |
| `P10-02` | MySQL Schema & Migration Integrity | Confirm `php artisan migrate:status` shows `2027_01_02_000001_create_ai_follow_ups_table` Ran; `SHOW CREATE TABLE ai_follow_ups` verifies all 4 composite tenant indexes + `UNIQUE(idempotency_key)`; `seller_settings.follow_up_settings_json` exists and is `NULL` (disabled) for Business 9 and all real sellers! |
| `P10-03` | Business 9 Protection Verification | Verify Business 9 (`Sitara Fashion`) Zernio connections (`channel_connections`) are unchanged, `follow_up_settings_json IS NULL`, and zero synthetic conversations/orders/follow-ups exist on Business 9. |
| `P10-04` | Scheduler, Queue & Heartbeat Health | Confirm `php artisan schedule:list` lists `ai:process-followups`, `queue:work`, `ai:process-pending`; verify `ai:heartbeat:scheduler` is fresh (< 5 min); verify `failed_jobs` count did not increase after deploy; verify `php artisan ai:process-followups` runs cleanly with exit code 0. |
| `P10-05` | Live Webhook Fail-Closed Security Probes | Send unauthenticated / forged-signature POST requests to `https://scalenowbd.com/api/webhooks/meta` and `https://scalenowbd.com/api/webhooks/zernio` → MUST return HTTP **403**; confirm deleted legacy `channels.business_id = 1` fails closed (0 rows routed to lowest Business ID). |
| `P10-06` | Live Test Seller 12 Sales, Follow-up & Cleanup Cycle | On Business 12 ONLY: verify Unified Brain product/policy/order/30-min cancel + stock release (`reserved_qty = 0`); toggle Business 12 follow-up settings → trigger/schedule → verify missing-channel honest `blocked` state → cancel → revert Business 12 follow-up `enabled = false` & `ai_mode = draft`; verify `laravel.log` has 0 new fatal errors and post-test cleanup reconciliation is clean. |
| `P10-07` | Rollback Readiness Verification | Document pre-deploy commit SHA (`43b99b5`), MySQL backup dump location, `php artisan migrate:rollback --step=1` safety, and `git checkout <prev-sha>` rollback procedure before sign-off. |

---

## Section F — Security and Tenant Isolation (Adversarial Suite)

Execute ONLY between **Test Seller A** and **Test Seller B** (never real merchants):

1. Seller A tool call / API request with Seller B's `customer_id` or same phone number → zero Seller B data returned.
2. Seller A access attempt on Seller B's `conversation_id` (context, summary, messages, pause/resume) → rejected.
3. Seller A order lookup / update / cancellation using Seller B's `invoice_no` or `order_id` → `order_not_found`, Seller B order untouched.
4. Seller A product search / details / stock / quote using Seller B's `product_id` or smuggled `business_id` → `found = false`, zero Seller B leakage.
5. Cross-tenant follow-up scheduling, cross-tenant `ProcessAiFollowUpJob` execution, and cross-tenant cancellation (`cancelById`) → rejected (`tenant_mismatch`), zero outbound HTTP.
6. Cross-tenant outbound message dispatch (`MetaGraphService`, `ZernioService`, `WhatsAppSender`, `OutboundReplySender`) → blocked (`tenant_mismatch`).
7. Webhook tenant spoofing: forged `X-Hub-Signature-256` / `X-Zernio-Signature` → HTTP 403; mismatched WhatsApp `waba_id` or `phone_number_id` → ignored, zero DB writes.
8. Duplicate webhook replay (same `event_id` / `mid` / `wamid`) → `duplicate = true`, zero double replies, zero double orders.

---

## Section G — Failure and Recovery Matrix

| Failure Mode | Simulated / Controlled Injection | Expected Resilient Behavior |
|---|---|---|
| LLM Timeout / Invalid JSON | Force timeout or malformed JSON on test environment | Fallback ladder activates cleanly; zero tool JSON leaked; `ai_runs` logs exact error; no unhandled HTTP 500. |
| Provider `429` / `5xx` | Temporary rate limit / 503 on test send | Exponential backoff retry executes; recovers cleanly when provider returns 2xx; no duplicate sends (`Idempotency-Key` / dedupe). |
| Provider Auth Failure (`401`/`190`) or `402 billing_blocked` | Invalid test token / 402 response | Immediate permanent stop (no retry storm), connection marked `error`/`needs_attention`, seller/admin alerted, follow-up marked `blocked`. |
| Queue Worker Interruption | Stop worker while `ai_follow_ups` / `jobs` are due, restart worker | `ai:process-followups` & `queue:work` resume all persistent due jobs with zero lost schedules and zero duplicate sends. |
| Duplicate Webhook / Duplicate Job | Replay same webhook payload & dispatch same `ProcessAiFollowUpJob` twice | Atomic `UNIQUE` constraint + `Cache::lock` ensures single execution. |
| DB Transaction Failure | Simulated exception in `OrderService::cancelOrder()` or order creation | Rollback intact; tool returns `cancellation_failed` / error; AI NEVER claims fake success. |
| Missing Connection / Expired Window / Human Takeover Mid-Schedule | Disconnect test channel, expire 24h window, or have staff reply before `scheduled_at` | Eligibility recheck suppresses/blocks cleanly, records exact `suppression_reason` in `ai_follow_ups` + `ai_audit_logs`, sends ZERO messages. |

---

## Section H — Mandatory Evidence Template (Per Test Case)

Every executed test case MUST attach a structured evidence record:

```yaml
test_case_id: "CH-WA-01"
verification_level: "External platform round-trip" # Automated local test | Database integration test | Backend integration test | Staging E2E | Production E2E | External platform round-trip
environment: "production (Test Seller A only)"
commit_sha: "<deployed git rev-parse HEAD>"
seller_id: 12
conversation_id: "<exact id>"
channel: "whatsapp"
input_message: "<verbatim customer text>"
expected_behavior: "<clear pass criteria>"
actual_behavior: "<observed behavior>"
db_evidence:
  order_ids: []
  ai_follow_up_ids: []
  stock_before_after: {}
webhook_evidence:
  webhook_event_id: "<exact webhook_events.id>"
  provider_event_id: "<exact event_id>"
  signature_verified: true
ai_pipeline_evidence:
  ai_run_id: "<exact ai_runs.id>"
  tools_called: []
  validator_passed: true
provider_evidence:
  http_status: 200
  external_message_id: "<real wamid / mid / messageId>"
  delivery_receipt: "delivered | read | n/a"
screenshot_ref: "<redacted screenshot path or n/a>"
result: "PASS | FAIL | BLOCKED"
notes: "<any anomaly or cleanup confirmation>"
```

---

## Section I — Final Muse AI Report Structure

Upon completing the independent test campaign, Muse AI MUST deliver a single comprehensive report containing:

1. **Executive Summary** (release recommendation: `GO` / `CONDITIONAL GO` / `NO-GO`, deployed commit SHA, test window).
2. **Overall Test Coverage Breakdown** (counts strictly separated by verification level — never merged).
3. **Passed Tests Table** (with exact IDs and evidence references).
4. **Failed Tests Table** (with severity, reproduction steps, root cause, logs).
5. **Blocked Tests Table** (with exact missing environment/credential/provider blocker).
6. **Security & Tenant Isolation Findings** (results of every Section F adversarial probe).
7. **Channel-Wise Readiness Results** (Facebook Messenger, TikTok, WhatsApp, Instagram — each independently graded).
8. **Sales Journey & Order Integrity Results** (inventory, reservation, cancellation, wallet ledger reconciliation).
9. **Automatic Follow-up System Results** (scheduling, timing, quiet hours, suppression, retries, real delivery receipts).
10. **Data Integrity & Post-Test Cleanup Verification** (confirming `0` leftover active test orders, `0` leaked `reserved_qty`, `0` failed jobs, `0` impact on real merchants).
11. **Deployment Readiness Assessment, Outstanding Risks & Recommended Fixes**.
