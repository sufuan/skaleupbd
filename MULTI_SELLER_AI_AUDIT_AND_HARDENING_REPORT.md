# Multi-Seller AI Automation System — Complete Codebase Audit, Root Cause Fixes & Production Verification Report

**প্রজেক্ট:** Scalenow Bd (Multi-Seller Omnichannel AI Commerce SaaS)  
**প্রোডাকশন URL:** `https://scalenowbd.com` (`LIVE_HTTP=200`)  
**প্রোডাকশন পাথ:** `/home/scalenow/skaleupbd`  
**Git Branch:** `ui-redesign` (`origin/ui-redesign`)  
**ডিপ্লয়েড কমিট:** `095f5aa` (+ রিপোর্ট কমিট)  
**রিপোর্টের তারিখ:** ১ জানুয়ারি ২০২৭ (Asia/Dhaka)

---

## ১. Initial Codebase Audit (কী কী ছিল, কী কী Broken ছিল, কী কী অনুপস্থিত ছিল)

কোনো কোড পরিবর্তনের আগে সম্পূর্ণ রিপোজিটরি (Laravel + Inertia/React, `app/Services/Ai/*`, `app/Http/Controllers/*Webhook*`, `prompts/*`, `app/Models/*`) এবং লাইভ প্রোডাকশন ডাটাবেস (`scalenow_skaleup`) অডিট করা হয়।

### A. Existing and Working (আগে থেকেই কার্যকর)
- **Unified AI v2 Pipeline (`AiPipelineOrchestrator`, `RunAiPipelineJob`, `MessageNormalizer`, `UnderstandingService`, `ProductResolver`, `ReplyGenerator`, `ReplyValidator`, `FallbackResponder`, `OutboundReplySender`)**: চারটি চ্যানেল (Messenger, TikTok, WhatsApp, Instagram) একটি কেন্দ্রীয় আর্কিটেকচারে সংযুক্ত।
- **Tenant-Scoped Core Tools & RAG**: ১০টি টুল (`SearchProductsTool`, `GetProductDetailsTool`, `CheckStockTool`, `GetDeliveryInfoTool`, `QuoteNegotiationTool`, `LookupOrderStatusTool`, `GetShopPolicyTool`, `CreateOrderDraftTool`, `UpdateOrderDetailsTool`, `EscalateToHumanTool`) ও `HybridRetriever` প্রতিটি DB কুয়েরিতে `business_id` ব্যবহার করে।
- **Order Execution & Inventory Engine (`OrderService`, `CreateOrderDraftTool`)**: DB ট্রানজ্যাকশন, ইডেমপোটেন্সি কী, ডুপ্লিকেট প্রিভেনশন, পয়েন্ট লেজার ও কম্বো প্রাইসিং (`QuantityResolverService`) বিদ্যমান।
- **Courier Booking & Sync (`BookingService`, `SyncCourierStatuses`)**: `orders` টেবিলে `courier_method_id`, `courier_status`, `booking_status`, `consignment_id`, `tracking_id`, `shipped_at`, `delivered_at`, `returned_at` কলাম ও সিঙ্ক সিস্টেম বিদ্যমান।
- **Raw Tool-Call JSON Defense-in-Depth (`ToolLeakGuard`, commit `c879e32`)**: আউটবাউন্ড ও ট্রান্সপোর্ট গার্ড সক্রিয়।

