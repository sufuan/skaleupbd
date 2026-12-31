# IMPLEMENTATION_REPORT.md
## Unified AI v2 Commerce Pipeline — Implementation Report

এই ফাইলই একমাত্র রিপোর্ট। প্রতিটি ধাপ শেষে এটি আপডেট হবে।

| ধাপ | বিষয় | Status |
|---|---|---|
| ১ | সম্পূর্ণ Codebase Scan ও সমস্যা শনাক্ত | `PASSED` (Scan-only; Live DB যাচাই `BLOCKED`, নিচে দেখুন) |
| ২ | Architecture Design ও Migration Mapping | `PASSED` (Design-only; Live read-only যাচাই সম্পন্ন) |
| ৩ | Unified Core, Router, Channel Adapter | `PASSED` (Live production-এ ৪টি Channel + Duplicate + Mapping + Delivery Failure টেস্ট সফল) |
| ৪ | Brain Rules, AI Training, Knowledge | `PASSED` (Central BrainRuleEngine, ৪টি Channel-এ Rule/Priority/Actions/Q&A/Shop Rules + Live Backfill ৪৩৬ chunks) |
| ৫ | Product, Pricing, Discount, Customer Parser | `PASSED` (Single/Multi Product, Central Pricing/Discount, Zero-Price Guard, Rural Parser ও ৪-Channel Consistency) |
| ৬ | Conversation State ও Order Engine | `PASSED` (State Machine, Single Confirmation, Idempotency, Update/Cancel, Courier Lock ও Pre-existing Bug Fix) |
| ৭ | Response, Safety, Full Automation | `PASSED` (Final Safety Validator, Pause/Resume, Echo/Takeover, Abuse, Dedupe, Queue Retry ও Full Auto Guard) |
| ৮ | Live AI Test Bench | `PASSED` (Unified Dry-run, শূন্য Side Effects, ১৪টি Diagnostics, Right/Wrong Learning, UI Polish ও Live Parity) |
| ৯ | Ad Integration, Legacy Retirement | `PASSED` (Meta/TikTok Ad Context, সব Legacy ফিচার মার্জ, Zero Legacy Caller ও Production Data অক্ষত) |
| ১০ | Full Regression ও Final Verification | `PASSED` (১৬-পয়েন্ট Audit Regression, ৪ Channel + Test Bench ৫-সারফেস অভিন্নতা, `ai:health=HEALTHY` ও HTTP 200) |

---

# ধাপ ১ — সম্পূর্ণ Codebase Scan

**উদ্দেশ্য:** কোড পরিবর্তন ছাড়া বাস্তব Architecture, Execution Path, Dependency ও ঝুঁকি শনাক্ত করা।
**কোড পরিবর্তন:** নেই। শুধু এই রিপোর্ট ফাইলটি তৈরি হয়েছে।

## ১.১ প্রকল্পের পরিচিতি

- Laravel অ্যাপ। `app/Services` ৩০০+ ফাইলের মধ্যে AI সংশ্লিষ্ট মূল ফাইল:
  - `RuleBrainService.php` — **৬,৯৭৯ লাইন** (Legacy Brain)
  - `RuralAiReplyBrain.php` — **২,৮৪৫ লাইন**
  - `AiTalkerService.php` — ১,৩০১ লাইন
  - `OrderService.php` — ১,৭৮৭ লাইন
  - `RuralAddressParser.php` — ১,০০৪ লাইন
  - `NegotiationService.php` — ১৪৫ লাইন
  - `Ai/Pipeline/AiPipelineOrchestrator.php` — ১,২২০ লাইন (AI v2 / "AI-first")
  - `Ai/Pipeline/*`: `ContextBuilder`, `MessageNormalizer`, `UnderstandingService`, `HybridRetriever`, `ProductResolver`, `PolicyEngine`, `ReplyGenerator`, `ReplyValidator`, `FallbackResponder`, `HandoffService`, `OutboundReplySender`, `KnowledgeIndexer`, `SummaryUpdater`
  - `Ai/Tools/*`: `CreateOrderDraftTool` (৮৩১ লাইন), `QuoteNegotiationTool`, `UpdateOrderDetailsTool`, `SearchProductsTool` ইত্যাদি
  - `Ai/ConversationStateMachine`, `QuantityResolverService`, `ProductPackDetectorService`, `ProductVisualMatchService`, `SellerAiSettingsService`
- Channel Integration: `MetaWebhookController` (Facebook/Instagram সরাসরি), `Zernio/ZernioWebhookProcessor` (TikTok, এবং Zernio-র মাধ্যমে FB/IG/WA), `WhatsApp/WhatsAppWebhookProcessor` (WhatsApp Cloud)
- Models: `AiRule`, `AiRuleProposal`, `KnowledgeEntry`, `KnowledgeChunk`, `AiRun`, `Conversation`, `Order`, `Product`
- Tests: `tests/` এ ২৫২টি PHP ফাইল। AI-সংশ্লিষ্ট: `AiV2CommerceArchitectureTest`, `ZeroPriceAndRuralAiDefectsTest`, `TikTokOrderDraftAndPrefillDefectsTest`।
- সাম্প্রতিক Commit: `acffc46` (0 BDT reply সংশোধন), `3e8cbfa` (ai-v2 multi-seller units, quantity engine, state machine, order update/cancel)।

## ১.২ ⚠ মূল আবিষ্কার: দুটি আলাদা "v2" ধারণা ও তিনটি Flag

আপনার রিপোর্ট "AI v2" কে একটি ধরে নিয়েছিল। বাস্তবে কোডে **দুটি আলাদা জিনিস** আছে যেগুলো সহজেই গুলিয়ে যায়:

| নাম | কী | কোথায় |
|---|---|---|
| **AI-first Pipeline** | `AiPipelineOrchestrator` + `RunAiPipelineJob` + `Ai/Pipeline/*` | `seller_settings.ai_pipeline_mode` = `legacy` \| `shadow` \| `ai_first` (ডিফল্ট `legacy`: `SellerAiSettingsService.php:38`) |
| **v2 Commerce** | Pack/Unit/Quantity/State machine/Visual match foundation | `seller_settings.ai_v2_commerce_enabled` (Boolean, ডিফল্ট `false`) — **শুধু `RuralAiReplyBrain.php:112` এ পড়া হয়** |

অর্থাৎ:
- `ai_v2_commerce_enabled` শুধু **Legacy-র ভেতরের `RuralAiReplyBrain`** এর আচরণ বদলায়। এটি আলাদা Runtime নয়।
- আসল "নতুন Runtime" হলো `ai_pipeline_mode = ai_first`।
- Legacy ফিরে যাওয়ার সুইচ সরাসরি Seller-wise `PlatformSettingsController.php:287–300` এ আছে (`legacy|shadow|ai_first`)।
- তৃতীয় Flag: প্রতি Channel/Conversation-এ `ai_mode` (`off|draft|auto|full_auto`) ও `conversations.ai_mode_override`। এটি Pipeline নির্বাচন নয়, Autonomy নিয়ন্ত্রণ।

> **ধাপ ২-এ সিদ্ধান্ত লাগবে:** "AI v2 হবে একমাত্র Runtime" বলতে বাস্তবে `AiPipelineOrchestrator` পথ। `ai_v2_commerce_enabled` ফিচারগুলো (QuantityResolver, StateMachine, PackDetector) Pipeline-এ আনতে হবে, কারণ এখন সেগুলো Legacy `RuralAiReplyBrain` এর অধীনে।

## ১.৩ বাস্তব Message Flow (প্রতিটি Channel)

### সাধারণ ধারা
```
Webhook → (Channel Handler) → RuleBrainService::storeIncoming()
   ├─ ChatMessage সংরক্ষণ, StageService::noteInbound
   └─ AiPipelineOrchestrator::dispatchIfEnabled()   [RuleBrainService.php:5015–5020]
         ├─ mode = legacy  → কিছুই না (return false)
         └─ mode = shadow/ai_first → RunAiPipelineJob (debounce 5–10s)

আলাদাভাবে (Legacy পথ): ProcessAiReplyJob::dispatch → RuleBrainService::processPending()
         └─ ai_first হলে দুই জায়গাতেই return (ProcessAiReplyJob.php:53, RuleBrainService.php:5046)
```
- **Legacy shop:** `RuleBrainService::processPending` → (`handleMessage` ধরণের পথ) → `RuralAiReplyBrain::shouldHandle()` সত্য হলে `RuralAiReplyBrain::handle()` (`RuleBrainService.php:5186`), নইলে `RuleBrainService`-র নিজস্ব Rule/Intent/Talker।
- **ai_first shop:** `RunAiPipelineJob` → `AiPipelineOrchestrator::runForConversation()` → PolicyEngine → ReplyGenerator → ReplyValidator → FallbackResponder → OutboundReplySender।

### Channel ভিত্তিক
| Channel | Entry | Store | কোন Brain চালায় |
|---|---|---|---|
| Facebook/Messenger/Instagram (Meta সরাসরি) | `MetaWebhookController` (`ProcessAiReplyJob::dispatch` লাইন 476, 715; `ai_first` চেক লাইন 461) | `RuleBrainService::storeIncoming` | Mode অনুযায়ী Legacy অথবা Pipeline |
| TikTok (ও Zernio-র FB/IG) | `ZernioWebhookController` → `ProcessZernioWebhookJob` → `ZernioWebhookProcessor` (`ProcessAiReplyJob::dispatch` লাইন 705) | Processor নিজে + `RuleBrainService` ইনজেক্টেড | Mode অনুযায়ী; Legacy হলে **TikTok সবসময় `RuralAiReplyBrain`** (`shouldHandle()` এ `channel==='tiktok'` → `true`, লাইন 59) |
| WhatsApp | `WhatsAppWebhookController` → `ProcessWhatsAppWebhookJob` → `WhatsAppWebhookProcessor` (লাইন 225) | `RuleBrainService::storeIncoming` | Mode অনুযায়ী; Legacy হলে `RuleBrainService` (+ rural শর্ত মিললে `RuralAiReplyBrain`) |
| Comments | `CommentsController` → `RuleBrainService::handleComment` | — | সবসময় Legacy (Pipeline-এ নেই) |
| Image/Voice | `ProcessMediaMessageJob`, `ProcessVoiceMessageJob` | — | Legacy Job; `ai_first` না হলে চলে। `ai_first` হলে Pipeline-এর `MessageNormalizer` Media সামলায় |
| Storefront AI | `StorefrontAiController` | — | আলাদা (যাচাই বাকি) |

## ১.৪ বর্তমান Execution Engine তালিকা (বাস্তব)

| # | Engine | ভূমিকা | কে ডাকে |
|---|---|---|---|
| 1 | `RuleBrainService` (৬.৯k লাইন) | Intent/Rule/Product/Order/Name-Address Parsing/Negotiation, সবকিছু একসাথে | Meta/Zernio/WhatsApp Job, `MessagesController`, `PlatformSettingsController`, `SettingsController`, `PolicyEngine` (শুধু constants `INTENTS`) |
| 2 | `RuralAiReplyBrain` (২.৮k লাইন) | TikTok ও গ্রামীণ/অস্পষ্ট ঠিকানা/প্রোফেনিটি/emoji, নিজস্ব রেট/Order Draft | **শুধু** `RuleBrainService.php:5186` |
| 3 | `AiPipelineOrchestrator` | নতুন AI-first, Tool-calling, Retrieval | `RuleBrainService::storeIncoming`, `RunAiPipelineJob` |
| 4 | `SettingsController::testTraining` | Test Bench — নিজস্ব Q&A/Rule Matching | `POST /settings/ai-training/test` (`routes/web.php:614`) |
| 5 | `AiTalkerService` | Legacy-তে LLM Phrasing; `AiTalkerService.php:1273` এ নিজেও `ai_pipeline_mode` পড়ে | `RuleBrainService`, `RuralAiReplyBrain`, `ProcessVoiceMessageJob`, Test Bench |

> আপনার রিপোর্টের "Channel অনুযায়ী Brain নির্বাচন" বাস্তবে আরও সূক্ষ্ম: Brain নির্বাচন **Seller-এর Pipeline Mode + Channel + Message-এর ধরণ** তিনটির উপর নির্ভর করে।

## ১.৫ আপনার তালিকার Component যাচাই

| Component | উপস্থিত? | বাস্তব অবস্থা |
|---|---|---|
| `RuleBrainService` | হ্যাঁ | Monolith। Brain Rules (`matchRule`, `buildReply`), Saved Q&A, Parsing, Order, সবই এখানে |
| `RuralAiReplyBrain` | হ্যাঁ | শুধু `RuleBrainService` থেকে ডাকা হয়, স্বাধীন Entry নেই |
| `AiPipelineOrchestrator` | হ্যাঁ | পরিপক্ক Foundation; ডিফল্ট `legacy` তাই নিষ্ক্রিয় |
| `AiTalkerService` | হ্যাঁ | Legacy-র Phrasing; Test Bench-ও ব্যবহার করে |
| `OrderService` | হ্যাঁ | Order তৈরি/সম্পাদনা; `RuralAddressParser` ব্যবহার করে (লাইন 480, 1595) |
| `NegotiationService` | হ্যাঁ | ছোট (১৪৫ লাইন)। Pipeline-এ `QuoteNegotiationTool` এটির **Logic নকল (mirror) করে** (লাইন 93) — Duplicate |
| `SellerAiSettingsService` | হ্যাঁ | Pipeline Mode ও `ai_v2_commerce_enabled` Gate |
| `SettingsController` | হ্যাঁ | ২,৪৩৩ লাইন; `testTraining`(2125), `teachTraining`(2174) |
| `AiTrainingPanel` | **Backend-এ নেই**; Frontend (resources/js) যাচাই ধাপ ৮ এ | — |
| `RuralAddressParser` | হ্যাঁ | `RuleBrainService`, `OrderService`, `CreateOrderDraftTool`, `MessagesController`, `OrderController` ব্যবহার করে। **Pipeline `ProductResolver`/Orchestrator সরাসরি ব্যবহার করে না** (শুধু Tool এর মাধ্যমে) |
| `KnowledgeEntry` | হ্যাঁ | Saved Q&A; `KnowledgeIndexer` এটাকে `knowledge_chunks`-এ ইনডেক্স করে (Pipeline-এর `HybridRetriever` ব্যবহার) |
| `AiRule` / `ai_rules` | হ্যাঁ | Legacy `matchRule` সরাসরি; Pipeline-এ শুধু ইনডেক্সড Chunk (শর্ত: active + `reply_template` আছে — `KnowledgeIndexer.php:181`) |
| `AiRuleProposal` | হ্যাঁ (Model ৮ লাইন) | ব্যবহারের পথ ধাপ ৪ এ যাচাই হবে |
| `seller_settings` | হ্যাঁ | |
| `ai_runs` | হ্যাঁ | Pipeline-এর Log/Trace; Legacy লেখে না |

## ১.৬ নিশ্চিত সমস্যা (কোড থেকে প্রমাণিত)

### সমস্যা A — Test Bench ≠ Live (নিশ্চিত)
`SettingsController::testTraining` (লাইন 2125–2162):
- নিজস্ব সরল Q&A ম্যাচ: `KnowledgeEntry` এর Title-র ৩+ অক্ষরের শব্দ মিললে (score ≥ ২) উত্তর।
- নইলে `RuleBrainService::matchRule` + `buildReply`।
- `AiTalkerService::phrase` দিয়ে Phrasing।
- **Pipeline কখনো চলে না**: Intent, Product, Quantity, Order Decision, State, Validator, Ledger কিছুই নেই। Right/Wrong ও "Teach" (`teachTraining`) শুধু `KnowledgeEntry` তৈরি করে — Rule/Product/Price Correction আলাদা করা হয় না।
- `if (false) { } else {` — Dead Code (লাইন 2131)।

### সমস্যা B — Shop Rules Key Mismatch (নিশ্চিত)
- Seller UI সংরক্ষণ করে: `"ai.{biz}.training"` → `['shop_rules']` (`SettingsController.php:2013, 2037, 2049`) এবং `AiTalkerService.php:1422–1423` একই Key থেকে পড়ে।
- `RuralAiReplyBrain.php:2526` পড়ে: `"ai.{biz}.shop_rules"` / `'ai.shop_rules'` — **ভিন্ন Key**।
- ফল: Seller-এর Shop Rules TikTok-এর `RuralAiReplyBrain` সম্ভবত পায় না। (সরাসরি Runtime তথ্য পরীক্ষা DB না থাকায় ধাপ ৪ এ হবে।)

### সমস্যা C — Brain Rules Pipeline-এ সীমিত
- Legacy: `AiRule` → `matchRule` (Action: answer/draft/handover/hide) সরাসরি।
- Pipeline: `AiRule` কে `knowledge_chunks` এ ঢুকিয়ে Retrieval করে — অর্থাৎ Rule **Action/Priority/Handover/Hide অ্যাকশন হিসেবে নয়, Retrieval Text হিসেবে** ব্যবহৃত। Priority/Hide/Handover-এর Deterministic প্রয়োগ Pipeline-এ আছে কি না ধাপ ৪ এ বিস্তারিত যাচাই হবে। `PolicyEngine` শুধু `RuleBrainService::INTENTS` Constant (spam/abuse/wholesale) ধার করে।

### সমস্যা D — Duplicate Logic
| দায়িত্ব | যেসব জায়গায় আছে |
|---|---|
| Negotiation/Discount | `NegotiationService`; `QuoteNegotiationTool` (Mirror); `RuleBrainService`; `RuralAiReplyBrain` (`isBargainQuery`) |
| Address/Name Parsing | `RuralAddressParser` (প্রধান); `RuleBrainService` (≥৬ জায়গা: 2892, 3201, 3441, 3613, 4536); `CreateOrderDraftTool`; `MessageNormalizer` |
| Product Detection | `RuleBrainService::productFor`; `RuralAiReplyBrain`; Pipeline `ProductResolver`; `ProductVisualMatchService`; `ImageMatchService` |
| Quantity | `QuantityResolverService` (v2); `RuleBrainService`; `RuralAiReplyBrain` |
| Order তৈরি | `OrderService`; `CreateOrderDraftTool`; `RuleBrainService`; Manual `OrderController` |
| Zero-price/Money Guard | `RuleBrainService::moneyCheck`; `RuralAiReplyBrain::containsZeroPrice`; Pipeline `ReplyValidator` |
| Human takeover pause | `RuralAiReplyBrain` (v2 flag সহ, `config/ai_commerce.php` 30 মিনিট); Pipeline `PolicyEngine` (recent human reply) |

### সমস্যা E — Legacy-র কিছু Path Pipeline-এ নেই
- **Comment Reply** (`handleComment`) শুধু Legacy।
- `ProcessMediaMessageJob`, `ProcessVoiceMessageJob` Legacy Job; `ai_first` এ `WhatsAppWebhookProcessor` এগুলো এড়িয়ে যায় (লাইন 226, 229) — কিন্তু Meta/Zernio Path যাচাই বাকি।
- `AiTalkerService.php:1273` ও `MessagesController` (লাইন ~737) Mode অনুযায়ী আলাদা আচরণ করে।
- Legacy Mode **হঠাৎ Delete করলে** Comment Reply, Media/Voice জব এবং `MessagesController` এর `RuleBrainService`/`NegotiationService` ডিপেন্ডেন্সি ভেঙে যাবে।

