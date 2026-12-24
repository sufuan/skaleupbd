# Scalenow Bd — সম্পূর্ণ Module-ভিত্তিক কোডবেস স্ক্যান রিপোর্ট (বাংলা)

> **মোড:** ১০০% Read-Only (কোনো অ্যাপ ফাইল পরিবর্তন, ডিলিট বা তৈরি করা হয়নি)  
> **ব্রাঞ্চ / Commit:** `ui-redesign` (`2efcf50` → অডিট কমিট `e5d16f2`)  
> **সিমুলেশন নোট:** এটি সিমুলেশন সাইট হওয়ায় ডামি ডেটা ও এখনো চালু না-হওয়া অপশনাল ফিচার স্বাভাবিক হিসেবে ধরা হয়েছে।

---

## মডিউল (Module) কী?

সহজ ভাষায়, পুরো **Scalenow Bd** হলো একটি বড় অনলাইন দোকান ব্যবস্থাপনার সফটওয়্যার। এর একেকটা আলাদা কাজের অংশকে একেকটা **মডিউল (Module)** বলে — যেমন দোকানে আলাদা আলাদা ডেস্ক থাকে:
- অর্ডার নেওয়ার ডেস্ক → **Orders & POS**
- গুদাম ও মালপত্রের ডেস্ক → **Products & Inventory**
- ক্রেতার খাতা → **Customers**
- কাস্টমার চ্যাট ও AI উত্তর → **Messages & AI**
- কুরিয়ার পাঠানো → **Courier & Delivery**
- টাকা-পয়সার হিসাব → **Finance**
- নিজস্ব ওয়েবসাইট ও WooCommerce → **Storefront**

---

## ১. Orders ও POS (অর্ডার ও কাউন্টার সেল)
- **কী কী আছে:** ৩৭টি অর্ডার রাউট ও ৬টি POS রাউট। পেজসমূহ: `Orders/` (`Dashboard`, `Index`, `Create`, `Show`, `PosIndex`, `AutoPick`, `AutoCall`, `BlockList`, `Preorders`, `SuperEdit`, `Invoice`, `PackingSlip`) এবং `Pos/Index.jsx`। ব্যাকএন্ড: `OrderController.php` (1,801 লাইন), `OrderToolsController.php`, `OrderService.php` (1,482 লাইন), `PosController.php`।
- **কী কী কাজ করে:** নতুন অর্ডার তৈরি, এক্সপোর্ট, বাল্ক স্ট্যাটাস পরিবর্তন, ইনভয়েস ও প্যাকিং স্লিপ, আইটেম যোগ/বাদ/এডিট, অ্যাডভান্স রিফান্ড, আর্কাইভ/আনআর্কাইভ, ব্লক লিস্ট, প্রি-অর্ডার নোটিফাই, অটো-পিক ও অটো-কল লিস্ট, এবং দোকানের কাউন্টার থেকে POS বিক্রি/বাকি আদায়/রিটার্ন।
- **কোনটা ঠিক আছে:**
  - `OrderService` ও `TokenService`-এ `DB::transaction()` + `lockForUpdate()` ব্যবহার করে সার্ভার-সাইড প্রাইস ও পয়েন্ট কাটার হিসাব নিরাপদ।
  - শূন্য পয়েন্ট (zero balance) হলেও পুরনো অর্ডারের লাইফসাইকেল (`approve`, `bulkStatus`, `update`, `delivery`, `refundAdvance`) চালু থাকে (`TokenGate.php:51-55`)।
- **কোনটা ঠিক নেই / সমস্যা:**
  - **`Q3-001` (P1):** `OrderService::nextInvoice()` (`:36-45`) **গ্লোবাল** `business.invoice_seq` কী ব্যবহার করে — শপ-আইসোলেশন ও রেস-কন্ডিশন ঝুঁকি।
  - **`Q3-005` (P2):** Auto Pick-এ claim lock নেই (`orders` টেবিলে `picked_by`/`picked_at` নেই)।
  - **`Q0-001` (P2):** JS ইউনিট টেস্ট `orderHelpers.test.mjs:100` ফেইল (`null !== 100` — স্টেল টেস্ট assertion)।
  - বিশাল ফাইল: `OrderController.php` (1,801), `OrderService.php` (1,482), `Orders/Show.jsx` (2,107), `Pos/Index.jsx` (1,827)।