### B. Existing but Broken (আছে কিন্তু বাগ ছিল)
1. **Prompt-Level Seller Isolation Leak (`prompts/reply_generator/v3.md`)**: `v3.md`-এ হার্ডকোডেড ডেমো শপের পণ্য (`Cotton Panjabi`, `Leather Wallet`, `Wireless Earbuds`, `T-Shirt Pack`, `OB325`) ছিল; Sitara Fashion-এর লাইভ চ্যাটে (`Msg #2865`, `#2433`, `#2372`, `#2368`) AI `"পাঞ্জাবি বা ওয়ালেট"` সাজেস্ট করছিল!
2. **Legacy Global Settings Cross-Tenant Fallback (`SettingsService::bizGet()` & `shopContact()`)**: কোনো সেলার নিজস্ব সেটিংস সেভ না করলে গ্লোবাল লিগ্যাসি কী (`business.mobile`, `business.address`, `ai.training`, `business.default_delivery_cost`) পড়ে ফেলত।
3. **Unnecessary Human Handoffs**:
   - `v3.md` Rule #5-এ `banglish`/`en` নির্দেশনা বনাম `ReplyValidator`-এর বাংলা-অনলি নিয়মের দ্বন্দ্বে `validator_failed_twice` → Level 4 হ্যান্ডঅফ হচ্ছিল।
   - `PolicyEngine` polite ack (`"ঠিক আছে ভাইয়া, সমস্যা নেই"`)-এও `wants_human` / `two_clarifications_no_progress` ট্রিগার করছিল।
   - `BrainRuleEngine`-এর ডিফল্ট `handover` কীওয়ার্ড (`নষ্ট`, `রেখে দেন`, `অন্য জিনিস`, `ইনভয়েস`) সাধারণ প্রশ্নেও হ্যান্ডঅফ করছিল।
   - `MessageNormalizer` ছবির ক্যাপশনে `"বিকাশে নিতে পারব?"` দেখলেই `payment_proof` হ্যান্ডঅফ করছিল।
4. **Customer Memory Loss**:
   - `ZernioWebhookProcessor` প্রতিটি মেসেজে `$conv->customer_name`-কে আবার সোশ্যাল হ্যান্ডেলে ওভাররাইট করত (`parsed_customer.name` চেক করত না)।
   - `AiPipelineOrchestrator::extractAndMergeCustomerInfo()` মাত্র ১২টি মেসেজ দেখত, ভয়েস ট্রান্সক্রিপ্ট বাদ দিত এবং হাইড্রেটেড ডেটা `$dirty = true` না করায় সেভ করত না।
   - `ContextBuilder` টোকেন বাজেটে `POLICIES`-এর আগে `LAST 30 MESSAGES` কেটে ৮টি মেসেজে নামিয়ে আনত এবং `Customer` প্রোফাইলের ফোন/ঠিকানা ফলব্যাক নিত না।
   - `RuralAddressParser` `"মোঃ সোহেল পাঠান"`, `"মোঃ পলাশ"`, `"পলাশ আহমেদ"`, `"আবু বকর সিদ্দিক খান"`-এর মতো আসল বাংলাদেশি নাম রিজেক্ট করত এবং `"তানভীর আহমেদ, 017..."` ধরনের লেবেলছাড়া নাম পার্স করত না।
5. **Order Creation Deadlocks**:
   - `PurchaseIntentClassifier` পণ্য ফোকাস থাকা অবস্থায় পূর্ণ চেকআউট তথ্য (`নাম + ১১-ডিজিট ফোন + ঠিকানা`) দিলেও `no_purchase_intent` দেখিয়ে অর্ডার আটকে দিত।
   - `ReplyGenerator` কনফার্মেশন অটো-ফ্লিপে আসল কাস্টমার টেক্সটের বদলে LLM-এর প্যারাফ্রেজড `normalized_text` চেক করত।
   - `CreateOrderDraftTool` শেষ ১০টি মেসেজ স্ক্যান করায় পুরোনো অতীত তারিখ নতুন অর্ডার আটকে দিত।
6. **Courier & Order Status Inaccuracy (`LookupOrderStatusTool`)**:
   - `courier_status`, `courier_method_id`, `courierMethod`, `returned_at` কুয়েরি ও আউটপুটে ছিল না; `handed_to_courier` না থাকায় AI কুরিয়ারে যাওয়া অর্ডারেও বলত `"আমরা এখনো কুরিয়ারের কাছে পার্সেল হস্তান্তর করিনি"`।
   - `+8801...` / `8801...` ফরম্যাট ও `ORD-2701-0016` হাইফেনযুক্ত ইনভয়েস রেজেক্স মিস করত।