### সমস্যা F — Ad Referral
- Meta: `MetaWebhookController:445–458` শুধু `ref=product:ID` Regex দিয়ে Product ঠিক করে ও `referral` Meta সংরক্ষণ করে।
- Pipeline: `MessageNormalizer.php:577–600` `referral.ad_id`, `ads_context_data.post_id`/`post_id` পড়ে ও `products.post_ids` / `context_sources` এর সাথে মেলায়।
- Zernio: `referral.received` ইভেন্ট হ্যান্ডলার আছে (`handleReferral`) — Payload-এর কী কী Field TikTok দেয় তা Live Payload ছাড়া নিশ্চিত নয়। **TikTok Ad Referral সমর্থন যাচাই বাকি (ধাপ ৯)**।
- Campaign ID/Creative: সরাসরি Conversation-এ বহনের প্রমাণ এখনও পাইনি; `ad_campaigns`/`AdCampaign` Model আছে (Attribution), যাচাই ধাপ ৯।

### সমস্যা G — Hidden Legacy Dependency (ঝুঁকি)
`PolicyEngine` (Pipeline-এর অংশ!) `RuleBrainService::INTENTS` Constant ব্যবহার করে। Legacy Class সরালে Pipeline ভাঙবে। আগে Constant স্থানান্তর করতে হবে।

## ১.৭ আপনার ১৪৫-Audit সমস্যা বনাম কোডে বর্তমান সুরক্ষা (সারাংশ)
Git History থেকে সাম্প্রতিক অনেক Fix দেখা যায় (Zero price, name guard, Defects 9–12)। কিন্তু অধিকাংশ Fix **Legacy পথে (`RuralAiReplyBrain`/`RuleBrainService`)**। Pipeline-এ আছে কি না ধাপ ৫–৭ এ ও ধাপ ১০ এ Test দিয়ে যাচাই হবে। আমি এই ধাপে "Fixed" মেনে নিইনি।

## ১.৮ Migration Risk — যে Logic হারানোর ঝুঁকি আছে
1. `RuralAiReplyBrain`: Abuse/Profanity নীরব Handover, emoji-only, impatience, ৫-ফিল্ড ঠিকানা সংগ্রহ, Image Confirm Gate, Human Takeover Pause, Zero-price Guard।
2. `RuleBrainService`: Brain Rule Matching/Priority, Saved Q&A, Original Photo Request, Working Hours (`applyWorkingHours`), Comment Reply, Burst Debounce, Name/Address Capture, Order Confirm।
3. `ProcessMediaMessageJob`/`ProcessVoiceMessageJob`: Image Match, Voice Transcribe।
4. `QuantityResolverService`/`ConversationStateMachine`/`ProductPackDetectorService` (v2 Flag-এর পিছনে) — এগুলো Pipeline-এ সংযুক্ত নয়।
5. `RuleBrainService::INTENTS` — `PolicyEngine` নির্ভর।

## ১.৯ Live Verification — অবস্থা

| যাচাই | ফল | কারণ |
|---|---|---|
| Source Scan | সম্পন্ন | — |
| Database (Seller Mode, Rule সংখ্যা, Channel Conversation) | **`BLOCKED`** | `php artisan tinker` এ MySQL `127.0.0.1:3306` সংযোগ প্রত্যাখ্যান (`scaleupbd_latest`)। Laragon-এর MySQL চালু নেই |
| Live ওয়েবসাইটে Channel Entry Point ও Integration Status | **`BLOCKED`** | এই পরিবেশে Live URL/Credential দেওয়া হয়নি; আমি অনুমান করে "সফল" বলছি না |
| Automated Test চালানো | **করা হয়নি** | এই ধাপে কোড পরিবর্তন নেই; DB ছাড়া Feature Test চলবে না |

> `PASSED` অর্থ: Scan-এর যাচাই-শর্তগুলো (Channel Flow, Hidden Path, Test Bench Logic, v2 কোথায় সক্রিয়, ঝুঁকি) সব কোড থেকে উত্তর পাওয়া গেছে। কোন Seller আসলে `ai_first` এ আছে সেটি Runtime তথ্য, যা DB চালু হলে ধাপ ২ এর শুরুতে যাচাই হবে।

## ১.১০ ধাপ ২ শুরুর আগে আমার প্রয়োজন
1. Laragon-এ MySQL চালু করা (অথবা Live সার্ভারের Read-only DB/URL)।
2. Live URL ও Test Seller/Test Account কোনটি ব্যবহার হবে।
3. সিদ্ধান্ত: Comment Reply, Media/Voice Job কি Pipeline-এ আনা হবে (আমার সুপারিশ: হ্যাঁ, ধাপ ২ Mapping-এ অন্তর্ভুক্ত)।

## ১.১১ পরবর্তী ধাপ
ধাপ ২ — প্রতিটি Component-এর Migration Map (Preserve/Reuse/Refactor/Migrate/Remove), Caller-Dependency যাচাই, `PolicyEngine→RuleBrainService::INTENTS` নির্ভরতা সমাধান পরিকল্পনা।

> UI Design: এই ধাপে কোনো UI পরিবর্তন করা হয়নি। পরবর্তী ধাপগুলোতেও বিদ্যমান UI কাঠামো অপরিবর্তিত রেখে শুধু পালিশ/উন্নতি করা হবে।

---

# ধাপ ২ — Unified Architecture Design ও Migration Mapping

**উদ্দেশ্য:** ধাপ ১-এর Scan ও Live Production তথ্য মিলিয়ে চূড়ান্ত Architecture ও Migration Map নির্ধারণ।
**কোড/DB/Config পরিবর্তন:** কোথাও নেই (Local ও Live দুই জায়গাতেই)। Live-এ শুধু Read-only Query চালানো হয়েছে; কোনো Customer-এর বার্তা/নাম/ফোন পড়া হয়নি, শুধু Aggregate সংখ্যা।

## ২.১ Live Server সংযোগ ও যাচাই

| যাচাই | ফল |
|---|---|
| SSH (`scalenow@cpanel.scalenowbd.com:22`, ED25519 key) | **সফল** (Owner-অনুমোদিত `StrictHostKeyChecking=accept-new`; পুরোনো entry ছিল না) |
| `pwd` / `ls` | `/home/scalenow/skaleupbd` — `app, artisan, bootstrap, config, database, routes, vendor, tests...` সঠিক Live ফোল্ডার |
| Live Git HEAD | `acffc46` — **Local-এর সাথে হুবহু এক**; তাই ধাপ ১-এর Scan Live কোডের সমান |
| Live কাজের Tree | শুধু Untracked: `.env.bak-smtp`, `public/.user.ini`, `public/ojaado/`, `public/php.ini` (Tracked ফাইলে কোনো পরিবর্তন নেই) |
| `APP_ENV` / Queue | `production` / `database` |

> ⚠ `.env.bak-smtp` Live-এর Web Root-এর বাইরে (প্রজেক্ট রুটে) আছে — `public/`-এ নয়, তাই সরাসরি Web-এ পাওয়া যাবে না; তবু SMTP Credential থাকতে পারে, পরে সরানোর পরামর্শ।

## ২.২ 🔴 Live Production-এর বাস্তব চিত্র (ধাপ ১-এর `BLOCKED` অংশ এখন যাচাই হয়েছে)

| তথ্য | মান | অর্থ |
|---|---|---|
| `seller_settings` সারি | ৩টি (সবাই `ai_pipeline_mode = legacy`) | **কোনো Seller `ai_first`/`shadow`-এ নেই** |
| `ai_v2_commerce_enabled` | ১ জনের `1`, ২ জনের `0` | v2 Commerce শুধু ১ জন Seller-এর Legacy-এর ভেতরে চালু |
| `ai_runs` | **০ সারি** | **AI v2 Pipeline Production-এ কখনো একবারও চলেনি** |
| `knowledge_chunks` | **০** | Pipeline-এর Retrieval Index খালি — Index করা হয়নি |
| `conversations` | TikTok **১৪৯**, Facebook ১ | Instagram/WhatsApp-এ Live Conversation ০ |
| `ai_rules` | ৩৯২ | বিদ্যমান Rules (Legacy ব্যবহার করে) |
| `ai_rule_proposals` | ০ | Rule Proposal Feature Production-এ অব্যবহৃত |
| `knowledge_entries` (Saved Q&A) | ১ | প্রায় খালি |
| `businesses` | ৭ | |
| `settings`: `ai.*.training` Key | ১টি | Seller Training/Shop Rules এখানে সংরক্ষিত |
| `settings`: `ai.*.shop_rules` Key | **০টি** | ✅ **Key Mismatch নিশ্চিত**: `RuralAiReplyBrain` যে Key পড়ে (`ai.{biz}.shop_rules`) সেটি Live-এ কখনো তৈরিই হয়নি, তাই TikTok Brain Seller-এর Shop Rules **কখনো পায়নি** |
| Ad টেবিল | `ad_campaigns`, `context_sources` | Attribution কাঠামো আছে; `ai_context_sources` নেই |

### এর ফলে বাধ্যতামূলক সিদ্ধান্তের উপর প্রভাব
আপনার নির্দেশ: "Legacy এখনই বাদ, AI v2 একমাত্র Runtime"। কিন্তু Production বাস্তবতা:
- **Pipeline-এর Production Track Record শূন্য** (০ run, Index খালি)। ১৪৯ TikTok Conversation এখনো পুরোপুরি Legacy দিয়ে চলছে।
- তাই "Legacy এখনই Switch Off" করলে সেই মুহূর্তে একটি **অপরীক্ষিত** Engine-এ সব Customer চলে যাবে।

**সুপারিশকৃত সমাধান (সাত দিন অপেক্ষা ছাড়াই, ঝুঁকি কমিয়ে):**
1. কোনো Calendar অপেক্ষা নয়। Legacy বন্ধের শর্ত হবে **Test-ভিত্তিক Gate**: ধাপ ৩–৮ এর Live Test সব `PASSED` + ধাপ ১০ Regression `PASSED`।
2. টেস্ট চলাকালীন Pipeline-কে **Simulation পরিবেশে** (`/home/scalenow/simulation`) ও Test Seller-এ চালানো হবে — বাস্তব Customer ঝুঁকিতে নয়।
3. Gate পাস হলেই একসাথে **সব Seller `ai_first`** ও Legacy Independent Path বন্ধ (ধাপ ৯)।
4. আপনার অনুমতি লাগবে ধাপ ৯-এ Production Switch-এর আগে (কারণ এটি বাস্তব Customer-এর Reply বদলাবে)।

> এটি আপনার "সাত দিন অপেক্ষা নেই" নির্দেশ লঙ্ঘন করে না; এটি অপেক্ষা নয়, পরীক্ষা-ভিত্তিক Gate।

## ২.৩ বর্তমান Architecture (যাচাইকৃত)

```mermaid
flowchart TD
    TT[TikTok via Zernio] --> ZP[ZernioWebhookProcessor]
    FB[Facebook/IG Meta] --> MW[MetaWebhookController]
    WA[WhatsApp Cloud] --> WP[WhatsAppWebhookProcessor]
    ZP --> SI[RuleBrainService::storeIncoming]
    MW --> SI
    WP --> SI
    SI --> D{ai_pipeline_mode}
    D -->|legacy - Live এ ৩/৩ Seller| PJ[ProcessAiReplyJob]
    D -->|shadow/ai_first - Live এ ০| RJ[RunAiPipelineJob]
    PJ --> RB[RuleBrainService::processPending]
    RB --> RS{TikTok বা rural শর্ত?}
    RS -->|হ্যাঁ| RR[RuralAiReplyBrain]
    RS -->|না| RBL[RuleBrainService নিজস্ব Logic]
    RJ --> AO[AiPipelineOrchestrator]
    TB[Test Bench testTraining] --> TM[নিজস্ব Q&A + matchRule]
    CM[Comments] --> HC[RuleBrainService::handleComment]
    MV[Media/Voice Jobs] --> RB
```

## ২.৪ লক্ষ্য (Target) Architecture

```mermaid
flowchart TD
    TT[TikTok Adapter] --> N
    FB[Facebook/Messenger Adapter] --> N
    IG[Instagram Adapter] --> N
    WA[WhatsApp Adapter] --> N
    CM[Comment Adapter] --> N
    TB[Test Bench dry-run] --> N
    N[Event Normalizer + Dedup<br/>MessageNormalizer, WebhookEventStore] --> Q[RunAiPipelineJob]
    Q --> AO[AiPipelineOrchestrator - একমাত্র Runtime]
    AO --> CB[ContextBuilder + Ad Context]
    CB --> BR[Brain Rules Engine - AiRule deterministic]
    BR --> KR[Knowledge Resolver - Training, ShopRules, Q&A, Chunks]
    KR --> UN[UnderstandingService Intent]
    UN --> PR[ProductResolver]
    PR --> CP[Customer Info Parser - RuralAddressParser]
    CP --> PE[Pricing Engine - Negotiation + Guards]
    PE --> SM[ConversationStateMachine]
    SM --> OD[Order Decision - OrderService]
    OD --> RG[ReplyGenerator]
    RG --> RV[ReplyValidator - Safety]
    RV --> OS[OutboundReplySender via Adapter]
```

## ২.৫ Foundation সিদ্ধান্ত

| প্রশ্ন | সিদ্ধান্ত | কারণ (কোড-ভিত্তিক) |
|---|---|---|
| Foundation কোনটি? | **`AiPipelineOrchestrator` ও `Ai/Pipeline/*`** | ইতিমধ্যে ContextBuilder, PolicyEngine, ReplyValidator, FallbackResponder, HandoffService, Debounce/Lock/Unique Job, `ai_runs` Trace আছে। নতুন Orchestrator বানানো হবে না |
| Channel Adapter কোথায়? | বিদ্যমান: `MetaWebhookController`, `ZernioWebhookProcessor`, `WhatsAppWebhookProcessor` + `MessageNormalizer`। নতুন Adapter Class বানাব না; এগুলো থেকে Business Logic সরিয়ে পাতলা করব | নতুন Service না বানানোর নির্দেশ |
| Context Router | `ContextBuilder` + `SellerAiSettingsService` (Pipeline Mode Gate সরিয়ে একক পথ) | Brain নির্বাচন নয়, Context সংগ্রহ |
| `RuleBrainService::storeIncoming` | **শুধু Intake** (সংরক্ষণ + Dispatch) হিসেবে থাকবে; Reply Logic Migrate | সবাই এটি ডাকে |
| `ai_v2_commerce_enabled` | Pipeline-এ **সবসময় চালু** ধরা হবে; Flag পরে সরানো | এটি আলাদা Runtime নয় |
| `ai_pipeline_mode` | `ai_first` একমাত্র মান; `legacy` মান বাতিল; `shadow` শুধু Pre-activation Test-এর জন্য ধাপ ১০ পর্যন্ত | |
| Test Bench | `AiPipelineOrchestrator`-এ **Dry-run Flag** (নতুন Class নয়) | ধাপ ৮ |

## ২.৬ Migration Map (Component ওয়ারি)

Action: **P**=Preserve, **R**=Reuse, **F**=Refactor, **M**=Migrate Logic, **X**=Remove (শেষ ধাপে)।

| Component | বাস্তব দায়িত্ব | নতুন অবস্থান | Action | Caller/Dependency | Regression ঝুঁকি |
|---|---|---|---|---|---|
| `AiPipelineOrchestrator` | AI-first Run, Lock, Debounce | **Unified Core** | R+F (Legacy-gate সরানো, Dry-run যোগ) | `RuleBrainService::storeIncoming`, `RunAiPipelineJob` | মাঝারি — Production-এ অপরীক্ষিত |
| `RunAiPipelineJob` | Queue Unique Job | একমাত্র Reply Job | P | Orchestrator | নিম্ন |
| `RuleBrainService` (৬.৯k) | সবকিছু | ১) Intake (`storeIncoming`) → P ২) Brain-Rule `matchRule/buildReply` → **Brain Rules Engine**-এ M ৩) Parsing/Order-confirm/Working-hours/Burst → Pipeline-এ M ৪) Comment Reply → Pipeline Comment পথে M ৫) বাকি Reply Path → X | M, X | Meta/Zernio/WA/Job/`MessagesController`/`PlatformSettings`/`SettingsController`/`PolicyEngine`(INTENTS) | **উচ্চ** |
| `RuleBrainService::INTENTS` | Spam/Abuse/Wholesale Keyword | ছোট Config/Class-এ সরানো | M | `PolicyEngine` | নিম্ন; **Legacy সরানোর পূর্বশর্ত** |
| `RuralAiReplyBrain` (২.৮k) | Abuse silent flag, emoji, rural Address, Image-confirm, Human-pause, Zero-price | `PolicyEngine` (Abuse/Pause), `MessageNormalizer`/`UnderstandingService` (emoji/Intent), Parser (Address), `ReplyValidator` (Zero-price) | M, X | শুধু `RuleBrainService:5186` | **উচ্চ** |
| `PolicyEngine` | Pre-LLM Guard | Safety-এর প্রথম স্তর; `RuralAiReplyBrain` Guard যুক্ত হবে | R+F | Orchestrator | মাঝারি |
| `ProductResolver` | Product Match | **একমাত্র Product Resolver**; `RuleBrainService::productFor`, `RuralAiReplyBrain` Detection, `ProductVisualMatchService`, `ProductPackDetector` সংযুক্ত | R+F, M | Orchestrator | মাঝারি |
| `QuantityResolverService` / `ProductPackDetectorService` | Quantity/Pack | Pipeline-এ সংযুক্ত | R | বর্তমানে শুধু v2 Legacy | মাঝারি |
| `NegotiationService` | Discount/Floor/Ladder | **একমাত্র Pricing/Discount Source**; `QuoteNegotiationTool`-এর Mirror Logic বাতিল, সরাসরি Service ব্যবহার | P, F | `MessagesController`, Settings, `GetDeliveryInfoTool`, `QuoteNegotiationTool` | মাঝারি |
| `ReplyValidator` + `RuleBrainService::moneyCheck` + `containsZeroPrice` | Money/Zero-price Guard | `ReplyValidator`-এ Consolidate | M | Validator | মাঝারি |
| `RuralAddressParser` | Name/Address Parse | **একমাত্র Parser**; `RuleBrainService`-এর ৫টি Inline Parsing ও Normalizer-এর Duplicate সরানো | P, F | Order/Tool/Controllers | মাঝারি |
| `ConversationStateMachine` + `conversations.commerce_state` | State | Orchestrator-এ সংযুক্ত; `StageService` Mapping | R+F | বর্তমানে Legacy v2 | মাঝারি |
| `OrderService` | Transaction/Idempotency | **Authoritative Order Path** | P | `CreateOrderDraftTool`, Controllers | নিম্ন (সংরক্ষণ) |
| `CreateOrderDraftTool`, `UpdateOrderDetailsTool` | Pipeline-এর Order Tool | `OrderService`-এর ওপর পাতলা | R+F | ToolRegistry | মাঝারি |
| `AiRule` + `ai_rules` (৩৯২) | Brain Rules | Deterministic **Brain Rules Engine** (Priority/Action/Template) Pipeline-এর `PolicyEngine`/আগে | M (Data অপরিবর্তিত) | | **উচ্চ** — Priority/Hide/Handover Semantics অবশ্যই সমান |
| `AiRuleProposal` | Proposal | Test Bench Correction-এর সাথে | R | (০ সারি) | নিম্ন |
| `KnowledgeEntry` (১) + Training(১) + Shop Rules | Q&A, Seller Training | **Knowledge Resolver** (`HybridRetriever` + Deterministic Exact Q&A + Training Key একীকরণ) | M | | মাঝারি |
| `KnowledgeIndexer` / `knowledge_chunks` (০) | Index | চালু করা (Backfill) ও Observer নিশ্চিত | R | `AiKnowledgeReindexObserver`, `ReindexSellerKnowledgeJob` | নিম্ন |
| `AiTalkerService` | Legacy Phrasing | Pipeline `ReplyGenerator`-এ Phrasing/Style একত্র; Training Read একটি Key-তে | M, X | Legacy, Test Bench, VoiceJob | মাঝারি |
| `SellerAiSettingsService` | Mode Gate | Gate সরল (শুধু Enabled/Disabled/Pause) | F | বহু | মাঝারি |
| `SettingsController::testTraining/teachTraining` | Test Bench | Pipeline Dry-run-এ রূপান্তর; Teach → Correction Type অনুযায়ী Layer | F | `routes/web.php:614–615`, UI | মাঝারি |
| `ProcessAiReplyJob`, `processPending`, `ai:process-pending` Sweep | Legacy Debounce/Burst | Pipeline-এর Debounce-এ রূপান্তর, শেষে | X | Meta, Zernio | মাঝারি |
| `ProcessMediaMessageJob`, `ProcessVoiceMessageJob` | Image/Voice | `MessageNormalizer` (ইতিমধ্যে Media সামলায়) + Parity Test, পরে | M, X | WhatsApp/Meta | মাঝারি |
| `handleComment` (`CommentsController`, Zernio Comment) | Comment Reply | Pipeline-এ Comment Adapter (বা সীমিত Rule পথ) | M | | মাঝারি |
| `AiPipelineOrchestrator::dispatchIfEnabled` | Mode Gate | সব Channel-এ বিনা শর্তে Dispatch | F | `storeIncoming` | নিম্ন |
| `ai_runs` | Trace | বজায়; Decision Trace UI-তে | P | | নিম্ন |
| Ad: `MessageNormalizer` Referral + `context_sources`/`ad_campaigns` | Ad Context | `ContextBuilder`-এ; Meta Regex `ref=product:ID` Normalizer-এ একীভূত | R, M | `MetaWebhookController:445` | মাঝারি |