---

## ২. Products ও Inventory (পণ্য, ভ্যারিয়েন্ট ও স্টক)
- **কী কী আছে:** ৩৪টি রাউট। পেজসমূহ: `Inventory/` (`Dashboard`, `Products`, `AddProduct`, `Ledger`, `Branches`, `Warranty`, `ProductPurchaseHistory`)। ব্যাকএন্ড: `InventoryController.php` (1,388 লাইন), `InventoryOpsController.php`, `StockService.php`, `ImageMatchService.php`।
- **কী কী কাজ করে:** পণ্য ও ভ্যারিয়েন্ট তৈরি/এডিট/কপি/ডিলিট, কম্বো পণ্য, CSV ইমপোর্ট-এক্সপোর্ট ও টেমপ্লেট, ক্যাটাগরি/ব্র্যান্ড ম্যানেজমেন্ট, স্টক অ্যাডজাস্ট ও রিকনসাইল, স্টক লেজার, মাল্টি-ব্রাঞ্চ ও স্টক ট্রান্সফার, এবং ওয়ারেন্টি ক্লেইম।
- **কোনটা ঠিক আছে:**
  - ভ্যারিয়েন্ট ও কম্বো স্টকের হিসাব আলাদাভাবে `Product::available()` থেকে নেওয়া হয়, `StockService`-এ `lockForUpdate()` আছে।
  - CSV টেমপ্লেট ডাউনলোড, বাল্ক ইমপোর্ট ও ছবি ম্যাচিং চালু আছে।
- **কোনটা ঠিক নেই / সমস্যা:**
  - **`Q4-001` (P0 — SSRF ঝুঁকি):** `InventoryController::storeRemoteImage()` (`:940-946`) `SafeHttp`/`IpGuard` ছাড়াই যেকোনো URL ডাউনলোড করে।
  - **`Q4-009` (P3):** পুরো কোডবেসে একমাত্র `dangerouslySetInnerHTML` (`Inventory/Products.jsx:722`, প্যাজিনেশন লেবেল)।
  - বিশাল ফাইল: `InventoryController.php` (1,388) ও `Inventory/Products.jsx` (1,268)।

---

## ৩. Customers (ক্রেতা ব্যবস্থাপনা)
- **কী কী আছে:** ৯টি রাউট। পেজসমূহ: `Customers/` (`Index`, `Show`, `Upload`)। ব্যাকএন্ড: `CustomersController.php` (382 লাইন)।
- **কী কী কাজ করে:** ক্রেতার তালিকা, নতুন ক্রেতা যোগ/আপডেট/ডিলিট, স্যাম্পল CSV ডাউনলোড ও বাল্ক আপলোড, ব্ল্যাকলিস্ট টগল, মোট অর্ডার, ডেলিভার্ড/রিটার্নড সংখ্যা, সাকসেস রেট, খরচ (spent) ও POS বাকি (due) হিসাব।
- **কোনটা ঠিক আছে:**
  - `aggregatesFor()` (`CustomersController.php:50-85`) এক গ্রুপড কোয়েরিতে সব ক্রেতার হিসাব আনে (N+1 ফিক্সড)।
  - ডেলিভার্ড বনাম রিটার্নড আলাদা রাখা হয়েছে, তাই পেন্ডিং/ক্যানসেল্ড অর্ডার ভুল করে "রিটার্নড" হিসেবে ধরা হয় না।
- **কোনটা ঠিক নেই / সমস্যা:**
  - **`Q2-002` (P1):** কোনো Global Tenant Scope না থাকায় প্রতিটি কোয়েরিতে হাতে `business_id` ফিল্টার করতে হয়।

