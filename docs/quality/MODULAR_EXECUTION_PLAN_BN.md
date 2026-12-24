# Scalenow Bd — মডিউল-ওয়াইজ সিরিয়াল অ্যাকশন প্ল্যান (প্রোডাকশন প্রস্তুতি রোডম্যাপ)

> **লক্ষ্য:** পুরো কোডবেস (লোকাল স্ট্যাটিক + PHPUnit 1,408 টেস্ট + `https://simulation.scalenowbd.com` লাইভ ব্রাউজার ক্রল) অডিট করার পর তৈরি একটি **ধাপে ধাপে, মডিউল-ভিত্তিক কার্যকর প্ল্যান** — যাতে কোনো কিছু না ভেঙে সূক্ষ্ম বাগ, ডিজাইন ভাঙা, UI/UX এবং নিরাপত্তা সমস্যাগুলো সমাধান করে নিরাপদে প্রোডাকশনে যাওয়া যায়।

---

## কাজের মূল নিয়ম
1. **একবারে একটিই ধাপ (Phase/Module):** প্রতিটি ধাপ শেষ করে PHPUnit + JS টেস্ট + সিমুলেশন ব্রাউজার চেক দিয়ে পরের ধাপে যাওয়া।
2. **উচ্চ-ঝুঁকি সুরক্ষা:** **Order, Points, এবং WooCommerce**-এ হাত দেওয়ার আগে টেস্ট নিশ্চিত থাকতে হবে।
3. **সিমুলেশন বনাম প্রোডাকশন:** ডামি ডেটা ও বন্ধ রাখা ফিচার (যেমন Payroll, Task/Support placeholder) বাদ দিয়ে শুধু আসল ত্রুটি, 403/404, মোবাইল ব্রেক এবং UI/UX ফিক্স করা হবে।

---

## সিরিয়াল ধাপসমূহ (Step 0 থেকে Step 9)