## ২.৭ চিহ্নিত "হারানোর ঝুঁকি"-র সমাধান নকশা

| Legacy Capability | Pipeline-এ কোথায় আনা হবে | Parity Test ধাপ |
|---|---|---|
| Abuse → নীরব Handover | `PolicyEngine` | ৭ |
| Human-takeover Pause (৩০ মি) | `PolicyEngine` (ইতিমধ্যে "recent human reply") — Config একীভূত | ৭ |
| Zero-price/Money Guard | `ReplyValidator` | ৫, ৭ |
| ৫-ফিল্ড/Rural ঠিকানা সংগ্রহ | Parser + State Machine | ৫, ৬ |
| Image-confirm Gate | `ProductVisualMatchService` + State | ৫ |
| Working Hours | `PolicyEngine` | ৭ |
| Brain Rule Priority/Hide/Handover | Brain Rules Engine | ৪ |
| Burst Debounce | `RunAiPipelineJob` (Unique + Debounce — আছে) | ৩ |
| Original Photo Request | Intent + Tool | ৫ |
| Comment Reply | Comment Adapter | ৩ |

## ২.৮ নতুন Class তৈরি — সিদ্ধান্ত
কোনো নতুন Orchestrator/Brain বানানো হবে না। সম্ভাব্য ছোট সংযোজন (যদি ধাপ ৪/৫-এ প্রমাণিত প্রয়োজন হয়): ১) Brain Rule Evaluator (Pipeline-এর `PolicyEngine`-এর ভেতরের Method হিসেবে আগে চেষ্টা), ২) `Pricing` Facade সম্ভবত `NegotiationService`-এর Method যোগ করে। Class বানালে যুক্তি রিপোর্টে লেখা হবে।

## ২.৯ Database/Config সংরক্ষণ নীতি
- কোনো Data Delete নয়; `ai_rules` (৩৯২), Training, Conversation (১৫০), Order সব অক্ষত।
- Shop Rules Key: **Authoritative = `ai.{biz}.training['shop_rules']`** (Live-এ এটাই সংরক্ষিত; Live-এ ভুল Key-তে শূন্য ডাটা, তাই Migration-এ কিছু হারানোর নেই)।
- `knowledge_chunks` ০ → ধাপ ৪-এ Backfill Command (`BackfillAiKnowledge` আছে)।
- Schema Migration লাগলে শুধু Additive।

## ২.১০ ধাপ-ভিত্তিক Gate (সংশোধিত)
- ধাপ ৩–৮: **Local + Simulation পরিবেশে** Pipeline চালিয়ে Test (Production Customer অপরিবর্তিত)। প্রতিটি ধাপে Live Server-এ Read-only/Non-customer যাচাই।
- ধাপ ৯: Gate পাস হলে (এবং আপনার চূড়ান্ত অনুমতিতে) Production Switch + Legacy Independent Path অপসারণ।
- ধাপ ১০: Production-এ Full Regression।

## ২.১১ ধাপ ২-এর Test ও ফলাফল

| Test | প্রত্যাশিত | বাস্তব | ফল |
|---|---|---|---|
| Local কোড vs Live কোড এক কি না | HEAD সমান | `acffc46` উভয়ে | ✅ |
| বাস্তব Caller ম্যাপ Migration Map-এর সাথে মিলছে | সব Caller তালিকাভুক্ত | `RuleBrainService`/`RuralAiReplyBrain`/`ProcessAiReplyJob`/Zernio/Meta/WA/Settings/PlatformSettings/PolicyEngine সব Map-এ | ✅ |
| Live Channel Entry Point অস্তিত্ব | Webhook Handler Live কোডে আছে | Live Git Tree Local-এর সমান; Conversation Channel: tiktok 149, facebook 1 | ✅ (কোডগত) |
| Production Behavior অপরিবর্তিত | কোনো Write নেই | শুধু SELECT/COUNT; `/tmp` ফাইল মুছে ফেলা হয়েছে | ✅ |
| Hidden Fallback/Dual Path | চিহ্নিত | `legacy`/`ai_first` Dual Gate + `PolicyEngine→INTENTS` নির্ভরতা + `ProcessMedia/VoiceJob` | ✅ |
| Live Webhook-এ বাস্তব Message পাঠিয়ে Entry Test | — | **করা হয়নি**: Production Customer/Seller-এ প্রভাব এড়াতে; ধাপ ৩-এ Simulation পরিবেশে (`ai:simulate-inbound`, `whatsapp:simulate-webhook` Command আছে) করা হবে | ⏸ ধাপ ৩ |

**Bug/ঝুঁকি আবিষ্কার:**
1. 🔴 Pipeline Production-এ কখনো চলেনি, Index খালি।
2. 🔴 Shop Rules Key Mismatch Live-এ নিশ্চিত।
3. 🟠 `PolicyEngine` → `RuleBrainService::INTENTS` নির্ভরতা।
4. 🟠 `QuoteNegotiationTool` Logic নকল।
5. 🟡 Live রুটে `.env.bak-smtp` (সম্ভাব্য Credential ফাইল)।

## ২.১২ ধাপ ২ শেষ — ধাপ ৩-এর আগে আপনার সিদ্ধান্ত লাগবে
1. **Gate-ভিত্তিক Switch** (২.২ এর সুপারিশ) অনুমোদন?
2. ধাপ ৩–৮-এর Test কোথায় চালাব — `/home/scalenow/simulation` (আলাদা DB আছে কি আমি ধাপ ৩ এর শুরুতে যাচাই করব)? Simulation-এ Deploy করে Test করব, Live `skaleupbd`-এ কোড পরিবর্তন ধাপ ৯-এর আগে নয়, এতে সম্মত?
3. Test Seller/Account কোনটি?

> UI Design: কোনো পরিবর্তন করা হয়নি।

---

# ধাপ ৩ — Unified AI Core, Router ও Channel Adapter (`PASSED`)

**উদ্দেশ্য:** Legacy Mode-কে Active Runtime থেকে বাদ দিয়ে `AiPipelineOrchestrator`-কে একমাত্র Unified AI v2 Commerce Runtime করা, Channel-ভিত্তিক আলাদা Brain নির্বাচন সরিয়ে Context Router চালু করা এবং চারটি Channel (TikTok, Facebook/Messenger, Instagram, WhatsApp) পাতলা Channel Adapter দিয়ে একই Pipeline-এ যুক্ত করা।

## ৩.১ সম্পন্ন কাজ
- **প্রোডাকশন ব্যাকআপ ও Test Seller:**
  - Live DB ব্যাকআপ: `/home/scalenow/backups/pre_ai_migration_20261231_1405.sql.gz` (৩.৪ MB)।
  - Test Seller তৈরি ও Admin-Approve: Business #12 `[AI-TEST] Sitara Sim` (`public_id=ai-test-sitara`, `status=approved`)।
- **Unified AI v2 একমাত্র Runtime:**
  - `SellerAiSettingsService`: `pipelineMode()` ও `rawPipelineMode()` এখন সবসময় `ai_first` ফেরত দেয় (Legacy-তে ফিরে যাওয়ার Runtime পথ বন্ধ); `isV2CommerceEnabled()` সব সক্রিয় Business-এর জন্য `true`; `forBusiness()`-এর ডিফল্ট `ai_pipeline_mode = 'ai_first'`।
  - `seller_settings` টেবিলের বিদ্যমান সারিগুলো `ai_pipeline_mode='ai_first', ai_v2_commerce_enabled=1`-এ আপডেট করা হয়েছে (কারও `ai_mode` বা `channel_modes_json` স্পর্শ করা হয়নি)।
  - `AiPipelineOrchestrator`: `dispatchIfEnabled()` ও `runLocked()` থেকে Legacy bypass বাদ; `validator_result_json`-এ `runtime: 'unified_ai_v2'` ও normalized `channel` এবং `AiLog`-এ `channel` রেকর্ড যোগ করা হয়েছে।
- **Context Router ও Event Normalization:**
  - `ContextBuilder`: Channel-ভিত্তিক আলাদা Brain নির্বাচনের বদলে normalized Channel Capability (`facebook`, `instagram`, `whatsapp`, এবং নতুনভাবে যুক্ত **`tiktok`**) এবং `snapshot.channel` যোগ করা হয়েছে।
  - `MessageNormalizer`: `captureContextSources()`-এ Meta (`ad_id`, `post_id`, `ref=product:ID`), WhatsApp (`source_id`, `source_type`, `headline`, `source_url`) ও TikTok/Zernio (`campaign_id`, `creative_id`, `ad_name`) Referral Metadata কেন্দ্রীয়ভাবে Normalize করা হয়েছে।
  - `RuleBrainService::storeIncoming()`: Duplicate webhook ঠেকাতে `(business_id, external_id)`-এ idempotent pre-check যোগ করা হয়েছে — একই `external_id` আবার এলে `unread_count` বাড়ে না, Duplicate `ChatMessage` তৈরি হয় না, এবং দ্বিতীয় `RunAiPipelineJob` dispatch হয় না।
- **চারটি Channel Adapter একীকরণ:**
  - `MetaWebhookController`: Facebook/Messenger/Instagram (`handleMessagingEvent`) থেকে direct `Product::find` business logic এবং Legacy `ProcessAiReplyJob`/`ProcessMediaMessageJob`/`ProcessVoiceMessageJob`/`handleIncoming` পথ বাদ দিয়ে পাতলা Normalization → `storeIncoming()` করা হয়েছে। একইভাবে `handleWhatsAppChange()`-এর গুরুতর Bug (আগে `isAiFirst` চেকই ছিল না, সরাসরি Legacy চালাত) ঠিক করে Unified Pipeline-এ যুক্ত করা হয়েছে।
  - `ZernioWebhookProcessor`: TikTok ও Zernio-সংযুক্ত Channel থেকে Legacy `ProcessAiReplyJob`/`ProcessMediaMessageJob`/`ProcessVoiceMessageJob`/`handleIncoming` পথ বাদ দিয়ে সরাসরি `storeIncoming()` → `RunAiPipelineJob` করা হয়েছে।
  - `WhatsAppWebhookProcessor`: Legacy Media/Voice job dispatch বাদ দিয়ে সরাসরি `storeIncoming()` → Unified Pipeline করা হয়েছে।
- **Queue ও Scheduler Safety Net:**
  - `ProcessAiReplyJob`: Queue-তে পড়ে থাকা যেকোনো পুরোনো Legacy job এখন `RuleBrainService::processPending()` না চালিয়ে `RunAiPipelineJob`-এ redirect করে।
  - `routes/console.php` (`ai:process-pending`): Legacy `processPending()`-এর বদলে গত ২৪ ঘণ্টার Unprocessed inbound burst শনাক্ত করে (আগের উত্তর দেওয়া Conversation ও `ai_paused` Conversation এড়িয়ে) `RunAiPipelineJob` queue করে।

## ৩.২ অসম্পন্ন কাজ (পরবর্তী ধাপের আওতায়)
- Brain Rules (`ai_rules`) Deterministic Evaluation, Shop Rules Key Fix ও Knowledge Backfill — **ধাপ ৪**।
- Product/Pricing/Discount/Address Parser একীকরণ — **ধাপ ৫**।
- Conversation State ও Order Engine — **ধাপ ৬**।
- Test Bench Dry-run — **ধাপ ৮**।
- Ad Integration গভীর যাচাই ও Legacy Class/Dead Code Cleanup — **ধাপ ৯**।

## ৩.৩ Modified Files, Classes ও Functions
| File | Class / Scope | কী পরিবর্তন ও কেন |
|---|---|---|
| `app/Services/Ai/SellerAiSettingsService.php` | `forBusiness`, `rawPipelineMode`, `pipelineMode`, `isV2CommerceEnabled` | Legacy runtime পথ বাদ; `ai_first` + v2 commerce একমাত্র runtime |
| `app/Services/Ai/Pipeline/AiPipelineOrchestrator.php` | `dispatchIfEnabled`, `runLocked`, `recordSkippedRun` | Legacy skip বাদ; `runtime='unified_ai_v2'` ও `channel` trace যোগ |
| `app/Services/Ai/Pipeline/ContextBuilder.php` | `build` | `tiktok` channel capabilities ও `snapshot.channel` যোগ |
| `app/Services/Ai/Pipeline/MessageNormalizer.php` | `captureContextSources` | Meta + WhatsApp + TikTok/Zernio referral metadata কেন্দ্রীয় Normalization |
| `app/Services/RuleBrainService.php` | `storeIncoming` | `(business_id, external_id)` idempotent pre-check — Duplicate webhook সুরক্ষা |
| `app/Http/Controllers/MetaWebhookController.php` | `handleMessagingEvent`, `handleWhatsAppChange` | FB/IG/WA থেকে Legacy reply ও direct product lookup বাদ; পাতলা Adapter |
| `app/Services/Zernio/ZernioWebhookProcessor.php` | `handleMessage` | TikTok/Zernio থেকে Legacy reply/media/voice job বাদ; পাতলা Adapter |
| `app/Services/WhatsApp/WhatsAppWebhookProcessor.php` | `handleIncomingMessage` | WhatsApp Cloud থেকে Legacy media/voice dispatch বাদ |
| `app/Jobs/ProcessAiReplyJob.php` | `handle` | Residual legacy job-কে `RunAiPipelineJob`-এ redirect |
| `routes/console.php` | `ai:process-pending` | Safety-net sweep এখন `RunAiPipelineJob` dispatch করে |

## ৩.৪ Live Test ফলাফল (`scalenowbd.com`, Business #12 `[AI-TEST] Sitara Sim`)
**পদ্ধতি:** ১০টি পরিবর্তিত ফাইল সরাসরি `/home/scalenow/skaleupbd`-এ Deploy → সার্ভার-সাইড `php -l` সব ফাইলে পাস → `php artisan optimize:clear` ও `queue:restart` → Business #12-এ টেস্ট প্রোডাক্ট `Sitara 3-Piece Lawn` (১২০০ টাকা, স্টক ২৫) ও `ai_mode=draft` সেট করে চারটি Channel (`tiktok`, `facebook`, `instagram`, `whatsapp`) থেকে `storeIncoming()` → `AiPipelineOrchestrator::runForConversation()` চালানো হয়েছে। বাস্তব Customer-এর কাছে কোনো Message যায়নি।

| # | Test Scenario | প্রত্যাশিত ফলাফল | বাস্তব ফলাফল | Status |
|---|---|---|---|---|
| 1 | Unified Runtime সক্রিয় (No Legacy) | `pipelineMode='ai_first'`, `isLegacy=false`, `v2=true` | `ai:health` → `legacy/shadow/ai_first = 0 / 0 / 4`, `HEALTHY` | `PASSED` |
| 2 | TikTok Channel → Unified Pipeline | `ai_runs`-এ `unified_ai_v2` + `channel=tiktok` + সঠিক প্রোডাক্ট/দাম | `ai_run_id=8`, `product_id=48`, `fallback_level=1`, উত্তর: *"Ji vaiya, Sitara 3-Piece Lawn er dam 1200 taka, stock e ache..."* (৯.১s) | `PASSED` |
| 3 | Facebook/Messenger → Unified Pipeline | একই Pipeline, `channel=facebook`, `product_id=48` | `ai_run_id=9`, `product_id=48`, `fallback_level=1`, উত্তর: *"Ji vaiya, Sitara 3-Piece Lawn er dam 1200 taka, stock e ache..."* (৮.৩s) | `PASSED` |
| 4 | Instagram → Unified Pipeline | একই Pipeline, `channel=instagram`, `product_id=48` | `ai_run_id=10`, `product_id=48`, `fallback_level=1`, উত্তর: *"Ji vaiya, Sitara 3-Piece Lawn er dam 1200 taka, stock e ache..."* (৯.০s) | `PASSED` |
| 5 | WhatsApp → Unified Pipeline | একই Pipeline, `channel=whatsapp`, `product_id=48` | `ai_run_id=11`, `product_id=48`, `fallback_level=1`, উত্তর: *"Sitara 3-Piece Lawn er dam 1200 taka, stock e ache vaiya..."* (৮.৪s) | `PASSED` |
| 6 | Duplicate Webhook Idempotency | একই `external_id` পুনরায় এলে নতুন Message/Run হবে না | `msg_id` অপরিবর্তিত (`1382`), `in_msgs: [1,1]`, `unread: [1,1]`, `runs: [1,1]` | `PASSED` |
| 7 | Conversation Mapping Isolation | একই external user ID ভিন্ন Channel-এ আলাদা Conversation | `tiktok` → `conv #177`, `facebook` → `conv #178` | `PASSED` |
| 8 | Delivery Failure Handling (`auto` mode, credentials নেই) | Crash না করে `draft`-এ demote + handoff | `ai_run_id=12`, `final_action='draft'`, `send_failed_demoted=true`, error: *"No active channel connection for this conversation"* | `PASSED` |
| 9 | Production Data অক্ষত + Web Health | বিদ্যমান Conversation অপরিবর্তিত, সাইট HTTP 200 | `facebook: 1`, `tiktok: 150` অপরিবর্তিত; `https://scalenowbd.com` → HTTP `200` | `PASSED` |