---

## ৪. Messages ও AI Auto Reply (ইনবক্স, কমেন্ট, চ্যানেল ও AI)
- **কী কী আছে:** ৩৪টি মেসেজ রাউট + Settings-এর AI ও চ্যানেল রাউট। পেজসমূহ: `Messages/` (`Inbox`, `Comments`, `AiActivity`), `Help/` (`FacebookSetup`, `WhatsAppSetup`, `TikTokSetup`), `Settings/` (`AiSettingsWorkspace`, `ZernioMessengerCard`, `FacebookChannelCard`, `AdminZernioStatus`, `ZernioSettingsCard`)। ব্যাকএন্ড: `MessagesController.php` (1,643 লাইন), `CommentsController.php`, `RuleBrainService.php` (6,379 লাইন), নতুন AI পাইপলাইন (`app/Services/Ai/Pipeline/` — ১৬ ফাইল, `Tools/` — ১১ ফাইল), WhatsApp (৬ ফাইল), Zernio/TikTok (৯ ফাইল)।
- **কী কী কাজ করে:** Messenger, Instagram, WhatsApp (নিজস্ব টোকেন) ও TikTok-এর DM ও কমেন্ট এক ইনবক্সে আনা, AI অটো-রিপ্লাই, ড্রাফট অ্যাপ্রুভ/রিজেক্ট, হ্যান্ডঅফ ক্লেইম/রিজলভ, প্যানিক বাটন, কাস্টমার ডেটা ডিলিট (Meta compliance), নোট ও স্টাফ অ্যাসাইন, এবং ইন-থ্রেড প্রোডাক্ট পাঠানো।
- **কোনটা ঠিক আছে:**
  - নতুন AI-first পাইপলাইন তৈরি হয়েছে + `OrderBreakdownFormatter.php` (OB325 ভুল প্রোডাক্ট দেখানোর ফিক্স)।
  - `ZernioWebhookController.php` HMAC সিগনেচার যাচাই করে (প্রোডাকশনে fail-closed) ও `WebhookEventStore`-এ ডুপ্লিকেট আটকায়।
  - `settingsSearch.js`-এ "Zernio" নাম `ADMIN_SETTINGS_CATALOG`-এ আলাদা রাখা হয়েছে।
- **কোনটা ঠিক নেই / সমস্যা:**
  - **`Q2-001` (P1):** পুরনো `RuleBrainService.php` (6,379 লাইন) এখনো নতুন AI পাইপলাইনের পাশাপাশি চালু আছে।
  - **`Q9-001` (P1 — PHPUnit FAIL):** `AiPhase3PipelineTest::test_per_conversation_cache_lock_prevents_concurrent_runs` (`60.52s`, `1 !== 0`) — AI concurrent lock রিগ্রেশন!
  - **`Q8-002` (P1):** `Messages/Inbox.jsx:815` প্রতি **৩.৫ সেকেন্ডে** পোল করে (cPanel লোড ঝুঁকি)।
  - `WhatsAppTemplatesPanel.jsx` শুধু `whatsappDirect.enabled && whatsappDirect.account` থাকলে দেখায় (সিমুলেশন নোট)।

---