### ধাপ ০ — গ্লোবাল ফাউন্ডেশন, সিকিউরিটি ও স্পিড (সবার আগে)
> এটি ঠিক করলে পুরো সাইটের সব মডিউল নিরাপদ হবে, কনসোল এরর কমবে এবং বাংলা ফন্ট সুন্দর হবে।
- **কোডের কাজ:**
  1. **`Q4-001` (P0):** `InventoryController::storeRemoteImage()` (`:940-946`)-এ `SafeHttp` / `IpGuard` যোগ করে SSRF বন্ধ করা।
  2. **`Q4-002` (P1):** ১৬টি throttle-বিহীন API/Webhook রাউটে (`routes/web.php:837-859`) `throttle:` যোগ করা।
  3. **`Q4-005` (P1):** গ্লোবাল HTTP Security Headers মিডলওয়্যার (`X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, প্রোডাকশনে `HSTS`, ও সামঞ্জস্যপূর্ণ `CSP`)।
  4. **`Q7-002` (P1 — লাইভ বাগ):** `PhoneHost.jsx` / `phone.js` পোলিং শুধু Call Center অনুমতি/প্যাক থাকা ব্যবহারকারীর জন্য চালু রাখা — সব সেলার পেজের প্রতি ২ সেকেন্ডের **403 কনসোল এরর লুপ** বন্ধ হবে!
  5. **`Q0-003` (P1):** `resources/views/app.blade.php:27`-এ বাংলা ওয়েবফন্ট (`Hind Siliguri`) লোড করা।
  6. **`Q2-007` (P1):** ৭টি scheduled কমান্ডে `->withoutOverlapping()` যোগ করা।
  7. **`Q0-002` (P2):** `public/.htaccess` ডিপ্লয়মেন্টের জন্য নিশ্চিত করা ও 403 পেজে `favicon.ico` 404 ফিক্স করা।
- **যাচাই:** সেলার ড্যাশবোর্ডে কনসোল এরর `0`, `HEAD` রেসপন্সে সিকিউরিটি হেডার উপস্থিত, এবং বাংলা ফন্ট রেন্ডারিং চেক।

---

### ধাপ ১ — Admin, View-As ও Settings মডিউল
> অ্যাডমিন-সেলার সাপোর্ট ও কনফিগারেশনের মূল জায়গা।
- **কোডের ও UI/UX কাজ:**
  1. **`Q7-003` (P1 — লাইভ বাগ):** `/admin/sellers`-এর **"View shop"** বাটন (`POST /admin/sellers/{id}/view`) কেন View-as সেশন চালু করছে না তা ফিক্স করা, এবং View-as মোডে `StoreSetupGate` / `/dashboard` যাতে `"Create Storefront"`-এ আটকে না যায় তা ঠিক করা।
  2. **`Q9-002` (P1 — PHPUnit FAIL):** `/settings` পেজের **১৭৩টি DB কোয়েরি** কমিয়ে `< 150` করা (ইগার-লোডিং/ক্যাশিং)।
  3. **`Q2-004` (P1):** Stored-only ফর্মগুলোতে (`ai_limits`, `sms_otp`, `courier_platform`, `call_center_pricing`) স্পষ্ট ব্যাজ (`"এখনো সক্রিয় নয় — শুধু সংরক্ষিত"`) দেওয়া বা অপ্রয়োজনীয়গুলো লুকানো।
  4. **`Q6-003` (P2 — লাইভ UX):** `settingsSearch.js`-এ বাংলা কীওয়ার্ড **`টাকা`** যুক্ত করা (Payment Gateway / Billing / Finance) ও Messaging ট্যাবে **ডুপ্লিকেট Facebook Page কার্ড** একটি কার্ডে পরিষ্কার করা।
  5. **`Q1-003` (P2) ও `Q2-008` (P2):** `Settings/Index.jsx:199-231` ডুপ্লিকেট ক্যাটালগ মুছে ফেলা; `PlatformDynamicSettings.php:254-255` থেকে সরাসরি `env()` সরানো।
- **যাচাই:** `Part2DeepScanFullCycleTest` পাস, Admin → View-as → Demo Shop ড্যাশবোর্ড ঠিকভাবে খোলা, Settings সার্চে `"টাকা"` কাজ করা।

---

### ধাপ ২ — Dashboard, Orders & POS মডিউল
> দোকানদার প্রতিদিন ৯০% সময় এখানে কাজ করবেন।
- **কোডের ও UI/UX কাজ:**
  1. **`Q3-001` (P1):** `OrderService::nextInvoice()` (`:36-45`) গ্লোবাল `business.invoice_seq` থেকে সরিয়ে **পার-বিজনেস** ও atomic lock-সহ করা *(আগে টেস্ট লিখে তারপর)*।
  2. **`Q5-004` (P2 — লাইভ মোবাইল UI):** `/dashboard`-এ মোবাইলে (`390px`) চার্টের X-axis তারিখ (`Nov 25`–`Dec 23`) কেটে যাওয়া ঠিক করা।
  3. **`Q0-001` (P2):** `resources/js/Pages/Orders/orderHelpers.test.mjs:100` স্টেল টেস্ট ঠিক করা।
  4. **`Q3-005` (P2):** Auto Pick-এ একাধিক স্টাফ একসাথে একই অর্ডার না নেওয়ার জন্য claim lock বা ভিজ্যুয়াল লক নির্দেশনা যোগ করা (মালিকের সিদ্ধান্ত অনুযায়ী)।
  5. **UX পালিশ:** অর্ডার লিস্ট, ডিটেইলস (`Orders/Show.jsx`) ও POS পেজের বাটন, ফিল্টার ও মোবাইল কার্ড ভিউ যাচাই।
- **যাচাই:** `node --test`, `OrderService`/POS PHPUnit টেস্ট এবং মোবাইল `390px` ড্যাশবোর্ড ও অর্ডার চেক।

---

### ধাপ ৩ — Products & Inventory মডিউল
- **কাজ:**
  1. **`Q4-009` (P3):** `Inventory/Products.jsx:722`-এ `dangerouslySetInnerHTML` সরিয়ে সাধারণ React প্যাজিনেশন টেক্সট ব্যবহার।
  2. **`Q8-005` (P2):** `/inventory/*` পেজগুলোতে `<Head title="..." />` যোগ করা যাতে ব্রাউজার ট্যাবে পেজের নাম দেখায়।
  3. **UI/UX:** প্রোডাক্ট তৈরি, ভ্যারিয়েন্ট স্টক, ব্রাঞ্চ ট্রান্সফার এবং মোবাইল টেবিল/ফর্ম চেক।
- **যাচাই:** `ProductsCrudTest` পাস ও মোবাইল `390px` ইনভেন্টরি পেজ চেক।

---

### ধাপ ৪ — Messages & AI Auto Reply মডিউল
- **কাজ:**
  1. **`Q9-001` (P1 — PHPUnit FAIL):** `AiPhase3PipelineTest::test_per_conversation_cache_lock_prevents_concurrent_runs` (`60.52s`, `1 !== 0`) কনকারেন্ট লক বাগ ফিক্স করা।
  2. **`Q8-002` (P1):** `Inbox.jsx:815` পোলিং `3.5s` থেকে `8s–12s` করা এবং ট্যাব ইনঅ্যাক্টিভ থাকলে পজ রাখা।
  3. **`Q8-005` (P2):** `/messages/*` পেজগুলোতে `<Head title="..." />` যোগ করা।
  4. **`Q6-001` (P2):** Inbox ও AI Settings-এর কঠিন শব্দ (`Handoff`, `Pipeline`, `Shadow`, `Intent`, `SLA`) সহজ বাংলায় রূপান্তর।
  5. **`Q2-001` (ভবিষ্যৎ — এখন নয়):** সব শপ `ai_first`-এ ২ সপ্তাহ চলার পর লিগ্যাসি `RuleBrainService` (6,379 লাইন) অপসারণ পরিকল্পনা।
- **যাচাই:** `AiPhase3PipelineTest` ও `MessagesInboxDynamicTest` পাস; মোবাইল Inbox চেক।

---

### ধাপ ৫ — Call Center & PBX মডিউল
- **কাজ:**
  1. **`Q8-003` (P2):** `resources/js/lib/phone.js`-এর ৪টি `setInterval` বনাম ৩টি `clearInterval` টাইমার লিক ঠিক করা।
  2. **লাইভ 403/UX ফিক্স:** যে সেলারের কল সেন্টার প্যাক নেই, তার জন্য `/call-center/dashboard` বা `/call-center/setup` কাঁচা 403 এররের বদলে পরিষ্কার বাংলা গাইড পেজ (Inactive/Setup) দেখানো উচিত কি না মালিকের সাথে যাচাই করে ঠিক করা।
  3. **UX:** DialPad ও V5Phone মোবাইল ভিউ চেক।
- **যাচাই:** `CallCenterSellerAcceptanceTest` ও `CallCenterEngineTest` পাস।

---

### ধাপ ৬ — Finance, Courier & Delivery মডিউল
- **কাজ:**
  1. **`Q3-002` (P2):** `FinanceController.php:86`-এ `!$canSee` হলে অপ্রয়োজনীয় ডাবল `accountsPayload($biz)` কোয়েরি বন্ধ করা।
  2. **`Q3-003` (P2):** `FinanceController.php:121-125`-এ সব Delivered অর্ডার মেমোরিতে না এনে SQL query দিয়ে আনসেটেল্ড পেআউট বের করা।
  3. **`Q8-005` (P2):** `/delivery/*` পেজগুলোতে `<Head title="..." />` যোগ করা।
  4. **UI/UX:** `ReadyToShip`, `Parcels` ও `Finance/Dashboard` মোবাইলে টেবিল/বাটন চেক।
- **যাচাই:** `CrudMoneyCycle20261221Test` ও `DeliveryCourierCrudTest` পাস।

---

### ধাপ ৭ — Marketing, Ads & Customers মডিউল
- **কাজ:**
  1. **`Q9-003` (P2 — PHPUnit FAIL):** `AdsAutoConnectTest:190` ও `AdsModuleTest:154` স্টেল টেস্ট দুটি বর্তমান কোড/ডকুমেন্টেশনের সাথে আপডেট করা।
  2. **`Q1-005` (P2):** হার্ডকোডেড `FEST10` ও `RETURN50` নিয়ে সিদ্ধান্ত (লঞ্চে লুকানো বা ডাইনামিক করা)।
  3. **Throttle:** `ads/connect`, `ads/sync`, `ads/test-connection`, `pixel/*/test` রুটে `throttle:` যোগ করা।
  4. **`Q4-007` (P2):** `SmsWebhookController::amarsms()`-এর লগ ও ডকুমেন্টেশন রিভিউ (provider limitation সহ)।
- **যাচাই:** `AdsAutoConnectTest`, `AdsModuleTest`, `CustomersCrudTest` পাস।

---

### ধাপ ৮ — Storefront ও WooCommerce মডিউল *(সর্বোচ্চ সতর্কতা — HIGH risk)*
- **কাজ:**
  1. **`Q5-003` (P1 — লাইভ মোবাইল UI):** `public/scalenow-bd-storefront-v2.html`-এ `390px` মোবাইল ব্রেকপয়েন্ট ফিক্স করা যাতে `৩ Theme` ও ক্যাটাগরি কার্ড `Mobile` প্রিভিউয়ের ওপর না ওঠে।
  2. **`Q8-002` (P1):** `WooConnectSection.jsx:99` পোলিং `8s` → `15s–20s` করা।
  3. **`Q1-002` (P2):** ৫টি Storefront partial-এর `xsrf()` + `call()` এক ফাংশনে আনা।
  4. **`Q4-008` (P2, SUSPECTED):** লিগ্যাসি `home.blade.php:83, 134`-এ `{!! $d['text'] !!}` নিরাপদ HTML sanitizer দিয়ে প্রটেক্ট করা।
- **যাচাই:** WooCommerce one-click connect, অর্ডার ইমপোর্ট ও মোবাইল `/storefront/wizard` সম্পূর্ণ টেস্ট।

---

### ধাপ ৯ — ডিজাইন কনসিস্টেন্সি, ক্লিনআপ ও ফাইনাল প্রোডাকশন চেক
- **কাজ:**
  1. **`Q5-001` & `Q5-002` (UI/Design):** [DESIGN_SYSTEM_PROPOSAL.md](DESIGN_SYSTEM_PROPOSAL.md) অনুযায়ী ৩৮১টি `<button>` ক্লাসকে ১টি স্ট্যান্ডার্ড `<Button>` ও ব্র্যান্ড রঙ (`#411550`) অনুযায়ী একীভূত করা।
  2. **`Q8-001` (Performance):** `AppLayout.js` (`359 kB`) থেকে `PhoneHost`/`JsSIP` lazy-load করা ও `/` ল্যান্ডিং পেজের ~৩৩৩–৩৪০টি Vite অ্যাসেট রিকোয়েস্ট কমানো।
  3. **`Q1-004` & `Q1-006`:** ৭টি অব্যবহৃত Breeze ফাইল ডিলিট; `task` ও `support` placeholder মেনু লুকানো বা সক্রিয় করা।
  4. **`Q4-003` & `Q4-004`:** `composer update` (সতর্ক টেস্টসহ `laravel/framework` ও `guzzlehttp/guzzle` হাই advisory ফিক্স) ও `axios` আপডেট।
  5. **`Q2-006`, `Q2-005`, `Q3-004`:** Job retries/backoff, swallowed catch logging ও বাংলা ইউজার-ফ্রেন্ডলি এরর মেসেজ।
  6. **ফাইনাল Go/No-Go:** [PRODUCTION_READINESS_CHECKLIST.md](PRODUCTION_READINESS_CHECKLIST.md)-এর সব লাল (RED) আইটেম সবুজ (GREEN) করে প্রোডাকশন ডিপ্লয়!