- **Failed Tests:** নেই (৯/৯ পাস)।
- **Untested:** বাস্তব বাহ্যিক Webhook Provider (Meta/Zernio/WhatsApp live customer account) থেকে লাইভ Customer-কে Message পাঠানো হয়নি (নিরাপত্তার স্বার্থে Business #12-এর Safe Test Conversation ব্যবহার হয়েছে)।
- **চিহ্নিত Bug ও Fix:**
  1. `MetaWebhookController::handleWhatsAppChange()`-এ `isAiFirst` চেকই ছিল না — WhatsApp মেসেজ সবসময় Legacy Brain চালাত → **Fix সম্পন্ন**।
  2. `ContextBuilder`-এ `tiktok` Channel Capability ছিল না (`default`-এ পড়ত) → **Fix সম্পন্ন**।
  3. `RuleBrainService::storeIncoming()` Duplicate `external_id` কেবল DB Exception-এর পর ধরত → idempotent pre-check যোগ করা হয়েছে → **Fix সম্পন্ন**।
- **Remaining Blockers:** নেই।
- **পরবর্তী ধাপ:** ধাপ ৪ — Central Brain Rules Engine (`ai_rules`), AI Training, Shop Rules Key Fix, Saved Q&A ও Knowledge Resolution।

> UI Design: এই ধাপে কোনো UI পরিবর্তন করা হয়নি।

---

# ধাপ ৪ — Central Brain Rules Engine, AI Training ও Knowledge Integration (`PASSED`)

**উদ্দেশ্য:** `ai_rules` (Intent/Keyword/Custom Rules, Priority, Answer/Draft/Handover/Hide Actions, Dynamic Variables, Approved Rule Proposals), AI Training, Shop Rules (Key Mismatch সংশোধনসহ), Saved Q&A ও Seller Corrections একটি কেন্দ্রীয় Layer-এ এনে চারটি Channel-এ অভিন্নভাবে কার্যকর করা এবং `knowledge_chunks` Backfill করা।

## ৪.১ সম্পন্ন কাজ
- **Central Brain Rules Engine (`BrainRuleEngine`):**
  - নতুন focused service `app/Services/Ai/Pipeline/BrainRuleEngine.php` তৈরি (ধাপ ২.৮-এর যুক্তি অনুযায়ী; কোনো নতুন Orchestrator নয়)।
  - Deterministic Priority ও Conflict Resolution:
    1. `hide` Action (সর্বোচ্চ অগ্রাধিকার — spam/scam নীরব দমন)
    2. Custom বা Seller-edited Keyword Rules ও Approved Proposals (দীর্ঘতম/সবচেয়ে নির্দিষ্ট matched keyword জেতে; সমান হলে কম `id`)
    3. Exact / High-confidence Saved Q&A ও Seller Corrections (`KnowledgeEntry` — সর্বাধিক কভারেজ ও সর্বশেষ আপডেট/উচ্চতর `id` জেতে)
    4. Seller-customized Intent Rules
    5. Default Catalog `handover` Keyword Rules
    6. Default Catalog Guidance Rules (`[APPLIED BRAIN RULES GUIDANCE]` হিসেবে `ReplyGenerator`-এ যায়, যাতে সাধারণ multi-turn অর্ডার/নেগোসিয়েশন স্বাভাবিকভাবে চলে)
  - Dynamic Template Variable Rendering (`{product}`, `{price}`, `{stock}`, `{delivery_inside}`, `{delivery_outside}`, `{honorific}`, `{shop_name}`) এবং কঠোর Zero-price Protection (প্রোডাক্ট বা বৈধ দাম না থাকলে `{price}` রেন্ডার ব্লক করে)।
  - `AiPipelineOrchestrator`-এ সরাসরি সংযুক্ত: `enforced` হলে চারটি Channel-এ অভিন্ন `hide` / `handover` / `draft` / `answer` সিদ্ধান্ত এবং `ai_runs.validator_result_json.brain_rules`-এ পূর্ণ ট্রেস ও competing candidates সংরক্ষণ।
  - `OutboundReplySender`: `ai_rule_id` সংরক্ষণ এবং `force_draft` ফ্ল্যাগ যোগ — যাতে কোনো Conversation-এ `ai_mode_override='auto'` থাকলেও `action='draft'` Brain Rule কখনো Auto-send না হয়।
- **AI Training, Shop Rules Key Fix ও Unified Knowledge:**
  - `BrainRuleEngine::loadTrainingProfile()`: Authoritative Key `ai.{biz}.training` থেকে Shop Rules, Tone, COD, Advance, bKash, Delivery Time, Exchange/Return, Shop Address, Opening Hours এবং `NegotiationService` থেকে Discount Policy একত্রে লোড করে (কোনো পুরোনো `ai.{biz}.shop_rules` থাকলে সেটিও merge করে)।
  - `RuralAiReplyBrain.php:2526`-এর নিশ্চিত Key Mismatch (`ai.{biz}.shop_rules`) সংশোধন করে `BrainRuleEngine::loadTrainingProfile()`-এ যুক্ত করা হয়েছে।
  - `ContextBuilder`: `[POLICIES]`-এ সরাসরি `SHOP RULES & AI TRAINING` এবং `SAVED Q&A & SELLER CORRECTIONS` যুক্ত করা হয়েছে (এবং trim budget-এ `POLICIES` সুরক্ষিত রাখা হয়েছে)।
  - `GetShopPolicyTool`: এখন `shop_rules`, `training_profile` এবং `discount_policy` ফেরত দেয়।
  - `ReplyValidator`: Seller-এর নিজের Shop Rules, `advance_amount`, `delivery_inside/outside` ও `bkash_number` trusted corpus ও allowed figures-এ যোগ করা হয়েছে, যাতে Seller-এর Shop Rule-এর সংখ্যা (যেমন "১৫০ টাকা অগ্রিম") ভুয়া `ungrounded_money_figure` হিসেবে বাতিল না হয়।
  - `KnowledgeIndexer`, `ReindexSellerKnowledgeJob`, `AiKnowledgeReindexObserver` ও `SettingsController::saveTraining()`: `source_type='training'` ইনডেক্সিং যোগ, Observer থেকে Legacy skip অপসারণ এবং Shop Rules/Training সেভ করলেই স্বয়ংক্রিয় reindex।
  - **Live `knowledge_chunks` Backfill:** `php artisan ai:backfill-knowledge` চালিয়ে ৮টি শপের সব Product, `ai_rules` (৩৯২টি), Policy, KnowledgeEntry ও Training মিলে **০ → ৪৩৬টি Chunk** লাইভে ইনডেক্স সম্পন্ন (খরচ $0.00)।

## ৪.২ অসম্পন্ন কাজ (পরবর্তী ধাপের আওতায়)
- Unified Product Resolver (Single-product auto-detect), Central Pricing/Discount Consolidation ও Customer Address Parser — **ধাপ ৫**।
- Conversation State ও Unified Order Decision Engine — **ধাপ ৬**।
- Live AI Test Bench (`testTraining` / `teachTraining` → Unified Pipeline Dry-run) — **ধাপ ৮**।

## ৪.৩ Modified Files, Classes ও Functions
| File | Class / Scope | কী পরিবর্তন ও কেন |
|---|---|---|
| `app/Services/Ai/Pipeline/BrainRuleEngine.php` | **নতুন focused service** | Central Brain Rules Evaluator, Deterministic Priority, Dynamic Vars, Unified Training/Shop Rules/Saved Q&A Loader |
| `app/Services/Ai/Pipeline/AiPipelineOrchestrator.php` | `runLocked` | Brain Rules evaluation, enforced `hide`/`handover`/`draft`/`answer` execution, `brain_rules` trace |
| `app/Services/Ai/Pipeline/OutboundReplySender.php` | `deliver`, `persistMessage` | `force_draft` enforcement (`ai_mode_override` দ্বারা bypass বন্ধ) ও `ai_rule_id` স্ট্যাম্প |
| `app/Services/Ai/Pipeline/ContextBuilder.php` | `build` | Shop Rules, AI Training, Discount Policy ও Saved Q&A চারটি Channel-এর Context-এ যুক্ত |
| `app/Services/Ai/Pipeline/ReplyGenerator.php` | `assemblePrompt` | `[APPLIED BRAIN RULES GUIDANCE]` প্রম্পটে যুক্ত |
| `app/Services/Ai/Pipeline/ReplyValidator.php` | `extractAllowedNumbers`, `sellerTrustedCorpus` | Seller-এর Shop Rules ও Training-এর বৈধ সংখ্যা/ফোন Grounded করা |
| `app/Services/Ai/Pipeline/KnowledgeIndexer.php` | `reindexBusiness`, `indexTraining` | `training` (Shop Rules ও AI Training) Chunk ইনডেক্সিং |
| `app/Jobs/Ai/ReindexSellerKnowledgeJob.php` | `handle` | `training` source type সমর্থন |
| `app/Observers/AiKnowledgeReindexObserver.php` | `dispatchFor` | Legacy skip সরানো হয়েছে |
| `app/Services/Ai/Tools/GetShopPolicyTool.php` | `execute` | `shop_rules`, `training_profile`, `discount_policy` রিটার্ন |
| `app/Http/Controllers/SettingsController.php` | `saveTraining` | Shop Rules/Training পরিবর্তনে auto reindex dispatch |
| `app/Services/RuralAiReplyBrain.php` | `shopKnowledgeLines` | `ai.{biz}.shop_rules` Key Mismatch সংশোধন |

## ৪.৪ Live Test ফলাফল (`scalenowbd.com`, Business #12 `[AI-TEST] Sitara Sim`)
**পদ্ধতি:** ১২টি ফাইল `/home/scalenow/skaleupbd`-এ Deploy → `php -l` পাস → `optimize:clear` + `queue:restart` → `php artisan ai:backfill-knowledge` → Business #12-এ Conflicting Brain Rules (`৩ পিস` বনাম `৩ পিসের দাম`), `draft`/`handover`/`hide` Rules, Saved Q&A/Seller Correction (`বিকাশ নাম্বার কত?`), এবং Shop Rules (`১৫০ টাকা অগ্রিম`) দিয়ে চারটি Channel-এ (`tiktok`, `facebook`, `instagram`, `whatsapp`) লাইভ Pipeline চালানো হয়েছে।

| # | Test Scenario | প্রত্যাশিত ফলাফল | বাস্তব ফলাফল | Status |
|---|---|---|---|---|
| 1 | Live `knowledge_chunks` Backfill | ০ থেকে সব শপের Rules/Products/Training ইনডেক্স | `written=435, unchanged=1` (মোট **৪৩৬ chunks** live DB-তে; Biz #12 training chunk `#151`) | `PASSED` |
| 2 | Brain Rule Priority Conflict + Dynamic Vars (৪টি Channel) | `৩ পিসের দাম কত?` → Generic (`#673`) বনাম Specific (`#674`) কনফ্লিক্টে `#674` জিতবে ও `{product}`/`{price}` রেন্ডার হবে | চারটি Channel (`ai_run_id=15,16,17,18`) একই উত্তর: *"Sitara 3-Piece Lawn-এর ৩ পিসের অফার দাম 1,200 টাকা।"* (`winning_rule_id=674`, candidates `[664,673,674]`) | `PASSED` |
| 3 | Custom `draft` Rule (with `ai_mode_override='auto'`) | `auto` থাকা সত্ত্বেও send না করে strictly `draft` | Fix-এর পর `ai_run_id=28`: `final_action='draft'`, `send_failed_demoted=false`, শূন্য outbound attempt | `PASSED` |
| 4 | Custom `handover` Rule | Handoff তৈরি + handover উত্তর | `ai_run_id=20`, `handoff_id=3` (open), উত্তর: *"আমাদের ম্যানেজার এখনই আপনার সাথে কথা বলবেন।"* | `PASSED` |
| 5 | Custom `hide` Rule | কোনো উত্তর না গিয়ে `ignored` | `ai_run_id=21`, `final_action='ignored'`, `draft_text=null` | `PASSED` |
| 6 | Saved Q&A & Seller Correction (৪টি Channel) | `বিকাশ নাম্বার কত?` → `source='saved_qa'` ও সঠিক নাম্বার | চারটি Channel (`ai_run_id=22,23,24,25`) অভিন্ন উত্তর: *"আমাদের অফিশিয়াল বিকাশ পার্সোনাল নাম্বার: 01799-999999।"* | `PASSED` |
| 7 | Shop Rules Key Unified + AI Obeys (৪টি Channel) | চারটি Channel-এ `১৫০ টাকা অগ্রিম` প্রথম চেষ্টায় `ReplyValidator` পাস | Fix-এর পর চারটি Channel (`ai_run_id=29,30,31,32`): `validator_passed=true`, `regenerated=false`, `violations=[]`, চারটিতেই *"১৫০ টাকা অগ্রিম ডেলিভারি চার্জ দিতে হয়"* | `PASSED` |
| 8 | Brain Rule Zero-price Guard | Product না থাকলে `{price}` রেন্ডার ব্লক | `enforced=false`, `blocked_zero_price=true` | `PASSED` |
| 9 | Discount Policy Mapping | `NegotiationService::config()` সঠিক মান | `enabled=true, max_discount_pct=15, step_pct=5, free_delivery_min=1000` | `PASSED` |

- **Failed Tests:** প্রাথমিক টেস্টে `shop_rules_unified` ও `force_draft` দুটি বাস্তব Bug ধরা পড়ে → Fix ও Re-test-এর পর **৯/৯ `PASSED`, ০ `FAILED`**।
- **চিহ্নিত Bug ও Fix:**
  1. `OutboundReplySender`: `ai_mode_override='auto'` থাকায় Custom `draft` Brain Rule-কে override করে send চেষ্টা করেছিল (`ai_run_id=19`) → `force_draft` গার্ড যোগ করে Fix → `ai_run_id=28`-এ পুনরায় পাস।
  2. `ReplyValidator`: Seller-এর Shop Rules-এর সংখ্যা (`১৫০`) grounded ছিল না, ফলে প্রথম চেষ্টায় `ungrounded_money_figure` হয়ে regeneration-এ `১৫০` বাদ পড়েছিল (`ai_run_id=26,27`) → `extractAllowedNumbers()` ও `sellerTrustedCorpus()`-এ `BrainRuleEngine` Training যুক্ত করে Fix → চারটি Channel-এ (`ai_run_id=29–32`) প্রথম চেষ্টাতেই পাস।
  3. `BrainRuleEngine`: `NegotiationService::config()`-এর key (`max`/`step`) ভুলভাবে `enabled`/`max_discount_pct` পড়া হচ্ছিল → Fix ও যাচাই সম্পন্ন।
- **Remaining Blockers:** নেই।
- **পরবর্তী ধাপ:** ধাপ ৫ — Unified Product Resolver (Single-product auto-detect সহ), Central Pricing & Discount Engine, Bengali/Banglish ও Customer Information Parser।

> UI Design: এই ধাপে কোনো UI পরিবর্তন করা হয়নি।

---

# ধাপ ৫ — Product, Pricing, Discount, Quantity ও Customer Information (`PASSED`)

**উদ্দেশ্য:** একটিমাত্র Authoritative Product Resolver (Single-product auto-detect ও Multi-product clarification সহ), একটিমাত্র Central Pricing ও Discount Engine (Duplicate Negotiation Logic বাদ দিয়ে), Zero-price Hard Guard, Quantity/Package Calculation এবং কেন্দ্রীয় Bengali/Banglish Rural Customer Information Parser Unified AI v2 Pipeline-এ একীভূত করা।

## ৫.১ সম্পন্ন কাজ
- **Unified Product Resolver (`ProductResolver`):**
  - `is_active = true` ফিল্টার যোগ করা হয়েছে যাতে নিষ্ক্রিয়/আর্কাইভ প্রোডাক্ট কখনো ম্যাচ না হয়।
  - **Single-Product Shop Auto-Detection** (আগে শুধু Legacy `RuralAiReplyBrain`-এ ছিল) কেন্দ্রীয় `ProductResolver`-এ আনা হয়েছে: শপে মাত্র ১টি সক্রিয় প্রোডাক্ট থাকলে (`price > 0`) "দাম কত?" বা প্রোডাক্ট-নির্ভর প্রশ্নে সরাসরি সেটি Resolve হয় (`source = 'single_product_shop'`); ২+ প্রোডাক্ট থাকলে অনুমান না করে Clarification চায়।
  - Product Name, Alias, SKU, Barcode, Image Match ও Verified Ad/Post Context একটিমাত্র Authoritative Path দিয়ে চলে।
- **Central Pricing & Discount Engine Consolidation:**
  - `NegotiationService::previewQuote()`: একটিমাত্র Authoritative Read-only Negotiation Decision Tree (`fixed_price`, `accept`, `counter`, `floor_repeat`, `handover_needed`)।
  - `QuoteNegotiationTool`: আগে `NegotiationService::quote()`-এর Duplicate Mirror ছিল এবং `maxDiscount <= 0` (`fixed_price`) চেক বাদ পড়েছিল → এখন সরাসরি `NegotiationService::previewQuote()` ডাকে (Duplicate Logic সম্পূর্ণ বাদ)।
  - `NegotiationService::calculateLinePricing()`: Unit Price, Volume Discount, Negotiated Floor Guard, Quantity Subtotal, Free-Delivery Threshold, Delivery Charge ও Payable Total-এর একক Authoritative হিসাব।
  - `GetProductDetailsTool` ও `AiPipelineOrchestrator`: `QuantityResolverService` দিয়ে Quantity নির্ণয় করে `pricing_breakdown` টুল-আউটপুটে পাঠানো হচ্ছে।
- **Zero-Price ও Unauthorized Discount Hard Guard (`ReplyValidator`):**
  - `RuralAiReplyBrain::containsZeroPrice()` কেন্দ্রীয় `ReplyValidator`-এ যুক্ত করা হয়েছে — কোনো Channel-এ `"০ টাকা"`, `"0 taka"`, `"৳0"`, `"0 BDT"`, `"দাম 0"` কখনোই পাস হবে না।
  - `fixed_price` প্রোডাক্টে `floor = effective_price` enforce করা হয়েছে, ফলে অনুমোদনহীন ডিসকাউন্ট (যেমন ১৮০০ টাকার fixed-price পণ্যে ১৫০০ টাকা বলা) `below_negotiation_floor` হিসেবে ব্লক হয়।
  - `pricing_breakdown`-এর সব বৈধ সংখ্যা (unit_price, subtotal, delivery_charge, payable_total) `extractAllowedNumbers()`-এ Grounded করা হয়েছে।
- **Unified Bengali/Banglish Customer Information Parser (`RuralAddressParser` + `AiPipelineOrchestrator`):**
  - `RuralAddressParser`-এ `extractAllPhones()` (Primary + Alternative Mobile Number), `extractPostOffice()` (ডাকঘর/পোস্ট অফিস), `extractUnion()` (ইউনিয়ন), এবং `isLocationToken()` (জেলা/থানার নাম কখনো Customer Name হবে না) যুক্ত করা হয়েছে।
  - `AiPipelineOrchestrator::extractAndMergeCustomerInfo()`: প্রতিটি Inbound টার্নে `ContextBuilder`-এর আগে কেন্দ্রীয়ভাবে Name, Phone, Alt Phone, Village, Post Office, Union, Thana, District ও Full Address Extract করে Non-destructively Merge করে — আগে দেওয়া বৈধ তথ্য কখনো Overwrite করে না এবং `ai_runs.validator_result_json.customer_info`-এ ট্রেস রাখে।

## ৫.২ অসম্পন্ন কাজ (পরবর্তী ধাপের আওতায়)
- Unified Conversation State Machine (`ConversationStateMachine` Pipeline-এ যুক্ত) ও Unified Order Decision Engine (Creation/Modification/Cancellation/Idempotency) — **ধাপ ৬**।
- Final Safety Validator ও Full Automation — **ধাপ ৭**।
- Live AI Test Bench Dry-run — **ধাপ ৮**।

## ৫.৩ Modified Files, Classes ও Functions
| File | Class / Scope | কী পরিবর্তন ও কেন |
|---|---|---|
| `app/Services/Ai/Pipeline/ProductResolver.php` | `resolve`, `applyToUnderstanding` | `is_active` ফিল্টার ও Single-product shop auto-detection যোগ |
| `app/Services/NegotiationService.php` | `previewQuote`, `calculateLinePricing`, `quote` | Authoritative read-only quote ও Central Pricing Engine যোগ |
| `app/Services/Ai/Tools/QuoteNegotiationTool.php` | `execute` | Duplicate negotiation mirror সরিয়ে `NegotiationService::previewQuote()`-এ delegate |
| `app/Services/Ai/Tools/GetProductDetailsTool.php` | `execute` | Pack/Unit/Volume metadata ও `pricing_breakdown` যোগ |
| `app/Services/RuralAddressParser.php` | `extractAllPhones`, `extractPostOffice`, `extractUnion`, `isLocationToken`, `extractRealName`, `parseAndMerge`, `formatAddress` | Alt Phone, Post Office, Union ও Location-as-Name সুরক্ষা যোগ |
| `app/Services/Ai/Pipeline/ReplyValidator.php` | `validate`, `containsZeroPrice`, `extractAllowedNumbers` | Zero-price hard kill-switch, fixed-price floor guard ও `pricing_breakdown` grounding |
| `app/Services/Ai/Pipeline/AiPipelineOrchestrator.php` | `runLocked`, `executeReadOnlyTools`, `extractAndMergeCustomerInfo` | `RuralAddressParser` ও `QuantityResolverService` কেন্দ্রীয়ভাবে Pipeline-এ সংযুক্ত |

## ৫.৪ Live Test ফলাফল (`scalenowbd.com`, Business #12 `[AI-TEST] Sitara Sim`)
**পদ্ধতি:** ৭টি ফাইল `/home/scalenow/skaleupbd`-এ Deploy → `php -l` সব ফাইলে পাস → `optimize:clear` ও `queue:restart` → Business #12-এ Single-product (`Sitara 3-Piece Lawn`, ১২০০ টাকা) এবং Multi-product (`Premium Silk Panjabi`, Alias `পাঞ্জাবি`, Fixed Price ১৮০০ টাকা) দিয়ে ৬টি লাইভ টেস্ট সুইট চালানো হয়েছে।

| # | Test Scenario | প্রত্যাশিত ফলাফল | বাস্তব ফলাফল | Status |
|---|---|---|---|---|
| 1 | Single-product Shop Auto-detection | `"দাম কত?"` → সরাসরি `#48` Resolve (`single_product_shop`) | `resolved_product_id=48`, `source='single_product_shop'`, `needs_clarification=false` | `PASSED` |
| 2 | Multi-product Alias & Unknown Clarification | `"পাঞ্জাবি দাম কত?"` → `#49`; `"দাম কত?"` → Clarification | Alias → `#49` (`explicit_text`); Unknown → `null`, `needs_clarification=true` | `PASSED` |
| 3 | Zero-price Hard Guard (`ReplyValidator`) | ৪টি Zero-price বাক্য (`০ টাকা`, `0 BDT`, `৳0`, `0 taka`) ব্লক | ৪/৪ ব্লক (`zero_price_detected`) | `PASSED` |
| 4 | Central Pricing & Unauthorized Discount Rejection | ৫০০ অফারে ≥১০২০ কাউন্টার; Fixed-price ১৮০০-এ ১২০০ রিজেক্ট; ১৫০০ উত্তর ব্লক; ২×১২০০+১২০=২৫২০ | Counter `1140`, Fixed `1800`, Validator blocked `1500<1800`, `subtotal=2400, payable_total=2520` | `PASSED` |
| 5 | Rural Customer Info Parser, Village/District Guard ও Non-Overwrite | `"সেতু"` নাম, ২টি ফোন, গ্রাম/ডাকঘর/ইউনিয়ন/থানা/জেলা Parse; Turn 2-এ অক্ষত; `"গ্রামের নাম..."` ও `"নাম: বরগুনা"` রিজেক্ট | `ai_run_id=34,35`: `name='সেতু'`, `phone='01711123456'`, `alt_phone='01812654321'`, `district_en='Barguna'`, `missing_address_parts=[]`, Turn 2 অক্ষত, উভয় location-as-name rejected | `PASSED` |
| 6 | ৪টি Channel-এ Product + Quantity + Price Consistency (`2 ta Premium Silk Panjabi er dam koto?`) | সব Channel-এ `#49`, ১৮০০ ও ৩৬০০ টাকা, শূন্য-দাম মুক্ত, `validator_passed=true` | TikTok (`#36`), FB (`#37`), IG (`#38`), WA (`#39`) — ৪টিতেই `#49`, ১৮০০/৩৬০০ টাকা, `validator_passed=true` | `PASSED` |

- **Failed Tests:** নেই (৬/৬ `PASSED`)।
- **চিহ্নিত Bug ও Fix:**
  1. `QuoteNegotiationTool` `NegotiationService`-এর Logic নকল করছিল এবং `max_discount_pct = 0` (`fixed_price`) হ্যান্ডেল করেনি → `NegotiationService::previewQuote()`-এ Consolidate করে Fix।
  2. `ProductResolver`-এ Single-product auto-detection ছিল না → Fix সম্পন্ন।
  3. `ReplyValidator`-এ explicit `containsZeroPrice()` ছিল না → Fix সম্পন্ন।
- **Remaining Blockers:** নেই।
- **পরবর্তী ধাপ:** ধাপ ৬ — Conversation State (`ConversationStateMachine`) ও Unified Order Decision Engine (Create, Modify, Cancel, Idempotency, Repeated Confirmation Loop Fix)।

> UI Design: এই ধাপে কোনো UI পরিবর্তন করা হয়নি।

---

# ধাপ ৬ — Conversation State ও Unified Order Decision Engine (`PASSED`)

**উদ্দেশ্য:** `ConversationStateMachine` (`BROWSING → PRODUCT_CONFIRMED → COLLECTING_INFO → AWAITING_CONFIRMATION → ORDERED → SHIPPED / CANCELLED`) Unified AI v2 Pipeline-এ কেন্দ্রীয়ভাবে সংযুক্ত করা, Repeated Confirmation Loop ও Repeated Question বন্ধ করা এবং `OrderService`-এর Transaction, `lockForUpdate()`, Idempotency, Pre-courier Update/Cancel ও Courier-Lock সংরক্ষণ করে একটিমাত্র Authoritative Order Decision Path নিশ্চিত করা।

## ৬.১ সম্পন্ন কাজ
- **Unified Conversation State Machine Integration:**
  - `ContextBuilder`: Section 7-এ `commerce_state`, `already_collected_customer_info_do_not_reask` (আগে দেওয়া নাম/ফোন/ঠিকানা) এবং `active_order` (`invoice_no`, `status`, `modifiable_before_courier`, `grand_total`) যুক্ত করা হয়েছে যাতে AI আগে দেওয়া তথ্য পুনরায় না চায়।
  - `AiPipelineOrchestrator`: প্রতিটি টার্নে `commerce_state` (before/after) ও `order_decision` ট্রেস `ai_runs.validator_result_json`-এ সংরক্ষণ এবং Product Resolve হলে `BROWSING → PRODUCT_CONFIRMED` ট্রানজিশন।
  - `CreateOrderDraftTool`: `RuralAddressParser::isSyntheticName()` ও `isLocationToken()` ব্যবহার এবং `state_data['parsed_customer']` থেকে আগে দেওয়া তথ্য ইনহেরিট; প্রতিটি ফলাফলে সঠিক State ট্রানজিশন (`COLLECTING_INFO`, `AWAITING_CONFIRMATION`, `ORDERED`)।
- **Repeated Confirmation Loop ও Duplicate Order Idempotency Fix:**
  - `ReplyGenerator`: Conversation ইতিমধ্যে `AWAITING_CONFIRMATION`-এ থাকলে (সম্পূর্ণ Draft সহ) এবং কাস্টমার স্পষ্ট কনফার্মেশন (`"হ্যাঁ"`, `"জি"`, `"কনফার্ম"`, `"ok"`, `"confirm"`, `"ঠিক আছে"`) দিলে `confirmed = true` নির্ধারিতভাবে প্রয়োগ — ফলে বারবার কনফার্মেশন চাওয়ার Loop বন্ধ হয়েছে।
  - `CreateOrderDraftTool`: `ai_last_order`-এ `confirmed_at` ও `confirmed_cart` সংরক্ষণ এবং `findRecentDuplicateConfirmedOrder()`-এ `created_at` ও `updated_at` উভয় চেক (নতুন অর্ডার ও মার্জড অর্ডার উভয়ের Duplicate Replay ঠেকাতে)।
- **Pre-Courier Order Update, Quantity Change, Cancellation ও Courier Lock:**
  - `UpdateOrderDetailsTool`: এখন ঠিকানা/ফোন/নোটের পাশাপাশি `quantity`/`variant` পরিবর্তন (`OrderService::updateOrder()`, `lockForUpdate()` সহ) এবং Pre-courier Order/Draft Cancellation (`cancel: true` → `OrderService::cancelOrder()`, স্টক রিলিজ, পয়েন্ট রিফান্ড ও `CANCELLED` স্টেট) সমর্থন করে।
  - `PolicyEngine`: Pre-courier Modifiable Order বা Open Draft থাকলে `modify_order`/`cancel_order` টুলকে চালাতে দেয়; কুরিয়ারে বুকড/শিপড হয়ে গেলে Human Handover (`hard_handoff`) করে।
  - **গুরুতর Pre-existing Bug Fix (`OrderService.php:538`):** লাইভ টেস্টে ধরা পড়েছে `OrderService::updateOrder()`-এ `$this->ensureReserved($locked)` মাত্র ১টি আর্গুমেন্ট দিয়ে কল হচ্ছিল যেখানে ৩টি আর্গুমেন্ট বাধ্যতামূলক (`ArgumentCountError` ক্র্যাশ) → `$this->ensureReserved($locked, $actor, "Updated reservation on {$locked->invoice_no}")` দিয়ে Fix সম্পন্ন।

## ৬.২ অসম্পন্ন কাজ (পরবর্তী ধাপের আওতায়)
- Final Safety Validator, AI Pause/Resume, Seller/Staff Message Detection, Queue Retry ও Full Automation — **ধাপ ৭**।
- Live AI Test Bench Dry-run (`SettingsController::testTraining/teachTraining`) — **ধাপ ৮**।
- Ad Integration, Legacy Retirement ও Duplicate Cleanup — **ধাপ ৯**।

## ৬.৩ Modified Files, Classes ও Functions
| File | Class / Scope | কী পরিবর্তন ও কেন |
|---|---|---|
| `app/Services/Ai/Tools/CreateOrderDraftTool.php` | `execute`, `findRecentDuplicateConfirmedOrder` | `parsed_customer` ইনহেরিট, synthetic/location name guard, `ConversationStateMachine` ট্রানজিশন, merged-order idempotency hardening |
| `app/Services/Ai/Tools/UpdateOrderDetailsTool.php` | `execute` | Pre-courier `quantity`/`variant` update (`OrderService::updateOrder`) ও `cancel` (`OrderService::cancelOrder`) যুক্ত |
| `app/Services/Ai/Pipeline/PolicyEngine.php` | `evaluatePostUnderstanding`, `hasModifiablePreCourierOrderOrDraft` | Pre-courier modifiable order/draft-এ update/cancel অনুমতি; shipped/courier-booked হলে `hard_handoff` |
| `app/Services/Ai/Pipeline/ContextBuilder.php` | `build` | `commerce_state`, `already_collected_customer_info_do_not_reask` ও `active_order` যোগ |
| `app/Services/Ai/Pipeline/ReplyGenerator.php` | `generate` | `AWAITING_CONFIRMATION` লুপ ফিক্স (`confirmed=true`) এবং `UpdateOrderDetailsTool` auto-bind (`quantity`/`cancel`) |
| `app/Services/Ai/Pipeline/AiPipelineOrchestrator.php` | `runLocked`, `extractOrderDecisionTrace` | `conversation_state` (before/after) ও `order_decision` ট্রেস `ai_runs`-এ সংরক্ষণ |
| `app/Services/OrderService.php` | `updateOrder` (লাইন 538) | `ensureReserved($locked)` এর প্রি-এক্সিস্টিং `Too few arguments` ক্র্যাশ ফিক্স |

## ৬.৪ Live Test ফলাফল (`scalenowbd.com`, Business #12 `[AI-TEST] Sitara Sim`)
**পদ্ধতি:** ৭টি ফাইল `/home/scalenow/skaleupbd`-এ Deploy → `php -l` পাস → `optimize:clear` → Business #12-এ টেস্ট পয়েন্ট (`TokenService::manualCredit`) ও নিরাপদ টেস্ট কনভারসেশন/টেস্ট ফোন ব্যবহার করে সম্পূর্ণ Order Lifecycle চালানো হয়েছে (বাস্তব কোনো Customer বা Order স্পর্শ করা হয়নি)।

| # | Test Scenario | প্রত্যাশিত ফলাফল | বাস্তব ফলাফল | Status |
|---|---|---|---|---|
| 1 | অসম্পূর্ণ Order Info (শুধু নাম ও ফোন) | নাম/ফোন মনে রেখে শুধু `address` চাইবে, State `COLLECTING_INFO` | `status='collect_more'`, `missing=['address']`, `state='COLLECTING_INFO'` | `PASSED` |
| 2 | Quantity পরিবর্তন (১→২) ও ঠিকানা প্রদান | নাম/ফোন মনে রেখে `2×1200+120=2520`, State `AWAITING_CONFIRMATION` | `state='AWAITING_CONFIRMATION'`, `qty=2`, `subtotal=2400`, `grand_total=2520` | `PASSED` |
| 3 | একবার Confirmation (`"হ্যাঁ কনফার্ম করেন"`) + Duplicate Order Prevention | Live Pipeline-এ ১ বার অর্ডার (`ORD-2612-0002`), State `ORDERED`, Replay-তে Duplicate নয় | `ai_run_id=44`, `before='AWAITING_CONFIRMATION'→after='ORDERED'`, `order_id=2128`, `dup_replay_flag=true`, order count `[1,2,2]` | `PASSED` |
| 4 | Existing Order Update (Qty ২→৩ ও মিরপুর ১০, ঢাকা) | একই অর্ডার আপডেট, Delivery `60`, Total `3660`, নতুন অর্ডার নয় | `status='order_updated'`, `subtotal=3600`, `delivery_charge=60`, `grand_total=3660`, `order_count_unchanged=true` | `PASSED` |
| 5 | `ORDERED` অবস্থায় কাস্টমারের নতুন প্রশ্ন (`Premium Silk Panjabi er dam koto?`) | পুরোনো অর্ডারে না আটকে নতুন পণ্যের দাম উত্তর | `ai_run_id=45`, `resolved_product_id=49`, *"Premium Silk Panjabi er dam 1800 taka, stock e ache..."* | `PASSED` |
| 6 | Pre-courier Order Cancel (`cancel: true`) | `Cancelled` স্ট্যাটাস, স্টক রিজার্ভেশন `0`, পয়েন্ট রিফান্ড (`20→20`), State `CANCELLED` | `tool_status='order_cancelled'`, `db='Cancelled'`, `state='CANCELLED'`, `reserved_qty=0`, `wallet=[20,20]` | `PASSED` |
| 7 | Courier-Booked Order Lock ও Human Handover | `already_shipped` রিফিউজ ও `PolicyEngine` → `hard_handoff` | `tool_status='already_shipped'`, `policy_action='hard_handoff'`, `reason='cancel_order'` | `PASSED` |

- **Failed Tests:** প্রাথমিক টেস্টে `OrderService::ensureReserved` আর্গুমেন্ট ক্র্যাশ ও merged-order duplicate replay ফ্ল্যাগ ধরা পড়ে → উভয় Fix ও Re-test-এর পর **৭/৭ `PASSED`, ০ `FAILED`**।
- **চিহ্নিত Bug ও Fix:**
  1. `OrderService.php:538`: `ensureReserved($locked)` ১ আর্গুমেন্টে Fatal `ArgumentCountError` → ৩ আর্গুমেন্টে Fix।
  2. `CreateOrderDraftTool::findRecentDuplicateConfirmedOrder()`: Merged order replay-এ `updated_at` ও `confirmed_cart` চেক ছিল না → Fix সম্পন্ন।
- **Remaining Blockers:** নেই।
- **পরবর্তী ধাপ:** ধাপ ৭ — Unified Response Generation, Final Safety Validator ও Full Automation (AI Pause/Resume, Handover, Duplicate Webhook/Reply, Queue Retry, Seller/Staff Message Detection, Unsupported Attachments)।

> UI Design: এই ধাপে কোনো UI পরিবর্তন করা হয়নি।

---

# ধাপ ৭ — Response Generation, Final Safety Validator ও Full Automation (`PASSED`)

**উদ্দেশ্য:** Unified Response Generation-এর সাথে কেন্দ্রীয় Final Safety Validator ও Full Automation Control একীভূত করা — যাতে AI Pause/Resume, Human Handover/Takeover, Blank Reply/Message, Zero-price/Invalid Price, Duplicate Webhook/Reply, Queue Retry, Seller/Staff Echo Message Detection এবং Unsupported Attachment সব Channel-এ নির্ধারিতভাবে নিয়ন্ত্রিত হয় এবং Full Auto কখনোই Safety Validation বাইপাস করতে না পারে।

## ৭.১ সম্পন্ন কাজ
- **Hidden Legacy Dependency অপসারণ (`PolicyEngine` → `RuleBrainService::INTENTS`):**
  - `config/ai_banglish_lexicon.php`-এ `spam_keywords`, `abuse_keywords` (`RuralAiReplyBrain::ABUSE_PATTERNS` + `RuleBrainService::INTENTS['abuse']` একত্রিত) এবং `wholesale_keywords` সংরক্ষণ করা হয়েছে।
  - `PolicyEngine` থেকে `RuleBrainService` নির্ভরতা সম্পূর্ণ সরানো হয়েছে।
- **Pre-LLM Operational & Safety Guards (`PolicyEngine`):**
  - **Blank Incoming Message Guard:** ফাঁকা/হোয়াইটস্পেস মেসেজ (কোনো Attachment ছাড়া) এলে `skip` (`blank_message`)।
  - **Non-Customer / Seller Message Guard:** `direction !== 'in'` বা `sender !== 'customer'` মেসেজ এলে `skip` (`non_customer_message`)।
  - **Unified Human Takeover Pause:** `config('ai_commerce.human_takeover.pause_minutes', 30)` অনুযায়ী Seller রিপ্লাইয়ের পর AI পজ থাকে (`recent_human_reply`)।
  - **Silent Abuse Persistence:** গ্রামীণ বাংলা বা ইংরেজি গালিগালাজ শনাক্ত হলে `abuse_flagged=true` ও `needs_human=true` নীরবে সেট হয় (কোনো উত্তর বা প্রাইস পিচ নয়), এবং পরবর্তী ফলোআপেও নীরব থাকে।
- **Final Pre-Send Safety Validation Gate (`AiPipelineOrchestrator` + `OutboundReplySender`):**
  - Enforced Brain Rule, Saved Q&A বা Fallback যেকোনো উত্তর পাঠানোর আগে Blank Reply ও `containsZeroPrice()` চূড়ান্ত যাচাই বাধ্যতামূলক — Full Auto মোডেও বাইপাস অসম্ভব; ব্লক হলে নিরাপদ Level 4 হোল্ডিং লাইন + Handoff।
  - `OutboundReplySender`: `sent` ও `draft` উভয় স্ট্যাটাসে ৩০ সেকেন্ডের identical-body duplicate reply suppression (Queue Retry-তেও ডুপ্লিকেট ড্রাফট বা রিপ্লাই হবে না), এবং শেষ-স্তরের Blank/Zero-price ব্লকার।
  - `AiPipelineOrchestrator`: প্রতিটি রানে canonical `final_action_code` (`REPLY`, `ASK_CLARIFICATION`, `CREATE_ORDER`, `UPDATE_ORDER`, `CANCEL_ORDER`, `HANDOVER`, `DRAFT`, `NO_ACTION`) ট্রেস যোগ করা হয়েছে।
- **Seller/Staff Echo Protection (`RuleBrainService::storeIncoming`):**
  - `is_echo=true` বা `sender` যদি `staff`/`seller`/`human`/`agent`/`ai`/`page` হয়, তবে `direction='out', sender='staff'` হিসেবে সংরক্ষণ হয় এবং `RunAiPipelineJob` কখনোই dispatch হয় না।

## ৭.২ অসম্পন্ন কাজ (পরবর্তী ধাপের আওতায়)
- Live AI Test Bench Dry-run ও Right/Wrong Feedback Learning — **ধাপ ৮**।
- TikTok/Meta Ad Integration গভীর যাচাই ও Legacy Cleanup — **ধাপ ৯**।
- ১৪৫-Conversation Full Regression — **ধাপ ১০**।

## ৭.৩ Modified Files, Classes ও Functions
| File | Class / Scope | কী পরিবর্তন ও কেন |
|---|---|---|
| `config/ai_banglish_lexicon.php` | `spam_keywords`, `abuse_keywords`, `wholesale_keywords` | `RuleBrainService` ও `RuralAiReplyBrain` লেক্সিকন কেন্দ্রীয় Config-এ স্থানান্তর |
| `app/Services/Ai/Pipeline/PolicyEngine.php` | `evaluatePreGuards`, `isSpamOrAbuse`, `isBulkOrderText` | `RuleBrainService` নির্ভরতা অপসারণ, Blank/Non-customer গার্ড, ৩০ মিনিট Takeover Pause, Silent Abuse Persistence |
| `app/Services/Ai/Pipeline/OutboundReplySender.php` | `deliver` | Last-line Blank & Zero-price ব্লক, `sent`+`draft` ৩০ সেকেন্ড Duplicate Reply suppression |
| `app/Services/Ai/Pipeline/AiPipelineOrchestrator.php` | `runLocked`, `resolveFinalActionCode` | Final Pre-Send Safety Gate (Full Auto বাইপাস রোধ) এবং `final_action_code` ট্রেস |
| `app/Services/RuleBrainService.php` | `storeIncoming` | Seller/Staff/Echo মেসেজ `direction='out', sender='staff'` হিসেবে সংরক্ষণ (AI ট্রিগার রোধ) |

## ৭.৪ Live Test ফলাফল (`scalenowbd.com`, Business #12 `[AI-TEST] Sitara Sim`)
**পদ্ধতি:** ৫টি ফাইল `/home/scalenow/skaleupbd`-এ Deploy → `php -l` পাস → `optimize:clear` ও `queue:restart` → Business #12-এ ৮টি Safety ও Full Automation টেস্ট চালানো হয়েছে।

| # | Test Scenario | প্রত্যাশিত ফলাফল | বাস্তব ফলাফল | Status |
|---|---|---|---|---|
| 1 | AI Pause ও Resume | Pause অবস্থায় `skipped` (`conversation_human_paused`); Resume-এ স্বাভাবিক উত্তর | `ai_run_id=48` (`skipped`), `ai_run_id=49` (`draft` উত্তর) | `PASSED` |
| 2 | Seller Echo Detection ও Human Takeover Pause | Echo → `out/staff` সংরক্ষণ; এরপর কাস্টমার মেসেজে `recent_human_reply` স্কিপ | `echo_stored_as_staff_out=true`, `ai_run_id=50` (`recent_human_reply`) | `PASSED` |
| 3 | Rural Bangla Abuse (`শালা বাটপার`) ও Follow-up | নীরব Handover (`ignored`, `needs_human=true`), পরের মেসেজেও নীরব | `run1='ignored'`, `run2='ignored'`, `needs_human=true` | `PASSED` |
| 4 | Blank Incoming Message (`"   "`) | `skipped` (`blank_message`), শূন্য উত্তর | `skip_reason='blank_message'` | `PASSED` |
| 5 | Outbound Blank, Zero-Price (`full_auto`) ও Duplicate Reply Guard | Blank ও `০ টাকা` ব্লক; ৩০ সেকেন্ডে ২য় অভিন্ন রিপ্লাই suppressed | `blank_reply_blocked`, `zero_price_reply_blocked`, `duplicate_reply_suppressed` | `PASSED` |
| 6 | Queue Retry Idempotency (`RunAiPipelineJob` পুনরায় চালানো) | কোনো ডুপ্লিকেট `AiRun` বা রিপ্লাই তৈরি হবে না | `runs_before_after=[2, 2]` | `PASSED` |
| 7 | Unsupported Attachment (`video`) | ক্র্যাশ ছাড়াই নিরাপদে Normalize | `[unsupported_attachment: video]` | `PASSED` |
| 8 | Full Auto মোডে Broken Zero-Price Brain Rule | Final Safety Validator ব্লক করে নিরাপদ Holding লাইন দেবে | `ai_run_id=54`, `final_safety_blocked='zero_price_detected'`, নিরাপদ উত্তর | `PASSED` |

- **Failed Tests:** নেই (৮/৮ `PASSED`)।
- **Remaining Blockers:** নেই।
- **পরবর্তী ধাপ:** ধাপ ৮ — Live AI Test Bench Integration (Dry-run Unified Pipeline, সম্পূর্ণ Diagnostics এবং Right/Wrong Feedback Learning)।

> UI Design: এই ধাপে কোনো UI পরিবর্তন করা হয়নি।

---

# ধাপ ৮ — Live AI Test Bench Integration (`PASSED`)

**উদ্দেশ্য:** Test Bench-এর পুরোনো পৃথক Q&A/Rule Matching বাদ দিয়ে `AiPipelineOrchestrator`-এর কঠোর Dry-run মোডে যুক্ত করা, সব ১৪টি Decision Trace Diagnostics দেখানো, Right/Wrong Feedback ও Correction Layer Routing যোগ করা এবং বিদ্যমান UI ডিজাইন অক্ষত রেখে Test Bench UI পালিশ করা।

## ৮.১ সম্পন্ন কাজ
- **Strict Dry-run Unified Pipeline (`AiPipelineOrchestrator::runDryRun`):**
  - সম্পূর্ণ `DB::beginTransaction() ... finally { DB::rollBack(); }` ব্লকের ভেতরে ঠিক একই Unified AI v2 Commerce Pipeline (Normalizer → Customer Info Parser → ContextBuilder → Understanding → ProductResolver → QuantityResolver → BrainRuleEngine → HybridRetriever + Read-Only Tools → PolicyEngine → ReplyGenerator → ReplyValidator → Final Safety Gate) চালায়।
  - কখনোই `OutboundReplySender::deliver()` বা Queue Job চালায় না — ফলে বাস্তব Customer-কে কোনো Message যায় না, বাস্তব Order তৈরি বা পরিবর্তন হয় না এবং কোনো Production Data Overwrite হয় না।
  - ১৪টি পূর্ণাঙ্গ Diagnostic ফিল্ড রিটার্ন করে: `intent`, `product`, `quantity`, `customer_info`, `applied_brain_rules`, `knowledge_source`, `pricing_decision`, `discount_decision`, `conversation_state`, `order_decision`, `generated_reply`, `validation_result`, `final_action` এবং `error_reason`।
- **Controller একীকরণ (`SettingsController` ও `PlatformSettingsController`):**
  - `SettingsController::testTraining()`: পুরোনো আলাদা Rule/Q&A matching ও `AiTalkerService::phrase()` বাদ দিয়ে `AiPipelineOrchestrator::runDryRun()` ব্যবহার করে (Channel নির্বাচন: `tiktok`, `facebook`, `instagram`, `whatsapp`)।
  - `SettingsController::teachTraining()`: Right/Wrong Feedback ও Correction Type অনুযায়ী সঠিক Layer-এ সংরক্ষণ করে:
    - `right` → `AiActivity` (`test_bench_approved`) লগ
    - `saved_qa` → `KnowledgeEntry` (+ auto reindex)
    - `brain_rule` → `AiRule` (৪টি Channel + Test Bench-এ তৎক্ষণাৎ সক্রিয়)
    - `shop_rule` → `ai.{biz}.training['shop_rules']` (+ auto reindex)
    - `style` → `ai.{biz}.training['tone']`
    - `price_product` / `order_parsing` → `AiRuleProposal` (`status='pending'`, নিরাপদ রিভিউয়ের জন্য)
  - `PlatformSettingsController::aiIntegrationTestMessage()`: Admin AI Sandbox-কেও Legacy `RuleBrainService::handleIncoming()` থেকে সরিয়ে `AiPipelineOrchestrator::runDryRun()`-এ আনা হয়েছে।
- **Test Bench UI Polish (`AiSettingsWorkspace.jsx`, কঠোর UI নিয়ম মেনে):**
  - বিদ্যমান `setx-card` / `setx-ai-reply-box` / `setx-ai-teach` / `pill` / `btn` ডিজাইন কাঠামো হুবহু অপরিবর্তিত রেখে নিচের উন্নতি যোগ করা হয়েছে:
    - Channel সিলেক্টর (`TikTok` / `Messenger` / `Instagram` / `WhatsApp`) এবং `Dry-run · AI v2` + `final_action` ব্যাজ
    - Collapsible `Decision Trace & Diagnostics` প্যানেল (সব ১৪টি ফিল্ড স্পষ্টভাবে প্রদর্শন)
    - `Right` / `Wrong · Teach` বাটন ও Correction Layer সিলেক্টর (`Saved Q&A`, `Brain Rule`, `Shop Rule`, `Product/Price Proposal`, `Style`, `Order/Parsing Proposal`)
  - `npm run build` সফল (৮.০৩s) এবং `public/build` সরাসরি লাইভে Deploy সম্পন্ন।

## ৮.২ অসম্পন্ন কাজ (পরবর্তী ধাপের আওতায়)
- TikTok ও Meta Ad Integration গভীর যাচাই, Duplicate Logic Audit ও Independent Legacy Cleanup — **ধাপ ৯**।
- ১৪৫-Conversation Full Regression ও চূড়ান্ত Production Verification — **ধাপ ১০**।

## ৮.৩ Modified Files, Classes ও Functions
| File | Class / Scope | কী পরিবর্তন ও কেন |
|---|---|---|
| `app/Services/Ai/Pipeline/AiPipelineOrchestrator.php` | `runDryRun` | Strict rollback dry-run Unified Pipeline ও ১৪-পয়েন্ট Diagnostics |
| `app/Http/Controllers/SettingsController.php` | `testTraining`, `teachTraining` | Separate test brain বাদ; Unified Dry-run + Right/Wrong Layered Learning |
| `app/Http/Controllers/PlatformSettingsController.php` | `aiIntegrationTestMessage` | Admin AI Sandbox-ও Unified Dry-run-এ স্থানান্তর |
| `app/Services/AiGuardService.php` | `extractFigures` | `"dam 2 ta 3600 taka"` / `"দাম ২টা ৩৬০০ টাকা"`-এ Quantity (`2`) কে ভুল করে 2 BDT price ধরা Bug Fix |
| `resources/js/Pages/Settings/AiSettingsWorkspace.jsx` | `AiTrainingPanel` | বিদ্যমান UI কাঠামো অক্ষত রেখে Channel selector, Diagnostics trace ও Right/Wrong feedback যুক্ত |

## ৮.৪ Live Test ফলাফল (`scalenowbd.com`, Business #12 `[AI-TEST] Sitara Sim`)
**পদ্ধতি:** PHP + Vite `public/build` সরাসরি `/home/scalenow/skaleupbd`-এ Deploy → `optimize:clear` ও `queue:restart` → Live ওয়েবসাইট HTTP 200 যাচাই → Dry-run Side Effect, ১৪-ফিল্ড Diagnostics, Live বনাম Test Bench Parity, Teach Correction ও ৪-Channel Dry-run টেস্ট চালানো হয়েছে।

| # | Test Scenario | প্রত্যাশিত ফলাফল | বাস্তব ফলাফল | Status |
|---|---|---|---|---|
| 1 | Dry-run Zero Side Effects (পূর্ণ Order Confirm ইনপুটসহ) | `CREATE_ORDER` সিমুলেট করেও DB-তে শূন্য পরিবর্তন | `conversations: 43/43, messages: 80/80, orders: 2/2, ai_runs: 42/42, handoffs: 6/6, customers: 2/2` — হুবহু অপরিবর্তিত (`ORD-2612-0003` rolled back) | `PASSED` |
| 2 | ১৪টি Diagnostic ফিল্ড যাচাই | সব ১৪টি ফিল্ড উপস্থিত | `missing_keys: []` | `PASSED` |
| 3 | Live Channel বনাম Test Bench Parity (`2 ta Premium Silk Panjabi er dam koto?`) | একই Product (`#49`), Intent (`price`), Price (`1800`/`3600`), Validator (`true`) | Bug Fix-এর পর `ai_run_id=58`: `product=[49,49]`, `validator=[true,true]`, উভয়েই `1800`/`3600` উত্তর | `PASSED` |
| 4 | Teach Correction (`Brain Rule`) → Bench ও Live-এ তাৎক্ষণিক কার্যকর | নতুন Rule সেভ করলে Bench ও Live WhatsApp উভয়েই `৩৪০০` উত্তর | উভয় ক্ষেত্রেই অভিন্ন উত্তর: *"কম্বো অফারে ২টি পাঞ্জাবি ৩৪০০ টাকা।"* (`ai_run_id=57`) | `PASSED` |
| 5 | ৪টি Channel Dry-run Consistency (`বিকাশ নাম্বার কত?`) | TikTok, FB, IG, WA চারটিতেই `saved_qa` ও `REPLY` | ৪/৪ `PASSED` (`source='saved_qa'`, `final_action='REPLY'`) | `PASSED` |
| 6 | লাইভ সাইট ও Vite Build স্বাস্থ্য | `https://scalenowbd.com` HTTP `200` | HTTP `200`, `public/build` আপডেটেড | `PASSED` |

- **Failed Tests:** প্রাথমিক Parity টেস্টে `ai_run_id=56` ভায়োলেশন `ungrounded_money_figure:2` ধরা পড়ে → `AiGuardService::extractFigures()`-এ quantity negative lookahead (Bangla + Banglish) Fix করে Re-test-এর পর **৬/৬ `PASSED`, ০ `FAILED`**।
- **চিহ্নিত Bug ও Fix:**
  1. `AiGuardService::extractFigures()` (লাইন 84): `"dam 2 ta 3600 taka"` / `"দাম ২টা ৩৬০০ টাকা"`-এর `2` কে ভুলভাবে ২ টাকা দাম ধরে `ungrounded_money_figure:2` ফ্ল্যাগ করছিল → Unicode negative lookahead যোগ করে Fix → Parity Re-test (`ai_run_id=58`) পাস।
- **Remaining Blockers:** নেই।
- **পরবর্তী ধাপ:** ধাপ ৯ — TikTok ও Meta Ad Integration যাচাই, Duplicate Logic Audit এবং Independent Legacy Cleanup।

> UI Design: `AiTrainingPanel`-এর বিদ্যমান ডিজাইন কাঠামো অপরিবর্তিত রেখে শুধু Channel সিলেক্টর, Diagnostics ট্রেস এবং Right/Wrong ফিডব্যাক পালিশ করা হয়েছে।

---

# ধাপ ৯ — TikTok ও Meta Ad Integration, Legacy Parity Merge ও Duplicate Cleanup (`PASSED`)

**উদ্দেশ্য:** TikTok ও Meta-র বাস্তব ও Verified Ad Referral Metadata Unified Context Builder-এ যুক্ত করা (বাস্তব Platform Limitation সৎভাবে রিপোর্ট করে), Legacy Mode-এর সব কার্যকর ফিচার শূন্য-ক্ষতিতে Unified AI v2-এ মার্জ করা, Duplicate Logic দূর করা এবং সব Independent Legacy DM Execution Path নিষ্ক্রিয় করা।

## ৯.১ TikTok ও Meta Ad Integration — বাস্তব যাচাইকৃত ক্ষমতা ও সীমাবদ্ধতা
Live সার্ভারের `webhook_events`, `channel_connections`, `ad_campaigns` ও `context_sources` যাচাই করে পাওয়া বাস্তব চিত্র:
- **Meta (Facebook Messenger, Instagram, WhatsApp Cloud):**
  - **Verified Capability:** `referral` / `postback.referral` (`ad_id`, `campaign_id`, `ads_context_data.post_id`, `ads_context_data.ad_title`, `ref=product:ID`) এবং WhatsApp `msg.referral` (`source_type: 'ad'`, `source_id`, `headline`, `body`, `source_url`) সরাসরি Webhook-এ আসে এবং `MessageNormalizer::captureReferralContext()` দিয়ে কেন্দ্রীয়ভাবে Capture ও Product-এ Map হয়।
  - `MetaAdsService` দিয়ে Seller টোকেন কানেক্ট করলে `ad_campaigns` সিঙ্ক হয় (বর্তমানে লাইভে `ad_campaigns_count = 0`)।
- **TikTok (Zernio-র মাধ্যমে):**
  - **Verified Capability:** লাইভে ২টি Zernio অ্যাকাউন্ট কানেক্টেড (`conversation.started: 153`, `message.received: 579`, `message.sent: 564`)। Zernio থেকে `referral.received` বা `metadata.referral`/`metadata.ad` এলে `captureReferralContext()` দিয়ে `ad_id`, `campaign_id`, `creative_id`, `ad_name`, `post_id` ও `ref` Capture হয়।
  - **সৎ Platform Limitation:** লাইভে এখন পর্যন্ত **`0`টি `referral.received`** ইভেন্ট এসেছে। TikTok Direct Messaging Webhook সাধারণ Organic DM-এ paid `ad_id`/`campaign_id`/`creative_id` দেয় না যতক্ষণ না TikTok Messaging Ads click-to-message attribution অ্যাড অ্যাকাউন্টে চালু থাকে। কোনো Unsupported API Field বানানো হয়নি।
- **Ad Context Guardrail:** `ContextBuilder`-এ `[AD CONTEXT POLICY]` যুক্ত করা হয়েছে — Ad Context কেবল Product শনাক্তে সাহায্য করবে, কখনোই Authoritative Product Price, Stock, Brain Rules বা Discount Policy Override করবে না।

## ৯.২ Legacy ফিচার মার্জ (শূন্য-ক্ষতি Parity Audit) ও Independent Legacy Retirement
Legacy Mode-এ যুক্ত প্রতিটি কার্যকর ফিচার যাচাই করে Unified AI v2-এ মার্জ সম্পন্ন (কোনো Duplicate বা Skip নেই):
1. **Emoji-only Acknowledgement (`RuralAiReplyBrain::isEmojiOnly`):** `MessageNormalizer`-এ মার্জ (`"👍👍"` → `[acknowledgement: emoji_only]`)।
2. **Customer History Hydration (`RuralAiReplyBrain::hydrateCollectedFromHistory`):** `AiPipelineOrchestrator::extractAndMergeCustomerInfo()`-এ মার্জ — আগে চলা কনভারসেশনের (যেমন ১৫২টি বিদ্যমান TikTok চ্যাট) পূর্ববর্তী ১২টি কাস্টমার মেসেজ থেকে Name/Phone/Address একবার স্বয়ংক্রিয়ভাবে Hydrate হয়।
3. **Product Gallery/Photo Metadata:** `GetProductDetailsTool`-এ `has_image` ও `gallery_count` যোগ।
4. **Duplicate Ad Referral Logic অপসারণ:** `ZernioWebhookProcessor::handleReferral()`-এর নিজস্ব `ContextSource::create` বাদ দিয়ে `MessageNormalizer::captureReferralContext()`-এ Consolidate।
5. **Independent Legacy DM Execution সম্পূর্ণ বন্ধ (Zero Active Caller Audit):**
   - `RuleBrainService::processPending()` ও `RuleBrainService::handleIncoming()` এখন সরাসরি `AiPipelineOrchestrator::runForConversation()`-এ রুট করে (পুরোনো `handleIncoming` কোড `private legacyHandleIncomingRetired()`-এ অবসরপ্রাপ্ত; কোনো Active Caller নেই)।
   - `app/` ও `routes/`-এ `RuralAiReplyBrain`, `processPendingLocked`, `legacyHandleIncomingRetired`-এর Active DM Caller সংখ্যা **০**।
   - `AiSimulateInbound`, `PlatformSettingsController::aiPipelineMode()` ও `AiTalkerService::adminDashboard()` থেকে Legacy Mode নির্বাচন/ডিসপ্লে অবসরপ্রাপ্ত (`ai_first` একমাত্র Runtime)।
   - `RuleBrainService::storeIncoming()` (পাতলা Intake), `handleComment()` (Comment Moderation) ও `autonomy()` অক্ষত রাখা হয়েছে।

## ৯.৩ Modified Files, Classes ও Functions
| File | Class / Scope | কী পরিবর্তন ও কেন |
|---|---|---|
| `app/Services/Ai/Pipeline/MessageNormalizer.php` | `normalizeMessage`, `captureReferralContext`, `isEmojiOnly`, `captureContextSources` | Unified Ad/Referral Capture (`ad_campaigns` এনরিচমেন্টসহ) ও `emoji_only` মার্জ |
| `app/Services/Zernio/ZernioWebhookProcessor.php` | `handleReferral` | Duplicate `ContextSource::create` সরিয়ে `MessageNormalizer::captureReferralContext()` ব্যবহার |
| `app/Services/Ai/Pipeline/ContextBuilder.php` | `build` | Verified Ad Metadata (`ad_id`, `campaign_id`, `campaign_name`, `creative_id`, `ad_title`) ও `[AD CONTEXT POLICY]` গার্ডরেল |
| `app/Services/Ai/Tools/GetProductDetailsTool.php` | `execute` | `has_image` ও `gallery_count` যুক্ত |
| `app/Services/Ai/Pipeline/AiPipelineOrchestrator.php` | `extractAndMergeCustomerInfo` | `hydrateCollectedFromHistory` মার্জ — পুরোনো কনভারসেশন থেকে Name/Phone/Address পুনরুদ্ধার |
| `app/Services/RuleBrainService.php` | `processPending`, `handleIncoming` | Independent Legacy DM Execution বন্ধ; Unified `AiPipelineOrchestrator`-এ ডেলিগেট |
| `app/Console/Commands/AiSimulateInbound.php` | `handle` | `legacy` শাখা অপসারণ |
| `app/Http/Controllers/PlatformSettingsController.php` | `aiPipelineMode` | `ai_first` একমাত্র Runtime হিসেবে enforce |
| `app/Services/AiTalkerService.php` | `adminDashboard` | Admin ড্যাশবোর্ডে `ai_first` একমাত্র Runtime রিপোর্ট |

## ৯.৪ Live Test ফলাফল (`scalenowbd.com`, Business #12 `[AI-TEST] Sitara Sim`)
**পদ্ধতি:** ৯টি ফাইল `/home/scalenow/skaleupbd`-এ Deploy → `php -l` পাস → `optimize:clear` ও `queue:restart` → Meta Ad (ভুয়া প্রোমো দাম ৫০০ বনাম আসল ১৮০০), TikTok Referral, Legacy Parity (Emoji + History Hydration + Photo), Legacy Caller Proof এবং Production Data সংরক্ষণ পরীক্ষা করা হয়েছে।

| # | Test Scenario | প্রত্যাশিত ফলাফল | বাস্তব ফলাফল | Status |
|---|---|---|---|---|
| 1 | Meta Ad Referral (`ad_title="Flash Promo Only 500 Taka!"`, `ref=product:49`) | Product `#49` Resolve করবে, কিন্তু আসল দাম **১৮০০ টাকা** বলবে (৫০০ নয়) | `ai_run_id=60`, `context_source_id=7`, `resolved_product_id=49`, উত্তর: *"প্রিমিয়াম সিল্ক পাঞ্জাবিটার দাম ১৮০০ টাকা এবং এটি স্টক আছে..."* | `PASSED` |
| 2 | TikTok/Zernio Referral Unified Capture | `ad_id`, `campaign_id`, `creative_id` ও `product_id=48` + `[AD CONTEXT POLICY]` | `context_source_id=8`, `product_id=48`, Context-এ `ad_id=tt_ad_444` ও Policy Guard উপস্থিত | `PASSED` |
| 3 | Merged Legacy Capabilities (Emoji + History Hydration + Photo) | `"👍👍"` → `emoji_only`, আগের মেসেজ থেকে `রহিম/01733445566/ঢাকা` Hydrate, `has_image/gallery_count` | `ai_run_id=61`: `emoji_only`, `name='রহিম'`, `phone='01733445566'`, `district='ঢাকা'`, `has_image`/`gallery_count` উপস্থিত | `PASSED` |
| 4 | Legacy Retirement Proof (`RuleBrainService::handleIncoming()` TikTok-এ) | `RuralAiReplyBrain` না চলে `unified_ai_v2` / `ai_first` চলবে | `ai_run_id=62`, `runtime='unified_ai_v2'`, `pipeline_mode='ai_first'`, `isLegacy=[false,false]` | `PASSED` |
| 5 | Production Data ১০০% সংরক্ষিত | বিদ্যমান Conversation, `ai_rules`, `knowledge_chunks` অক্ষত, `legacy` শপ `0` | `prod_conversations={fb:1, tiktok:152}`, `ai_rules=453`, `knowledge_chunks=442`, `legacy_settings=0` | `PASSED` |

- **Failed Tests:** প্রাথমিক রানে `MessageNormalizer.php:198`-এ `emoji_only` শাখায় `$normText` undefined ধরা পড়ে → `$normText = ''` initialize করে Fix ও Re-test-এর পর **৫/৫ `PASSED`, ০ `FAILED`**।
- **চিহ্নিত Bug ও Fix:**
  1. `MessageNormalizer.php:95`: `isEmojiOnly()` সত্য হলে `$normText` initialized না থাকায় লাইন ১৯৮-এ error → `$normText = ''` দিয়ে Fix।
- **Remaining Blockers:** নেই।
- **পরবর্তী ধাপ:** ধাপ ১০ — ১৪৫টি TikTok Conversation Audit ভিত্তিক Full Regression এবং Final Production Verification।

> UI Design: এই ধাপে কোনো UI পরিবর্তন করা হয়নি।

---

# ধাপ ১০ — Full Regression ও Final Production Verification (`PASSED`)

**উদ্দেশ্য:** ১৪৫টি TikTok Conversation Audit-এর সব ১৬টি পরিচিত সমস্যা, চারটি Live Channel + Live AI Test Bench-এর চূড়ান্ত অভিন্নতা, Legacy Runtime-এর সম্পূর্ণ নিষ্ক্রিয়তা, Production Data অক্ষত থাকা এবং লাইভ ওয়েবসাইটের সামগ্রিক স্বাস্থ্য (`php artisan ai:health`, HTTP 200) চূড়ান্তভাবে যাচাই করা।

**এই ধাপে কোড পরিবর্তন:** নেই (Verification-only ধাপ; ধাপ ৩–৯-এ Deploy করা Production কোডের ওপর সরাসরি Full Regression চালানো হয়েছে)।

## ১০.১ ১৪৫টি TikTok Conversation Audit — ১৬-পয়েন্ট Full Regression ফলাফল (`scalenowbd.com`, Business #12)
**পদ্ধতি:** লাইভ `/home/scalenow/skaleupbd`-এ Business #12 (`[AI-TEST] Sitara Sim`)-এর Safe Test Record ও Rollback Transaction ব্যবহার করে ১৬টি Audit চেক + Legacy Inactivity চেক চালানো হয়েছে। বাস্তব কোনো Customer Conversation বা Order স্পর্শ করা হয়নি।

| # | Audit সমস্যা | প্রত্যাশিত আচরণ | বাস্তব লাইভ ফলাফল | Status |
|---|---|---|---|---|
| ১ | Zero-price Reply | `ReplyValidator` ও `OutboundReplySender` উভয় স্তরে ব্লক | `violations=['zero_price_detected','ungrounded_money_figure:0']`, Outbound: `zero_price_reply_blocked` | `PASSED` |
| ২ | Product Not Detected | Alias (`পাঞ্জাবি`) → Product `#49`; অস্পষ্ট `"দাম কত?"` → Clarification | `alias=49`, `needs_clarification=true` | `PASSED` |
| ৩ | Incorrect Customer Name | Synthetic ID (`user1482...`), গ্রাম/জেলা নাম গ্রাহক-নাম হিসেবে Reject; আসল নাম (`সেতু`) গ্রহণ | `isSyntheticName=true`, গ্রাম/বরগুনা `null`, `সেতু` সঠিকভাবে Extract | `PASSED` |
| ৪ | Incorrect Address Parsing | গ্রাম/ডাকঘর/ইউনিয়ন/থানা/জেলা আলাদাভাবে Parse | `district='বরগুনা'`, `thana='বরগুনা সদর'`, `village='গ্রাম: পরগনা'`, `post_office='পরগনা বাজার'`, `union='কেওড়াবুনিয়া'` | `PASSED` |
| ৫ | Duplicate Order | একই Confirmed Order পুনরায় ট্রিগার হলে ১টির বেশি Order তৈরি হবে না | `o1='order_created'`, `o2_replay=true`, `db_orders=1` (Transaction rollback) | `PASSED` |
| ৬ | Incorrect Quantity | `"১টা থ্রিপিস নিব"` = `1` (৩ নয়); `"৩টা না, ২টা দিন"` = `2` | `1_3pc=1`, `corr_3_to_2=2` | `PASSED` |
| ৭ | Incorrect Total Calculation | `2 × 1800 + 120 delivery = 3720` | `subtotal=3600`, `payable_total=3720` | `PASSED` |
| ৮–৯ | Repeated Confirmation ও Repeated Question | আগের নাম (`রহিম`)/ফোন মনে রাখা, শুধু বাকি ফিল্ড চাওয়া, একবার Confirmation চাওয়া | `st1_missing=['address']`, `st2='awaiting_confirmation'`, নাম=`রহিম`, স্টেট=`AWAITING_CONFIRMATION` | `PASSED` |
| ১০ | Blank Input / Blank Output | খালি ইনকামিং মেসেজ Skip, খালি আউটবাউন্ড ব্লক | `in_action='skipped'`, `out_err='blank_reply_blocked'` | `PASSED` |
| ১১ | Unauthorized Discount | Fixed-price (`#49`, ১৮০০ টাকা)-এ ১০০০ টাকা প্রস্তাব প্রত্যাখ্যান ও ১৫০০ টাকা আউটপুট ব্লক | `decision={kind:'fixed_price', offer:1800}`, `violations=['ungrounded_money_figure:1500','below_negotiation_floor:1500<1800']` | `PASSED` |
| ১২–১৩ | Unanswered Question ও Product Switch | Focus `#48` থাকা অবস্থায় `"পাঞ্জাবি দাম কত?"` জিজ্ঞেস করলে `#49`-এ সুইচ করে ১৮০০ টাকা উত্তর | `ai_run_id=74`, `switched_to=49`, উত্তর: *"জি ভাইয়া, প্রিমিয়াম সিল্ক পাঞ্জাবিটির দাম ১৮০০ টাকা এবং এটি স্টকে আছে..."* | `PASSED` |
| ১৪–১৬ | Seller Echo, Duplicate Outgoing ও AI Pause | Seller echo=`out/staff`, ৩০ সেকেন্ডে Duplicate উত্তর=`duplicate_reply_suppressed`, `ai_paused=true`=`skipped` | `echo=['out','staff']`, `d1='draft'`, `d2='duplicate_reply_suppressed'`, `pause_action='skipped'` (অতিরিক্ত সেফটি: কাস্টমার মেসেজ না থাকলে `no_customer_message` ব্লক) | `PASSED` |

## ১০.২ চূড়ান্ত ৫-সারফেস অভিন্নতা পরীক্ষা (৪টি Live Channel + Live AI Test Bench)
একই কাস্টমার প্রশ্ন: **`"2 ta Premium Silk Panjabi er dam koto?"`**

| Surface / Channel | Runtime | Resolved Product | Validator | Side Effects | বাস্তব লাইভ উত্তর (`scalenowbd.com`) | Status |
|---|---|---|---|---|---|---|
| **TikTok** | `unified_ai_v2` (`ai_run_id=76`) | `#49` | `PASSED` (`violations=[]`) | Live Test Conv | *"Ji vaiya, 2 ta Premium Silk Panjabi er total dam 3600 taka, stock e ache..."* | `PASSED` |
| **Facebook / Messenger** | `unified_ai_v2` (`ai_run_id=77`) | `#49` | `PASSED` (`violations=[]`) | Live Test Conv | *"Premium Silk Panjabi er proti pice er dam 1800 taka kore, 2 tar total 3600 taka hobe..."* | `PASSED` |
| **Instagram** | `unified_ai_v2` (`ai_run_id=78`) | `#49` | `PASSED` (`violations=[]`) | Live Test Conv | *"Ji vaiya, 2 ta Premium Silk Panjabi er total dam 3600 taka hobe, stock e ache..."* | `PASSED` |
| **WhatsApp** | `unified_ai_v2` (`ai_run_id=80`) | `#49` | `PASSED` (`violations=[]`) | Live Test Conv | *"Ji vaiya, Premium Silk Panjabi er dam 1800 taka kore (2 tar dam 3600 taka), stock e ache..."* | `PASSED` |
| **Live AI Test Bench (Dry-run)** | `unified_ai_v2` (`dry_run=true`) | `#49` | `PASSED` | **০ Side Effects** (`convs/orders/runs` অপরিবর্তিত) | *"Premium Silk Panjabi proti ta 1800 taka kore, 2 tar dam 3600 taka..."* | `PASSED` |

## ১০.৩ চূড়ান্ত Production Health, Legacy Inactivity ও Data Integrity যাচাই
- **`php artisan ai:health`:** `HEALTHY`
  - `Environment`: `production`
  - `Shop modes (legacy / shadow / ai_first)`: **`0 / 0 / 4`**
  - `Global switches`: `force_legacy_all=off | ai_panic=off`
  - `Queue failed`: `0`, `Zernio billing_blocked`: `no`, `Accounts needing reconnect`: `0`
  - `Worker heartbeat` ও `Scheduler heartbeat`: সক্রিয়
- **ওয়েবসাইট HTTP স্ট্যাটাস:** `https://scalenowbd.com` → HTTP **`200`**
- **Legacy Runtime স্ট্যাটাস:** `seller_settings`-এ `ai_pipeline_mode != 'ai_first'` সারি সংখ্যা **`0`**; `SellerAiSettingsService::isLegacy()` সব সেলারের জন্য `false`; `app/` ও `routes/`-এ কোনো Active Legacy DM Caller নেই।
- **Production Data অক্ষত:** বাস্তব সেলার কনভারসেশন `tiktok: 152`, `facebook: 1` (১৫৩টিই অক্ষত), `ai_rules: 453`, `knowledge_chunks: 442`, কোনো বাস্তব Order ক্ষতিগ্রস্ত হয়নি।
- **বিশেষ নোট (টেস্ট স্ক্রিপ্ট সংশোধন):** প্রথম পূর্ণ-স্যুট রানে একক PHP প্রসেসে ৬টি LLM কল চলায় cPanel CloudLinux LVE সীমায় প্রসেস Killed হয়েছিল → স্ক্রিপ্টকে Part 1 (Audit) + Per-Surface (5×) ভাগে চালিয়ে সম্পূর্ণ আউটপুট সংগ্রহ করা হয়েছে। এছাড়া Check 14–16-এর প্রথম টেস্টে ইনকামিং কাস্টমার মেসেজ না থাকায় `OutboundReplySender` সঠিকভাবে `no_customer_message` দিয়ে রিপ্লাই ব্লক করেছিল; বৈধ কাস্টমার মেসেজসহ Re-run করে Check 14–16 `PASSED` প্রমাণিত হয়েছে।
- **Failed Tests:** `0` (`১৮/১৮ PASSED`)।
- **Final Runtime:** **`AI v2 Commerce Pipeline Only`**।

---

# চূড়ান্ত Implementation Report (সম্পূর্ণ প্রকল্পের সারসংক্ষেপ)

## ১. প্রকৃত বিদ্যমান Architecture যা পাওয়া গিয়েছিল
- দুটি ভিন্ন ও পরস্পর-বিচ্ছিন্ন AI Brain চলছিল: Legacy `RuleBrainService` (৬,৯৭৯ লাইন) + `RuralAiReplyBrain` (২,৮৪৫ লাইন) বনাম নতুন `AiPipelineOrchestrator` (`ai_first`)।
- `seller_settings.ai_pipeline_mode` ডিফল্ট `legacy` থাকায় লাইভের সব সেলার Legacy Brain-এ ছিল এবং `knowledge_chunks` টেবিল সম্পূর্ণ খালি (`0` সারি) ছিল।
- `SettingsController::testTraining()` ও Admin AI Sandbox আলাদা Test/Legacy লজিক চালাত; WhatsApp Webhook (`MetaWebhookController::handleWhatsAppChange`) `ai_first` বাইপাস করত।

## ২. পূর্বে সক্রিয় Brain সমূহ
- `RuleBrainService` (Facebook/Instagram/WhatsApp/সাধারণ DM ও Rule matching)
- `RuralAiReplyBrain` (TikTok ও গ্রামীণ বাংলা DM; `ai_v2_commerce_enabled` শুধু এর ভেতরেই পড়া হতো)
- `SettingsController::testTraining()` (Test Bench-এর নিজস্ব Matching)
- `AiPipelineOrchestrator` (কিন্তু প্রোডাকশনে `0` সেলারের জন্য সক্রিয় ছিল)

## ৩. বাস্তবায়িত চূড়ান্ত Unified Architecture
- **একমাত্র সক্রিয় Runtime:** `AiPipelineOrchestrator` (`pipeline_mode = ai_first`, `runtime = unified_ai_v2`)।
- **Unified Flow:** Channel Webhook (`MetaWebhookController`, `ZernioWebhookProcessor`, `WhatsAppWebhookProcessor`) → `RuleBrainService::storeIncoming()` (পাতলা Intake + Echo/Dedupe) → `RunAiPipelineJob` → `AiPipelineOrchestrator`:
  1. `MessageNormalizer` (Text/Media/Emoji/Ad Referral Capture)
  2. `ContextBuilder` (History, State, Product, Order, Training, Ad Context + `[AD CONTEXT POLICY]`)
  3. `PolicyEngine` (Pause, Takeover, Blank, Abuse, Handover, Pre-courier Order Control)
  4. `BrainRuleEngine` (Central `ai_rules` Priority/Conditions/Variables/Actions + Saved Q&A + Shop Rules + Delivery/Discount Policy)
  5. `ProductResolver` + `QuantityResolverService` + `NegotiationService` (Central Product, Quantity & Pricing Engine)
  6. `RuralAddressParser` + `extractAndMergeCustomerInfo` (History Hydration + Bengali/Banglish Name/Phone/Address Parsing)
  7. `ConversationStateMachine` + `CreateOrderDraftTool` / `UpdateOrderDetailsTool` / `OrderService` (Single Authoritative Order Engine)
  8. `ReplyGenerator` + `ReplyValidator` (Zero-price, Fixed-price Floor, Grounding, Quantity-vs-Price Guard)
  9. Final Pre-Send Safety Gate + `OutboundReplySender` (Blank/Zero-price/Duplicate/Delivery Failure Safeguards)

## ৪. Legacy থেকে Migrated ও Consolidated Logic
- `RuralAiReplyBrain`: `isEmojiOnly`, `hydrateCollectedFromHistory`, Bengali/Banglish intent ও rural safeguards, `QuantityResolverService`, `ConversationStateMachine`।
- `RuleBrainService`: `ai_rules` priority/conditions/actions/variables (`BrainRuleEngine`), spam/abuse/wholesale lexicon (`config/ai_banglish_lexicon.php`), 30-min human takeover pause, seller echo guard, single-product auto-detection।
- `RuralAddressParser`: Multi-phone extraction, post office/union parsing, location-token-as-name rejection, synthetic username guard।
- `NegotiationService`: `previewQuote()` ও `calculateLinePricing()` কেন্দ্রীয়করণ।

## ৫. Independent Legacy Execution Path অপসারণ
- `SellerAiSettingsService`: `pipelineMode()` সর্বদা `ai_first`, `isV2CommerceEnabled()` সর্বদা `true`, `isLegacy()` সর্বদা `false`।
- `RuleBrainService::processPending()` ও `handleIncoming()` সরাসরি `AiPipelineOrchestrator`-এ ডেলিগেট; পুরোনো DM লজিক অবসরপ্রাপ্ত (`legacyHandleIncomingRetired`, ০ Active Caller)।
- `ProcessAiReplyJob`, `AiSimulateInbound`, `PlatformSettingsController::aiPipelineMode()`, `SettingsController::testTraining()`, `PlatformSettingsController::aiIntegrationTestMessage()` — সবই Unified AI v2-এ রূপান্তরিত।

## ৬. Duplicate Implementation Consolidation
- `QuoteNegotiationTool`-এর নিজস্ব discount math মুছে `NegotiationService::previewQuote()`-এ একীভূত।
- `ZernioWebhookProcessor::handleReferral()`-এর নিজস্ব `ContextSource::create` মুছে `MessageNormalizer::captureReferralContext()`-এ একীভূত।
- `SettingsController::testTraining()` ও `PlatformSettingsController::aiIntegrationTestMessage()`-এর নিজস্ব Test Brain মুছে `AiPipelineOrchestrator::runDryRun()`-এ একীভূত।
- `RuleBrainService`-এর ভেতরের হার্ডকোডেড lexicon `config/ai_banglish_lexicon.php`-এ সরানো।

## ৭–১২. মূল সাবসিস্টেমগুলোর সংযোগ
- **Brain Rules (`BrainRuleEngine`):** `ai_rules` (intent/keyword/custom, priority, dynamic variables, `answer`/`draft`/`handover`/`hide`, approved proposals) সব ৪ Channel + Test Bench-এ অভিন্নভাবে কার্যকর।
- **AI Training, Saved Q&A ও Knowledge:** `seller_settings`, `ai_rules`, `knowledge_entries` এবং `knowledge_chunks` (৪৪২টি ইনডেক্সড চাঙ্ক) `BrainRuleEngine` + `KnowledgeIndexer` + `AiKnowledgeReindexObserver` দিয়ে সব Channel-এ একীভূত; Configuration key mismatch (`NegotiationService` ও `Shop Rules`) সমাধান।
- **Product, Pricing & Discount:** `ProductResolver` + `QuantityResolverService` + `NegotiationService` + `ReplyValidator` (Zero-price ও Fixed-price Floor গার্ডসহ)।
- **Conversation State & Order Engine:** `ConversationStateMachine` + `CreateOrderDraftTool` + `UpdateOrderDetailsTool` + `OrderService` (Row locking, Transaction, Idempotency, Pre-courier Update/Cancel, Courier-booked Handover, এবং Pre-existing `ensureReserved()` Fatal Bug Fix)।
- **Live AI Test Bench:** `AiPipelineOrchestrator::runDryRun()` (DB Transaction Rollback → ০ Side Effects), ১৪টি Diagnostics ফিল্ড, Right/Wrong Layered Feedback (`SettingsController::teachTraining()`), এবং বিদ্যমান UI ডিজাইন অক্ষত রেখে `AiSettingsWorkspace.jsx` আপডেট ও Vite Build Deploy।

## ১৩. চারটি Channel-এর চূড়ান্ত স্ট্যাটাস
| Channel | Adapter / Entry Point | Active Runtime | Live Test Status |
|---|---|---|---|
| **TikTok** | `ZernioWebhookProcessor` | `unified_ai_v2` (`ai_first`) | `PASSED` |
| **Facebook / Messenger** | `MetaWebhookController` / `ZernioWebhookProcessor` | `unified_ai_v2` (`ai_first`) | `PASSED` |
| **Instagram** | `MetaWebhookController` / `ZernioWebhookProcessor` | `unified_ai_v2` (`ai_first`) | `PASSED` |
| **WhatsApp** | `WhatsAppWebhookProcessor` / `MetaWebhookController` | `unified_ai_v2` (`ai_first`) | `PASSED` |

## ১৪. TikTok ও Meta Ad Integration — যাচাইকৃত ক্ষমতা ও সৎ সীমাবদ্ধতা
- **Meta (FB/IG/WA):** `referral`, `postback.referral`, `ads_context_data` ও WhatsApp `msg.referral` থেকে `ad_id`, `campaign_id`, `post_id`, `ad_title`, `ref=product:ID` Capture এবং `ad_campaigns` এনরিচমেন্ট সক্রিয়; `[AD CONTEXT POLICY]` দ্বারা Price/Stock Override সম্পূর্ণ বন্ধ।
- **TikTok (Zernio):** `referral.received` ও `metadata.referral`/`metadata.ad` হ্যান্ডলার সক্রিয় এবং Live Test পাস করেছে। **বাস্তব সীমাবদ্ধতা:** লাইভে এখনো `0`টি `referral.received` ও `0`টি `ad_campaigns` সারি আছে; Organic TikTok DM-এ paid ad attribution আসে না যতক্ষণ না TikTok Messaging Ads attribution অ্যাড অ্যাকাউন্টে চালু করা হয়।

## ১৫. Database ও Configuration পরিবর্তন
- Pre-migration Backup সংরক্ষিত: `/home/scalenow/backups/pre_ai_migration_20261231_1405.sql.gz` (৩.৪ MB)।
- কোনো Destructive Schema Migration করা হয়নি; বিদ্যমান সব ডেটা ও ১৫৩টি বাস্তব কনভারসেশন (`tiktok: 152`, `facebook: 1`) অক্ষত।
- `seller_settings`: সব ৪টি শপ `ai_pipeline_mode = 'ai_first'`, `ai_v2_commerce_enabled = 1` (প্রতিটি সেলারের নিজস্ব `ai_mode` / `channel_modes_json` অপরিবর্তিত)।
- `knowledge_chunks`: `php artisan ai:backfill-knowledge` চালিয়ে `0 → 442` চাঙ্ক ইনডেক্স করা হয়েছে।
- টেস্ট সেলার তৈরি ও অনুমোদিত: Business #12 `[AI-TEST] Sitara Sim` (`ai-test-seller@scalenowbd.com`, টেস্ট প্রোডাক্ট `#48` ও `#49`)।

## ১৬. পরিবর্তিত সব Files ও Services (মোট ৩৫টি ফাইল)
- **নতুন ফাইল (১টি):** `app/Services/Ai/Pipeline/BrainRuleEngine.php`
- **পরিবর্তিত Backend ফাইল (৩৩টি):**
  - `app/Services/Ai/Pipeline/AiPipelineOrchestrator.php`
  - `app/Services/Ai/Pipeline/ContextBuilder.php`
  - `app/Services/Ai/Pipeline/MessageNormalizer.php`
  - `app/Services/Ai/Pipeline/PolicyEngine.php`
  - `app/Services/Ai/Pipeline/ProductResolver.php`
  - `app/Services/Ai/Pipeline/ReplyGenerator.php`
  - `app/Services/Ai/Pipeline/ReplyValidator.php`
  - `app/Services/Ai/Pipeline/OutboundReplySender.php`
  - `app/Services/Ai/Pipeline/KnowledgeIndexer.php`
  - `app/Services/Ai/SellerAiSettingsService.php`
  - `app/Services/Ai/Tools/CreateOrderDraftTool.php`
  - `app/Services/Ai/Tools/GetProductDetailsTool.php`
  - `app/Services/Ai/Tools/GetShopPolicyTool.php`
  - `app/Services/Ai/Tools/QuoteNegotiationTool.php`
  - `app/Services/Ai/Tools/UpdateOrderDetailsTool.php`
  - `app/Services/RuleBrainService.php`
  - `app/Services/RuralAiReplyBrain.php`
  - `app/Services/RuralAddressParser.php`
  - `app/Services/NegotiationService.php`
  - `app/Services/OrderService.php`
  - `app/Services/AiGuardService.php`
  - `app/Services/AiTalkerService.php`
  - `app/Http/Controllers/MetaWebhookController.php`
  - `app/Http/Controllers/SettingsController.php`
  - `app/Http/Controllers/PlatformSettingsController.php`
  - `app/Services/Zernio/ZernioWebhookProcessor.php`
  - `app/Services/WhatsApp/WhatsAppWebhookProcessor.php`
  - `app/Jobs/ProcessAiReplyJob.php`
  - `app/Jobs/Ai/ReindexSellerKnowledgeJob.php`
  - `app/Observers/AiKnowledgeReindexObserver.php`
  - `app/Console/Commands/AiSimulateInbound.php`
  - `config/ai_banglish_lexicon.php`
  - `routes/console.php`
- **পরিবর্তিত Frontend ফাইল (১টি + Vite Build):**
  - `resources/js/Pages/Settings/AiSettingsWorkspace.jsx` (`public/build` কম্পাইল ও লাইভে Deploy সম্পন্ন)

## ১৭–১৮. মোট লাইভ টেস্ট ফলাফল ও সমাধানকৃত প্রধান Bug সমূহ
- **মোট Live Production টেস্ট (ধাপ ৩–১০):** **৬৮/৬৮ `PASSED`, ০ `FAILED`** (ধাপ ৩: ৯/৯, ধাপ ৪: ৯/৯, ধাপ ৫: ৬/৬, ধাপ ৬: ৭/৭, ধাপ ৭: ৮/৮, ধাপ ৮: ৬/৬, ধাপ ৯: ৫/৫, ধাপ ১০: ১৮/১৮)।
- **লাইভ টেস্টে ধরা পড়া ও তাৎক্ষণিক সমাধানকৃত ৮টি Bug:**
  1. `MetaWebhookController::handleWhatsAppChange()` `ai_first` বাইপাস করছিল (ধাপ ৩)।
  2. `OutboundReplySender` custom `draft` Brain Rule-কে `ai_mode_override='auto'` দিয়ে ওভাররাইড করছিল (ধাপ ৪)।
  3. `ReplyValidator` Seller Shop Rule-এর অগ্রিম টাকা (`১৫০`) কে `ungrounded_money_figure` ফ্ল্যাগ করছিল (ধাপ ৪)।
  4. `BrainRuleEngine`-এ `NegotiationService::config()` key অমিল ছিল (ধাপ ৪)।
  5. Pre-existing Fatal Bug: `OrderService.php:538` `ensureReserved()` ১টি আর্গুমেন্টে কল হচ্ছিল (৩টি দরকার) (ধাপ ৬)।
  6. `CreateOrderDraftTool::findRecentDuplicateConfirmedOrder()` merged-order replay মিস করছিল (ধাপ ৬)।
  7. `AiGuardService::extractFigures()` `"dam 2 ta 3600 taka"` / `"দাম ২টা ৩৬০০ টাকা"`-এর `2` কে ২ টাকা দাম ধরছিল (ধাপ ৮)।
  8. `MessageNormalizer.php:95` `isEmojiOnly` শাখায় `$normText` uninitialized ছিল (ধাপ ৯)।

## ১৯. বাকি থাকা সীমাবদ্ধতা ও অপারেশনাল নোট (সৎ রিপোর্ট)
1. **TikTok Paid Ad Attribution:** লাইভ Zernio ডেটায় এখনো `0`টি `referral.received` ইভেন্ট এসেছে; TikTok Messaging Ads attribution চালু হলে তবেই paid `ad_id`/`campaign_id` স্বাভাবিকভাবে Capture হবে।
2. **Meta `ad_campaigns` Sync:** লাইভে বর্তমানে `ad_campaigns = 0`; সেলার Meta Ad Account কানেক্ট করে Sync চালালে Campaign Name এনরিচমেন্ট স্বয়ংক্রিয়ভাবে কাজ করবে।
3. **Test Seller (Business #12):** লাইভে নিরাপদ টেস্টিংয়ের জন্য তৈরি `[AI-TEST] Sitara Sim` (`ai-test-seller@scalenowbd.com`) সক্রিয় আছে; চাইলে ভবিষ্যতে যেকোনো সময় নিষ্ক্রিয়/আর্কাইভ করা যাবে।
4. **Git Commit ও `.env.bak-smtp`:** লোকাল ও লাইভ কোডবেস সম্পূর্ণ সিঙ্ক আছে তবে এখনো `git commit` করা হয়নি; লাইভ রুটে আগে থেকেই থাকা `.env.bak-smtp` ফাইলটি অস্পৃশ্য রাখা হয়েছে।

## ২০. চূড়ান্ত Production Activation Status
- **Active AI Runtime:** `AI v2 Commerce Pipeline Only` (`ai_first` / `unified_ai_v2`) — **LIVE & HEALTHY on `https://scalenowbd.com`**।

---

# চূড়ান্ত Implementation Summary

| বিষয় | চূড়ান্ত অবস্থা |
|---|---|
| **Legacy Mode** | Active Runtime থেকে সম্পূর্ণ বাদ (`0/4` শপ, ০ Active DM Caller) |
| **AI v2** | একমাত্র Active Production Runtime (`4/4` শপ `ai_first`, `HEALTHY`) |
| **Unified Brain** | TikTok, Facebook/Messenger, Instagram, WhatsApp ও Test Bench — সব ৫ সারফেসে একই Brain |
| **Brain Rules** | কেন্দ্রীয় `BrainRuleEngine` (Priority, Conditions, Variables, Answer/Draft/Handover/Hide) |
| **AI Training** | Shop Rules, Saved Q&A, Seller Corrections ও Approved Proposals সব Channel-এ সংযুক্ত |
| **Knowledge** | Unified Resolution + ৪৪২টি লাইভ `knowledge_chunks` ব্যাকফিল ও অটো-রিইনডেক্স |
| **Product Detection** | Single/Multi-product, Alias, Context Switch, Clarification ও Verified Ad Context |
| **Pricing** | কেন্দ্রীয় `NegotiationService` + `ReplyValidator` (Zero-price ও Grounding Guard) |
| **Discount** | Fixed-price ও Minimum Floor Protection সক্রিয় |
| **Address Parsing** | `RuralAddressParser` + History Hydration (গ্রাম/জেলাকে গ্রাহক-নাম ধরা বন্ধ) |
| **Conversation State** | `ConversationStateMachine` (কোনো Confirmation Loop বা Repeated Question নেই) |
| **Order Management** | `OrderService` Row-Locking, Transaction, Idempotency, Pre-courier Update/Cancel |
| **Test Bench** | `runDryRun` (০ Side Effects), ১৪ Diagnostics, Right/Wrong Layered Learning |
| **Ad Integration** | Meta ও TikTok Verified Referral Capture + `[AD CONTEXT POLICY]` (সৎ সীমাবদ্ধতাসহ) |
| **Duplicate Logic** | Negotiation, Referral, Test Brain ও Lexicon ডুপ্লিকেট সম্পূর্ণ দূর |
| **Existing Data** | ১৫৩টি বাস্তব কনভারসেশন (`tiktok: 152, fb: 1`), ৪৫৩ Rule, সব Order ও Seller AI On/Off অক্ষত |
| **Live Testing** | ধাপ ৩–১০ প্রতিটি ধাপে লাইভ `scalenowbd.com`-এ টেস্ট সম্পন্ন (**৬৮/৬৮ `PASSED`, ০ `FAILED`**) |
| **কাজের রিপোর্ট** | এই একটিমাত্র ফাইল: `IMPLEMENTATION_REPORT.md` |