## ৫. Marketing (SMS, অটোমেশন ও Sales Growth)
- **কী কী আছে:** ১৭টি রাউট। পেজসমূহ: `Marketing/` (`Automation`, `Sms`, `Report`, `Growth`)। ব্যাকএন্ড: `MarketingController.php`, `GrowthController.php`, `SmsService.php`, `AutomationService.php`, `AttributionService.php`, `InsightService.php`, এবং ২টি SMS গেটওয়ে (`AmarSmsGateway`, `NishchitGateway`)।
- **কী কী কাজ করে:** ৯টি অটোমেটেড SMS ফ্লো (`thankyou`, `reminder`, `advance`, `shipping`, `delivered`, `back_in_stock`, `winback`, `post_return`, `offer`), মেসেজ টেমপ্লেট CRUD, বাল্ক SMS ক্যাম্পেইন, কনভারসেশন ফানেল ও Sales Growth টাস্ক, এবং SMS ROI রিপোর্ট।
- **কোনটা ঠিক আছে:** ফ্লো, টেমপ্লেট, গ্রোথ ফানেল ও অ্যাট্রিবিউশন রিপোর্ট আলাদাভাবে কাজ করে।
- **কোনটা ঠিক নেই / সমস্যা:**
  - **`Q1-005` (P2):** হার্ডকোডেড কুপন কোড (`FEST10`, `RETURN50`) ৫টি ফাইলে ছড়ানো।
  - **`Q4-002` (P1):** `POST /api/webhooks/sms/nishchit` (`routes/web.php:859`)-এ কোনো `throttle:` নেই।
  - **`Q4-007` (P2):** `SmsWebhookController::amarsms()`-এ সিগনেচার যাচাই নেই (AmarSMS দেয় না; forward-only গার্ড আছে)।
  - UI-তে পাঠানো প্রতিটি SMS-এর বিস্তারিত লগ (Sent History) ও শিডিউলিং নেই।

---

## ৬. Ads ও Pixel Tracking (Meta / TikTok / Google Ads)
- **কী কী আছে:** ১৮টি রাউট। পেজসমূহ: `Ads/` (`Dashboard`, `Meta`, `RecordSpend`, `Profit`, `Platform`, `ConnectHelp`) এবং `Settings/PixelSettings.jsx`। ব্যাকএন্ড: `MetaAdsController.php`, `MetaAdsService.php`, `PixelService.php`।
- **কী কী কাজ করে:** Meta অ্যাড অ্যাকাউন্ট কানেক্ট/ডিসকানেক্ট, ব্যাকগ্রাউন্ড অটো-সিঙ্ক (`ads:sync-meta` প্রতি ১৫ মিনিটে), ম্যানুয়াল অ্যাড খরচ এন্ট্রি ও ডিলিট, অ্যাড প্রফিট রিপোর্ট, TikTok/Google কানেকশন পেজ, এবং Pixel/CAPI সেটিংস ও টেস্ট।
- **কোনটা ঠিক আছে:** ভ্যালিডেশন ফেল করলে এখন `flash.error` টোস্ট ও error bag দুটোই পাঠায়; `ads/accounts` ও `ads/auto-sync`-এ throttle আছে।
- **কোনটা ঠিক নেই / সমস্যা:**
  - **`Q9-003` (P2 — PHPUnit FAIL):** ২টি স্টেল টেস্ট — `AdsAutoConnectTest:190` ও `AdsModuleTest:154`।
  - `ads/connect`, `ads/sync`, `ads/test-connection`, `settings/pixel/{provider}/test`-এ কোনো `throttle:` নেই।

---

## ৭. Finance (হিসাব, ক্যাশফ্লো ও অ্যাকাউন্ট)
- **কী কী আছে:** ১৬টি রাউট। পেজসমূহ: `Finance/` (`Dashboard`, `Accounts`, `IncomeExpense`, `CashFlow`, `EntrySheet`)। ব্যাকএন্ড: `FinanceController.php` (614 লাইন), `FinanceService.php`, `SettlementService.php`।
- **কী কী কাজ করে:** ক্যাশ/ব্যাংক/MFS অ্যাকাউন্ট, আয়-ব্যয় এন্ট্রি ও void (মুছে না ফেলে রিভার্সাল), ক্যাটাগরি CRUD, CSV এক্সপোর্ট, ক্যাশ ফ্লো, মাস ক্লোজ ও ডেইলি ক্লোজিং।
- **কোনটা ঠিক আছে:** এন্ট্রি-অনলি স্টাফদের জন্য ব্যালেন্স সঠিকভাবে মাস্ক করা হয় (`FinanceController.php:103`)।
- **কোনটা ঠিক নেই / সমস্যা:**
  - **`Q3-002` (P2):** `FinanceController.php:86`-এ `!$canSee` হলেও ব্যালেন্সসহ `accountsPayload($biz)` ডাবল কল হয় (অপ্রয়োজনীয় কোয়েরি)।
  - **`Q3-003` (P2):** `FinanceController.php:121-125`-এ সব Delivered কুরিয়ার অর্ডার মেমোরিতে এনে filter/sum করা হয়।