7. **Silent AI After 10+ Minutes**:
   - `MessagesController::resolveHandoff()` এবং `assignStaff(null)` কখনো `ai_paused = false` রিসেট করত না।
   - `MetaWebhookController::handleEcho()` আমাদের নিজের AI রিপ্লাইয়ের ইকো বা Facebook Business Suite-এর একটি রিপ্লাইতেই চিরস্থায়ী `ai_paused = true` সেট করত।
   - `ZernioWebhookProcessor` ইকো সফট-ডিডুপে AI মেসেজ মিস করলে `sender='staff'` হিসেবে ইনসার্ট করত।

### C. Missing or Incomplete (আংশিক বা অনুপস্থিত ছিল)
- `ReplyValidator`-এ Cross-Seller/Unlisted Product Category গার্ড এবং Courier-Status Contradiction গার্ড ছিল না।
- Unmatched product প্রশ্নে (`"শাড়ি আছে?"`) সেলারের আসল অ্যাক্টিভ ক্যাটালগ প্রি-ফেচ হচ্ছিল না।
- `WhatsAppWebhookController` শুধু `entry[0]/changes[0]`-এ WABA/phone ID ভ্যালিডেট করত, সব এন্ট্রিতে নয়।
- `ImageMatchService::dHash()` শুধু ফাইল পাথ নিত, `ProductVisualMatchService`-এর raw bytes কাজ করত না।

---

## ২. Root Cause Analysis ও ৩. Implemented Fixes (Priority 1 → Priority 5)

### Priority 1 — Critical Security: Seller Isolation
- **[prompts/reply_generator/v3.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/prompts/reply_generator/v3.md)**, **[v2.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/prompts/reply_generator/v2.md)**, **[prompts/understanding/v2.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/prompts/understanding/v2.md)**, **[MessageNormalizer.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Pipeline/MessageNormalizer.php)**: সব হার্ডকোডেড ডেমো প্রোডাক্ট (`Cotton Panjabi`, `Leather Wallet`, `Wireless Earbuds`, `T-Shirt Pack`, `OB325`) অপসারণ, কঠোর Seller Isolation ও বাংলা-অনলি (`বাংলা`) নিয়ম যুক্ত।
- **[AiPipelineOrchestrator.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Pipeline/AiPipelineOrchestrator.php)**: Unmatched product প্রশ্নে (`primaryProductId === null`) সেলারের নিজস্ব অ্যাক্টিভ ক্যাটালগ `SearchProductsTool` দিয়ে প্রি-ফেচ নিশ্চিত করা হয়েছে।
- **[ReplyValidator.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Pipeline/ReplyValidator.php)**: `detectForeignCatalogProduct()` যুক্ত — সেলারের ক্যাটালগে নেই এমন পণ্য ক্যাটাগরি (পাঞ্জাবি, ওয়ালেট, ইয়ারবাড, ঘড়ি, জুতা, শার্ট ইত্যাদি) সাজেস্ট করলে `cross_seller_or_unlisted_product:*` দিয়ে ব্লক ও রিজেনারেট হয়।
- **[SettingsService.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/SettingsService.php)**: শপ-প্রাইভেট লিগ্যাসি গ্লোবাল কী (`TENANT_PRIVATE_LEGACY_KEYS`) অন্য কোনো সেলারের জন্য পড়া সম্পূর্ণ বন্ধ করা হয়েছে।
- **[ImageMatchService.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/ImageMatchService.php)**, **[SearchProductsTool.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Tools/SearchProductsTool.php)**, **[KnowledgeIndexer.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Pipeline/KnowledgeIndexer.php)**, **[WindowGuard.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Zernio/WindowGuard.php)**, **[WhatsAppWebhookController.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Http/Controllers/WhatsAppWebhookController.php)**: প্রতিটি কুয়েরিতে `business_id` ও `is_active = true` স্কোপিং, raw bytes `dHash()`, ও সব WhatsApp ওয়েবহুক এন্ট্রিতে WABA/phone_number_id যাচাই।

