# WhatsApp Direct (Seller-Own-Token) Integration — Progress Checklist

- [x] Pre-Step: Pull `ui-redesign`, save `docs/prompts/WHATSAPP_PROMPT.md`, `docs/prompts/COMMON_RULES.md`, and `docs/WHATSAPP_PROGRESS.md`

## Step 0: Audit and Design (read-only; NO code, NO migrations)
- [x] 0.1 Verify every item in CURRENT STATE against codebase -> `docs/WHATSAPP_AUDIT.md`
- [x] 0.2 Verify Meta Cloud API official documentation -> `docs/WHATSAPP_META_NOTES.md`
- [x] 0.3 Write target architecture adapted to real codebase + risks -> `docs/WHATSAPP_ARCHITECTURE.md`
- [x] 0.4 Tag `whatsapp-step-0`, push, report in Bangla, ask owner for missing Step 0 answers

## Step 1: Schema, Models, Flags
- [x] 1.1 Additive guarded migrations (`whatsapp_accounts`, `whatsapp_templates`, `whatsapp_notification_log`, additive columns)
- [x] 1.2 Models with encrypted casts & hidden attributes, factories, `SchemaGuard` entries, admin audit hook
- [x] 1.3 Tests (encryption, constraints, missing-column resilience, scratch DB up/down) + Gate L

## Step 2: Webhook Endpoint
- [x] 2.1 `WhatsAppWebhookController` GET/POST, per-account signature verification, `webhook_key` lookup, `waba_id`/`phone_number_id` cross-check, `WebhookEventStore`
- [x] 2.2 Rate limits, CSRF exclusion, `whatsapp:simulate-webhook` command, queued processor stub
- [x] 2.3 Security & webhook tests + Gate L (+ Stage S deploy if commanded)

## Step 3: Connection, Credentials, Test, Token Health
- [ ] 3.1 `WhatsAppCloudClient` + `WhatsAppConnectionService` (save, 5-check test, reconnect, disconnect)
- [ ] 3.2 `whatsapp:health` daily command, status banner, daily alert
- [ ] 3.3 `WhatsAppConnectCard.jsx` in Settings > Channels + admin switch + 3-context tests + Gate L

## Step 4: Inbound (All Message Types) and Inbox
- [ ] 4.1 `WhatsAppWebhookProcessor` + `WhatsAppMessageNormalizer` + `WhatsAppMediaService` (all types, statuses, templates, quality, opt-out)
- [ ] 4.2 Inbox WhatsApp badge & filter + `ai:simulate-inbound --platform=whatsapp`
- [ ] 4.3 Full inbound & 3-context tests + Gate L

## Step 5: Outbound, Window Rules and AI Replies
- [ ] 5.1 `WhatsAppSender` + `WindowGuard` integration + AI pipeline transport + allowlist + dedupe/lock
- [ ] 5.2 Outbound, 24h window, error 190, rate limit, no-double-reply tests + Gate L (+ Stage S deploy if commanded)

## Step 6: Template Management
- [ ] 6.1 `WhatsAppTemplateService` (sync, webhook status updates, purpose & param mapping, marketing block)
- [ ] 6.2 `WhatsAppTemplatesPanel.jsx` + 3-context tests + Gate L

## Step 7: Order Update Notifications
- [ ] 7.1 `WhatsAppOrderNotifier` listener on existing order status change + idempotent `whatsapp_notification_log` + opt-in capture
- [ ] 7.2 Precondition, duplicate, flip-flop, cross-tenant, order-untouched tests + Gate L (+ Stage S deploy if commanded)

## Step 8: Seller Instruction Page
- [ ] 8.1 `/help/whatsapp-setup` page (BN/EN, 12 steps, direct Meta links from config, troubleshooting) + `whatsapp:check-links`
- [ ] 8.2 3-context tests + Gate L

## Step 9: Compliance, Security and Deletion
- [ ] 9.1 Contact deletion, Meta data-deletion, retention purges, token rotation, kill switches, admin usage view
- [ ] 9.2 Full cross-tenant attack suite + log leak scan test + Gate L

## Step 10: Evaluation and Quality Sample
- [ ] 10.1 Add 60+ WhatsApp eval cases + run fixture eval
- [ ] 10.2 Live 20-turn WhatsApp quality sample (after owner cost confirmation) -> `docs/QUALITY_SAMPLE_WHATSAPP.md`

## Step 11: Full Simulation Live Test (Stage S)
- [ ] 11.1 Deploy & run full live simulation test with owner test number & Muse

## Step 12: Runbook and Pilot Checklist
- [ ] 12.1 Write `docs/WHATSAPP_RUNBOOK.md` and `docs/WHATSAPP_PILOT_CHECKLIST.md`