---

## ৮. Courier ও Delivery (কুরিয়ার ও পার্সেল)
- **কী কী আছে:** ২১টি ডেলিভারি রাউট + কুরিয়ার সেটিংস ও ৬টি ওয়েবহুক। পেজসমূহ: `Delivery/` (`ReadyToShip`, `Parcels`, `Scan`, `Ledger`, `InvoiceUpload`)। ব্যাকএন্ড: `DeliveryController.php` (639 লাইন), `CourierLedgerController.php`, `CourierSettingsController.php`, `BookingService.php`, এবং ৬টি লাইভ ড্রাইভার (`Pathao`, `Steadfast`, `RedX`, `Carrybee`, `Paperfly`, `ECourier`)।
- **কী কী কাজ করে:** রেডি-টু-শিপ থেকে সিঙ্গেল বা বাল্ক কুরিয়ারে পাঠানো, রিট্রাই/ক্যানসেল/কুরিয়ার পরিবর্তন, বারকোড স্ক্যান আপডেট, কুরিয়ার লেজার ও ইনভয়েস আপলোড রিকনসিলিয়েশন, এবং প্রতি ১৫ মিনিটে স্বয়ংক্রিয় স্ট্যাটাস সিঙ্ক।
- **কোনটা ঠিক আছে:** ৬টি কুরিয়ার একই `CourierDriver` ইন্টারফেসে সাজানো; Steadfast ও Pathao ওয়েবহুক fail-closed।
- **কোনটা ঠিক নেই / সমস্যা:**
  - **`Q4-002` (P1):** ৬টি কুরিয়ার ওয়েবহুক রাউটেই (`routes/web.php:852-857`) কোনো `throttle:` নেই।
  - `Delivery/Parcels.jsx` (1,191 লাইন) বেশ বড়।

---

## ৯. Storefront ও Website Integration (দোকানের ওয়েবসাইট ও WooCommerce)
- **কী কী আছে:** ৬৬টি রাউট। পেজসমূহ: `Storefront/` (`Overview`, `Wizard`, `Setup`, `Pages`, `Editor`, `Builder`, `Settings`, `Connect`, `Branding`, `Domains`, `Subdomain`, `Published`, `DomainLocked` + ৬টি পারশিয়াল) এবং `Integrations/` (৯টি কন্ট্রোলার, ১৬টি সার্ভিস, ৭টি জব)।
- **কী কী কাজ করে:** নিজস্ব স্টোরফ্রন্ট উইজার্ড, মাল্টি-পেজ এডিটর/ড্রাফট/পাবলিশ/ভার্শন রিস্টোর, সাবডোমেইন ও কাস্টম ডোমেইন, **WooCommerce ওয়ান-ক্লিক কানেক্ট** (HMAC, অর্ডার ইমপোর্ট, স্টক পুশ, স্ট্যাটাস ম্যাপিং), এবং কাস্টম ওয়েবসাইটের API Key + ওয়েবহুক।
- **কোনটা ঠিক আছে:** `SafeHttp.php` চমৎকার SSRF প্রতিরক্ষা দেয়; পাবলিক `/order`-এ rate limit + honeypot + BD ফোন চেক + DB-recomputed price চালু।
- **কোনটা ঠিক নেই / সমস্যা:**
  - **`Q4-002` (P1):** ২টি WooCommerce ও ৭টি স্টোরফ্রন্ট ওয়েবহুক রাউটে `throttle:` নেই।
  - **`Q1-002` (P2):** ৫টি Storefront partial-এ `xsrf()` + `call()` হুবহু কপি-পেস্ট।
  - **`Q8-002` (P1):** `WooConnectSection.jsx:99` প্রতি ৮ সেকেন্ডে পোল করে।
  - **`Q4-008` (P2, SUSPECTED):** লিগ্যাসি `home.blade.php:83, 134` ও `page.blade.php:121,127,133`-এ unescaped `{!! !!}`।
  - *(WooCommerce প্রোডাকশন-ক্রিটিক্যাল / HIGH risk — ক্যারেক্টারাইজেশন টেস্ট ছাড়া পরিবর্তন করা যাবে না।)*