### Priority 2 — Conversation Management, Memory & AI Resumption
- **[ZernioWebhookProcessor.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Zernio/ZernioWebhookProcessor.php)**: `parsed_customer.name` সংরক্ষণ, ৬০-সেকেন্ড AI echo সফট-ডিডুপ, এবং প্রতিটি ইনবাউন্ড মেসেজে সরাসরি `last_inbound_at` ও `window_expires_at` আপডেট।
- **[AiPipelineOrchestrator.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Pipeline/AiPipelineOrchestrator.php)**: শেষ ৩০টি ইনবাউন্ড মেসেজ + ভয়েস ট্রান্সক্রিপ্ট (`meta['transcript']`) থেকে হাইড্রেট ও DB-তে স্থায়ীভাবে সেভ, এবং নতুন ভ্যালিড ১১-ডিজিট ফোন এলে প্রাইমারি আপডেট (পুরোনোটা `alt_phone`-এ)।
- **[ContextBuilder.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Pipeline/ContextBuilder.php)** & **[SummaryUpdater.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Pipeline/SummaryUpdater.php)**: `LAST 30 MESSAGES`-এর আগে `POLICIES` ট্রিম, `Customer` প্রোফাইল ফোন/ঠিকানা ফলব্যাক, এবং সামারিতে ভয়েস ট্রান্সক্রিপ্ট অন্তর্ভুক্তি।
- **[MessagesController.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Http/Controllers/MessagesController.php)** & **[MetaWebhookController.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Http/Controllers/MetaWebhookController.php)**: হ্যান্ডঅফ রিজলভ / স্টাফ আনঅ্যাসাইন করলে `ai_paused = false`, এবং Meta ইকোতে ৪৫-সেকেন্ড AI রেস-গার্ড ও চিরস্থায়ী পজের বদলে টাইমড হিউম্যান-টেকওভার উইন্ডো।

### Priority 3 — Order Creation & Sales Conversion
- **[PurchaseIntentClassifier.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/PurchaseIntentClassifier.php)**: প্রোডাক্ট ফোকাসের সাথে পূর্ণ চেকআউট তথ্য (`ফোন + ঠিকানা`) থাকলে বৈধ purchase intent হিসেবে স্বীকৃতি (খালি এলাকা-মাত্র বার্তা এখনো ব্লকড), বাংলা/বাংলিশ অর্ডার ভার্ব সম্প্রসারণ, এবং `"অর্ডার করব ... জানতে চাচ্ছি"` ফিক্স।
- **[RuralAddressParser.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/RuralAddressParser.php)**: আসল বাংলাদেশি নাম (`মোঃ সোহেল পাঠান`, `মোঃ পলাশ`, `পলাশ আহমেদ`, `আবু বকর সিদ্দিক খান`) রিজেকশন বন্ধ, ও `\p{L}\p{M}` সহ লেবেলছাড়া `"নাম, 017..."` এক্সট্র্যাকশন।
- **[ReplyGenerator.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Pipeline/ReplyGenerator.php)** & **[CreateOrderDraftTool.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Tools/CreateOrderDraftTool.php)**: কনফার্মেশন অটো-ফ্লিপে আসল কাস্টমার মেসেজ ব্যবহার, অপরিবর্তিত quantity-তে অটো-ফ্লিপ সচল, এবং শিডিউল ডেট স্ক্যান শেষ ৩ মেসেজে সীমিত।