---

## ১০. Call Center ও PBX (ব্রাউজার ফোন ও অটো কল)
- **কী কী আছে:** ৪৩টি রাউট। পেজসমূহ: `CallCenter/` (`Dashboard`, `Orders`, `Missed`, `History`, `Report`, `Setup`, `Inactive`) ও `Platform/CallCenter/` (৮টি অ্যাডমিন পেজ)। ব্যাকএন্ড: `CallCenterController.php` (1,328 লাইন), `CallCenterAdminController.php`, `CallCenter/` (১৩ সার্ভিস), `Pbx/` (১৩ সার্ভিস), `phone.js` (692 লাইন), `PhoneHost.jsx`।
- **কী কী কাজ করে:** ব্রাউজার থেকেই SIP/WebRTC কল (JsSIP), ইনকামিং কল পপআপ, অটো কনফার্মেশন কল, মিসড কল ফলো-আপ, মিনিট ব্যালেন্স ও প্যাক কেনা, নম্বর স্টক, কল স্টাফ ও রিপোর্ট।
- **কোনটা ঠিক আছে:** `/api/pbx/*` fail-closed (`pbx.secret`) + `throttle:300,1`; `CallCenterSetupGate` সেটআপ ছাড়া স্টাফকে 403 দেয়।
- **কোনটা ঠিক নেই / সমস্যা:**
  - **`Q7-002` (P1):** `PhoneHost.jsx:57` → `phone.js:282,309` **প্রতি ২ সেকেন্ডে** সব পেজে `/call-center/incoming/pending` পোল করে — যে দোকানে প্যাক নেই সেখানেও! (১০০ সেলার = মিনিটে ৩,০০০ রিকোয়েস্ট।)
  - **`Q8-003` (P2):** `phone.js`-এ ৪টি `setInterval` বনাম ৩টি `clearInterval` (টাইমার লিক)।

---

## ১১. Settings ও Staff/Roles (সেটিংস ও পারমিশন)
- **কী কী আছে:** ১০০টি রাউট। পেজসমূহ: `Settings/` (`Index.jsx` 3,834 লাইন, `AiSettingsWorkspace.jsx` 1,541 লাইন, `PlatformDynamicSettings.jsx`, `PlatformAiIntegration.jsx`, `TemplatesStudio.jsx`, `StaffRoles.jsx`, ইত্যাদি)। ব্যাকএন্ড: `SettingsController.php` (2,440 লাইন), `PlatformSettingsController.php`, `StaffRolesController.php`।
- **কী কী কাজ করে:** বিজনেস প্রোফাইল, অর্ডার টগল, স্টাফ ও কাস্টম রোল/পারমিশন, পার্সোনাল 2FA (TOTP), ডিভাইস অ্যাপ্রুভাল, ইনভয়েস/স্টিকার টেমপ্লেট স্টুডিও, কুরিয়ার/SMS/পেমেন্ট/পিক্সেল/চ্যানেল সংযোগ, AI ও নলেজ, এবং প্ল্যাটফর্ম অ্যাডমিন সেটিংস।
- **কোনটা ঠিক আছে:** `settingsSearch.js` বাংলা+ইংরেজি+Banglish সার্চ সাপোর্ট করে; API কীগুলো এনক্রিপ্টেড (`last4` দেখায়)।
- **কোনটা ঠিক নেই / সমস্যা:**
  - **`Q2-004` (P1):** Stored-only ফর্ম — `ai_limits`, `sms_otp`, `courier_platform`, `call_center_pricing` শুধু সেভ হয়, লাইভ ইঞ্জিন পড়ে না!
  - **`Q9-002` (P1 — PHPUnit FAIL):** `/settings`-এ **১৭৩টি DB কোয়েরি** (সীমা `< 150`)।
  - **`Q1-003` (P2):** `Settings/Index.jsx:199-231` (`SELLER_CATALOG`/`PLATFORM_CATALOG`) ডুপ্লিকেট ও পুরনো লেবেল।
  - **`Q2-008` (P2):** `PlatformDynamicSettings.php:254-255`-এ সরাসরি `env('GEMINI_API_KEY')`।

---

## ১২. অতিরিক্ত মডিউলসমূহ
| # | মডিউল | রাউট | কী কাজ করে | অবস্থা / প্রধান সমস্যা |
|---|---|---|---|---|
| ১২ | **Purchase ও Suppliers** | ১৮টি | সাপ্লায়ার, পারচেজ অর্ডার, রিসিভ, কুইক স্টক, ভাউচার ও পেমেন্ট | `PurchaseController.php` (800 লাইন) বড়; বাকি অংশ সুসংগঠিত |
| ১৩ | **HRM ও Payroll** | ২৭টি | চেক-ইন/আউট, ব্রেক, ছুটি, ডিপার্টমেন্ট, SOP, শিফট, হলিডে ও পেরোল (ডিফল্ট বন্ধ) | ঠিক আছে (`CheckInGate` যুক্ত) |
| ১৪ | **Work Inbox** | ১০টি | সমস্যাভিত্তিক টাস্ক কন্ট্রোল (`workinbox:run` প্রতি ৫ মিনিটে) | `WorkInboxService.php` (1,191 লাইন) বড় |
| ১৫ | **Reports** | ১০টি | P&L, Order, Courier, Product, Employee, Call, Customer, Limits এক্সপোর্ট | ঠিক আছে |
| ১৬ | **Billing, Points ও Platform Admin** | ৭ + ৭১টি | পয়েন্ট প্যাক/ক্লেইম, অ্যাডমিন ড্যাশবোর্ড, সেলার অ্যাপ্রুভ, ভিউ-অ্যাজ, অডিট লগ | `TokenService` নিরাপদ (`lockForUpdate`) |
### ৩. লাইভ সিমুলেশন যাচাইয়ের গুরুত্বপূর্ণ ফলাফল (`simulation.scalenowbd.com`)
- **ড্যাশবোর্ড:** মোবাইলে চার্টের তারিখ (`Nov 25`–`Dec 23`) কেটে যায় (`Q5-004`), এবং View-as মোডে Demo Shop-এ `"Create Storefront"` গেট আটকে থাকে (`Q7-003`)।
- **কল সেন্টার:** সব সেলার পেজে `/call-center/incoming/pending` ও `phone-config` প্রতি ২ সেকেন্ডে **403 Forbidden** দেয় (`Q7-002`), আর `/call-center/dashboard` ও `setup` সেলারের জন্য **403** দিয়েছে।
- **স্টোরফ্রন্ট উইজার্ড:** `390px` মোবাইলে `/storefront/wizard` iframe-এর ধাপ ও প্রিভিউ ওভারল্যাপ করে (`Q5-003`)।
- **সেটিংস:** `"টাকা"` সার্চে ০ ফলাফল ও Messaging-এ ২টি ডুপ্লিকেট Facebook কার্ড (`Q6-003`); তবে WhatsApp Templates দৃশ্যমান, Zernio সেলার থেকে লুকানো, এবং `/admin/settings/zernio/status` **200 OK**।
- **অ্যাডমিন ও পাবলিক পেজ:** সব পরীক্ষিত পেজ `200 OK`, `0` ভাঙা ছবি, `0` `SkaleUp` ব্র্যান্ড লিক, কিন্তু লাইভে কোনো HTTP Security Header নেই (`Q4-005`)।