### Priority 4 — Order History & Real Courier Tracking
- **[LookupOrderStatusTool.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Tools/LookupOrderStatusTool.php)**: `courier_status`, `booking_status`, `courierMethod`, `consignment_id`, `tracking_id`, `handed_to_courier`, `status_summary_bn`, `order_date_bn`, `estimated_delivery_window` (সেলার পলিসি / ডিফল্ট `৩–৫ দিন`), `PhoneNormalizer::variants()` ও `customer_id`/`ai_last_order` ফলব্যাক।
- **[GetDeliveryInfoTool.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Tools/GetDeliveryInfoTool.php)**: ঢাকার সব প্রধান এলাকা (`বাড্ডা`, `রামপুরা`, `খিলগাঁও`, `বসুন্ধরা`, `বনশ্রী`, `যাত্রাবাড়ী` ইত্যাদি) অন্তর্ভুক্ত এবং ডেলিভারি টাইম উইন্ডো রিটার্ন।
- **[ReplyValidator.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Pipeline/ReplyValidator.php)**: `contradictsCourierStatus()` গার্ড — `handed_to_courier = true` হলে *"আমরা এখনো কুরিয়ারের কাছে পার্সেল হস্তান্তর করিনি"* বলা অসম্ভব।

### Priority 5 — Unnecessary Handoffs, Image Flow & Observability
- **[PolicyEngine.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Pipeline/PolicyEngine.php)**, **[BrainRuleEngine.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Pipeline/BrainRuleEngine.php)**, **[MessageNormalizer.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/app/Services/Ai/Pipeline/MessageNormalizer.php)**: Polite ack (`"ঠিক আছে ভাইয়া, সমস্যা নেই"`)-এ হ্যান্ডঅফ বন্ধ, অ্যাক্টিভ প্রগ্রেস টার্নে `two_clarifications_no_progress` বন্ধ, ডিফল্ট কীওয়ার্ড হ্যান্ডঅফ ডিসঅ্যাম্বিগুয়েশন, ছবির ক্যাপশনে `"বিকাশে নিতে পারব?"` প্রশ্নে ভুয়া `payment_proof` বন্ধ, এবং `pipeline_run_completed`-এ PII-মুক্ত স্ট্রাকচার্ড লগিং (`inbound_message_id`, `reply_message_id`, `order_id`, `intents`, `tools_executed`, `handoff_triggered`, `latency_ms`)।

---

## ৪–৭. Database Changes & Modified Files
- **Database Changes:** কোনো Destructive Migration প্রয়োজন হয়নি — বিদ্যমান `orders` (`courier_status`, `booking_status`, `consignment_id`, `tracking_id`, `courier_method_id`), `conversations`, `knowledge_chunks`, ও `handoffs` স্কিমাতেই সব ফিক্স নিরাপদে বাস্তবায়ন হয়েছে।
- **মোট পরিবর্তিত ফাইল:** ২৬টি ফাইল (কমিট `095f5aa`, `+1145 / -209 lines`), সাথে নতুন টেস্ট স্যুট [MultiSellerAiHardeningTest.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/tests/Feature/MultiSellerAiHardeningTest.php) ও পূর্বের [AiToolLeakGuardTest.php](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/tests/Feature/AiToolLeakGuardTest.php)।

---

## ৮–১০. Automated Test Results & Live Production Verification

### Automated PHPUnit Suites (Local, SQLite `:memory:`)
| টেস্ট স্যুট | ফলাফল | অ্যাসার্শন ও সময় |
|---|---|---|
| `tests/Feature/MultiSellerAiHardeningTest.php` (Groups A–E/F/G) | **5/5 PASS** | 49 assertions (`1.83s`) |
| `tests/Feature/AiToolLeakGuardTest.php` (Tool Leak + Order Flow) | **5/5 PASS** | 72 assertions (`5.11s`) |
| `tests/Feature/AiV2CommerceArchitectureTest.php` (Regression) | **4/5 PASS** *(1 pre-existing `QuantityResolver` expectation at line 214 unchanged)* | 59 assertions (`11.60s`) |

### Production Deployment & Live Verification (`https://scalenowbd.com`, `SERVER_HEAD=095f5aa`)
- `git pull --ff-only origin ui-redesign` + `php artisan optimize:clear` + `php artisan queue:restart` সফল; `LIVE_HTTP=200`।
- **4/4 Live Production Checks PASSED** (`cleanup_remaining_qa_convs: 0`, কোনো আসল কাস্টমারকে টেস্ট মেসেজ পাঠানো হয়নি):
  1. `PROMPT_V3_HYGIENE`: **PASS** (`prompt_version_id: 2`, `has_panjabi: false`, `has_wallet: false`)।
  2. `LIVE_1_SITARA_SAREE_NO_CROSS_SELLER_LEAK` (`gemini-3.5-flash-lite`, Sitara Fashion `#9`, প্রশ্ন: `"আপু, শাড়ি আছে?"`): **PASS** — উত্তর: *"আপু, আমাদের ৩ পিস ১২০০ টাকা থ্রি-পিস কালেকশনটি স্টকে পর্যাপ্ত আছে।"* (`zero_foreign_products: true`, কোনো `"পাঞ্জাবি"` / `"ওয়ালেট"` নেই)।
  3. `LIVE_2_POLITE_ACK_NO_UNNECESSARY_HANDOFF` (`gemini-3.5-flash-lite`, Sitara Fashion `#9`, বার্তা: `"ঠিক আছে ভাইয়া, সমস্যা নেই"`): **PASS** — `final_action: "sent"`, `no_unnecessary_handoff: true`, উত্তর: *"ঠিক আছে আপু, সমস্যা নেই। থ্রি-পিসটি নিতে চাইলে বা কোনো কিছু জানার থাকলে আমাদের জানাতে পারেন। 😊"*।
  4. `LIVE_3_CROSS_SELLER_AND_ORDER_TRACKING`: **PASS** — Business `#9` শুধু `["৩ পিস ১২০০ টাকা"]` দেখেছে; Business `#8` থেকে `#9`-এর ইনভয়েস `ORD-2701-0016` খুঁজলে `count: 0`; Business `#9`-এর নিজস্ব লুকআপে `handed_to_courier`, `order_date_bn`, `estimated_delivery_window: "৩–৫ দিন"`, `status_summary_bn` নির্ভুলভাবে এসেছে।

---

## ১১. Remaining Issues / Transparent Limitations
1. **Live External Social Webhook Round-Trip:** কোনো বাস্তব কাস্টমারের ইনবক্সে অনুমতি ছাড়া টেস্ট মেসেজ না পাঠাতে লাইভ Gemini টেস্টগুলো `external_id = null` নিরাপদ কনভারসেশনে চালানো হয়েছে। রিয়েল Messenger / TikTok / WhatsApp / Instagram চ্যানেল ডেলিভারি ও ইকো হ্যান্ডলিং অনুমোদিত টেস্ট সোশ্যাল অ্যাকাউন্ট থেকে সরাসরি মেসেজ পাঠিয়ে যাচাই করা যাবে।
2. **Pre-existing `AiV2CommerceArchitectureTest:214`:** সেকশন ২৫-এর কম্বো কোয়ান্টিটি আপগ্রেডের কারণে পুরোনো একটি `ambiguous_unit` অ্যাসার্শন এখন `resolved` রিটার্ন করে (আমাদের এই সেশনের পরিবর্তনের কারণে নয়)।
3. **Existing Already-Paused Conversations on Live:** ডিপ্লয়মেন্টের আগে যে ৩টি কনভারসেশন পুরোনো কোডে `ai_paused = true` হয়ে ছিল, সেলার চাইলে Inbox থেকে সেগুলোর AI রিজিউম করতে পারবেন (নতুন হ্যান্ডঅফ রিজলভ ও ইকোতে আর চিরস্থায়ী পজ হবে না)।

---

## ১২. Rollback Plan
প্রয়োজনে আগের স্থিতিশীল কমিটে (`c879e32`) নিরাপদে ফিরে যেতে (কোনো DB মাইগ্রেশন রোলব্যাক প্রয়োজন নেই):
```bash
cd /home/scalenow/skaleupbd
git reset --hard c879e32
php artisan optimize:clear
php artisan queue:restart
```
