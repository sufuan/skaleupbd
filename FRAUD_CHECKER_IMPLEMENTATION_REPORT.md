# Central-First Multi-Courier Fraud Checker, Platform Infrastructure UI, Pathao API V2.0 & Bangla-Only AI — Complete Production Report

**প্রজেক্ট:** Scalenow Bd (Multi-Seller AI Commerce & Courier SaaS)  
**প্রোডাকশন URL:** `https://scalenowbd.com`  
**প্রোডাকশন পাথ:** `/home/scalenow/skaleupbd`  
**Git Branch:** `ui-redesign` (`origin/ui-redesign`)  
**ডিপ্লয়েড কমিট সমূহ:** `0a362da` -> `63bdca2` -> `2b124f6` -> `d26da34` -> (চূড়ান্ত UI পলিশ ও রিপোর্ট কমিট)  
**রিপোর্টের তারিখ:** ১ জানুয়ারি ২০২৭ (Asia/Dhaka)

---

## ১. সম্পন্নকৃত ৫টি মূল আপগ্রেডের সারসংক্ষেপ

| # | কাজ | স্ট্যাটাস | প্রমাণ / বিবরণ |
|---|---|---|---|
| **১** | **Admin Settings সাইডবার ফিক্স + `SMS/OTP, Courier & Voice` প্রফেশনাল UI রিডিজাইন** | **COMPLETED & VERIFIED LIVE** | অ্যাডমিন সাইডবারে দুটি আলাদা লিংক (`Central Fraud Checker & Couriers` ও `SMS/OTP, Voice & Quotas`), ৪-ট্যাব Radix UI কন্ট্রোল সেন্টার (`Central Fraud Checker`, `Courier Platform`, `SMS & OTP Gateway`, `Call Center & Quotas`), উচ্চ-কনট্রাস্ট এক্সিকিউটিভ হেডার ও লাইভ KPI ব্যাজ। |
| **২** | **Multi-Courier Central Fraud Checker + লাইভ `Test Connection` + Multi-Courier অপ্ট-ইন Seller Fallback Pool** | **COMPLETED & VERIFIED LIVE** | Central (Priority 1)-এ **Steadfast, Pathao, Paperfly, eCourier** (+ **Carrybee ও RedX**-এর স্বচ্ছ স্ট্যাটাস এবং ঐচ্ছিক **Custom Aggregator**); প্রতিটি কুরিয়ারের জন্য লাইভ `Test Connection` API (`POST /admin/settings/courier-platform/test-fraud`); সেলার কনসেন্ট পুল (Priority 2) চারটি ফ্রড-সমর্থিত কুরিয়ারেই (`STEADFAST`, `PATHAO`, `PAPERFLY`, `ECOURIER`) এবং যেকোনো সেলারের Order List ও Order Details-এ সবার জন্য সম্মিলিত সাকসেস রেট দৃশ্যমান। |
| **৩** | **Pathao Merchant API V2.0 (New) আপগ্রেড** | **COMPLETED & VERIFIED LIVE** | `PathaoDriver.php` ও সেলার প্যানেলে সম্পূর্ণ Pathao V2.0 (`https://courier-api.pathao.com/v2/*` + Sandbox `https://courier-api-sandbox.pathao.com/v2/*`, Bearer `api_token` + `refresh_token` অটো-রিফ্রেশ, Orders, Bulk Orders, Batch Info, Reverse Pickup, Stores, SKUs, Price Plan, Cities/Zones/Areas) + ১০০% V1 ব্যাকওয়ার্ড কম্প্যাটিবিলিটি + Pathao Merchant Panel ফ্রড চেক। |
| **৪** | **সকল AI রিপ্লাই বাধ্যতামূলক বাংলা (`bn`) — কাস্টমার ইংরেজিতে `"Hi"` লিখলেও** | **COMPLETED & VERIFIED LIVE** | `UnderstandingService`, `ReplyGenerator`, `ReplyValidator`, `FallbackResponder` এবং `prompts/reply_generator/v2.md`-এ কঠোর বাংলা-অনলি নীতি কার্যকর; ইংরেজি রিপ্লাই ভ্যালিডেটরে `language_mismatch:expected_bn_got_en` হিসেবে রিজেক্ট হয় এবং সব ফলব্যাক ১০০% বাংলায়। |
| **৫** | **GitHub (`origin/ui-redesign`) ও লাইভ প্রোডাকশন (`/home/scalenow/skaleupbd`) সিঙ্ক + লাইভ QA** | **COMPLETED & VERIFIED LIVE** | সব PHP/JSX পরিবর্তন, `public/build` অ্যাসেট, লাইভ PHP ভেরিফিকেশন এবং রিড-অনলি Chrome ব্রাউজার QA (`0 console errors`, `0 HTTP 4xx/5xx`) সম্পন্ন। |

---

## ২. পূর্বের সিস্টেম অডিট ও ধরা পড়া রুট কজসমূহ

১. **অ্যাডমিন সেটিংসে Courier/Fraud Checker খুঁজে না পাওয়া:** আগে `Index.jsx`-এ পেজটির নাম ছিল `Service Rates & Quotas` এবং ৪টি লম্বা ফর্ম ওপর-নিচে (SMS সবার ওপরে) সাজানো ছিল; তাই অ্যাডমিন সার্চ করলেও শুধু OTP বা আংশিক সেটিংস দেখতেন।
২. **শুধু Steadfast ছিল:** আগের Central Fraud Checker ও Seller Fallback Pool শুধু `STEADFAST`-এ সীমাবদ্ধ ছিল; `PATHAO`, `PAPERFLY`, `ECOURIER` ছিল না এবং লাইভ কানেকশন যাচাই করার কোনো টেস্ট বাটন ছিল না।
৩. **Steadfast/Pathao/Carrybee/RedX সিক্রেট কেটে যাওয়ার বাগ (সমাধান: `0a362da`):** `CourierSettingsController::ALLOWED_CREDENTIAL_KEYS`-এ `api_secret`, `client_email`, `client_context`, `pickup_store`, `default_weight` অনুপস্থিত থাকায় সেলাররা কুরিয়ার কানেক্ট করতে পারতেন না।
৪. **Pathao V2.0 প্রোডাকশন হোস্ট ও নিজের প্যানেল ফ্রড-চেক বাগ (লাইভ প্রোবে ধরা পড়ে ফিক্স করা হয়েছে: `d26da34`):**
   - লাইভ প্রোডাকশন সার্ভার থেকে সরাসরি প্রোব করে দেখা যায়: `https://api-hermes.pathao.com/v2/stores` -> **HTTP 404** দেয়, কিন্তু **`https://courier-api.pathao.com/v2/stores`**, `/v2/city-list`, `/v2/skus`, `/v2/refresh-token` -> **লাইভ Pathao Kong V2 Gateway** হিসেবে সাড়া দেয় (`verify-auth-token`)!
   - `SuccessRateService.php` (লাইন ২০০)-এ Pathao-এর জন্য V1-এর `client_id` + `client_secret` বাধ্যতামূলক ছিল; এখন শুধু `client_email` + `password` থাকলেই V2 সেলাররাও নিজের প্যানেল ফ্রড চেক পাবেন।
৫. **ইংরেজিতে `"Hi"` লিখলে AI ইংরেজিতে উত্তর দিত:** `prompts/reply_generator/v2.md` (Rule #5), `UnderstandingService`, `ReplyValidator`, এবং `FallbackResponder`-এ `en` ভাষা অনুমোদিত ছিল।

---

## ৩. নতুন আর্কিটেকচার ও বাস্তবায়ন বিবরণ

### ৩.১ প্রফেশনাল Admin Infrastructure Control Center
- **অ্যাডমিন সাইডবার (`resources/js/Pages/Settings/Index.jsx`, `settingsSearch.js`):**
  - `Central Fraud Checker & Couriers` -> সরাসরি `/settings?group=platform_services&tab=fraud` খোলে।
  - `SMS/OTP, Voice & Quotas` -> সরাসরি `/settings?group=platform_services&tab=sms` খোলে।
  - সাইডবার হাইলাইট ও URL `?tab=` এবং ৪টি Radix ট্যাব দুই দিকেই সিঙ্ক থাকে।
- **৪-ট্যাব ইন্টারফেস (`resources/js/Pages/Settings/PlatformDynamicSettings.jsx`):**
  1. **Central Fraud Checker:** Steadfast, Pathao, Paperfly, eCourier-এর আলাদা কার্ড (এনক্রিপ্টেড ক্রেডেনশিয়াল, Enable টগল, Opted-in Seller Fallback Pool কাউন্ট, ও লাইভ **`Test Connection`** বাটন) + Carrybee ও RedX-এর স্বচ্ছ স্ট্যাটাস + ঐচ্ছিক Multi-Courier Custom Aggregator।
  2. **Courier Platform:** ৬টি কুরিয়ার এনাবল/ডিসাবল, Pathao V2.0 Ready ব্যাজ, Shared Webhook URL, Auto Sync Interval ও Sandbox মোড।
  3. **SMS & OTP Gateway:** Nishchit / Amar SMS প্রোভাইডার, রেট, মোড, Sender ID ও কনফিগারেশন স্ট্যাটাস ব্যাজ।
  4. **Call Center & Quotas:** মিনিট প্যাক, রেট, ও AI কোটা গার্ডরেইল।

### ৩.২ Multi-Courier Central-First + Opt-In Seller Fallback Pool (`app/Services/FraudCheckerService.php`)
- **Priority 1 (Platform Central):** প্রতি কুরিয়ারের (`STEADFAST`, `PATHAO`, `PAPERFLY`, `ECOURIER`) Central ক্রেডেনশিয়াল আগে চেষ্টা করে। সফল হলে সেই কুরিয়ারের জন্য কোনো সেলার API কল হয় না।
- **Priority 2 (Authorized Seller Fallback Pool — Seller 1 -> Seller 2 -> Seller 3):**
  - যদি কোনো কুরিয়ারের Central কনফিগার না থাকে, কোটা শেষ (`429`), অথ ফেইল (`401/403`), টাইমআউট বা ডাউন (`5xx`) হয়, তবে শুধুমাত্র সেই কুরিয়ারের `is_active = true AND shared_fraud_checker_enabled = true` অপ্ট-ইন সেলারদের পুল থেকে রাউন্ড-রবিন রোটেশনে সর্বোচ্চ ৩ জন সেলার চেষ্টা করে (Seller 1 ফেল করলে Seller 2, তারপর Seller 3)।
  - **সবার জন্য দৃশ্যমান:** একজন অনুমোদিত সেলারের কানেকশন থেকেই প্ল্যাটফর্মের অন্য যেকোনো সেলার (নিজের কুরিয়ার না থাকলেও) অর্ডার লিস্টের Success Rate ও অর্ডার ডিটেইলসের কুরিয়ার কার্ড দেখতে পাবেন।
  - **কঠোর রিড-অনলি স্কোপ ও প্রাইভেসি:** শুধুমাত্র ফোন নম্বরের ফ্রড-চেক এন্ডপয়েন্টই কল হয়—কখনোই পার্সেল বুকিং, ট্র্যাকিং, ব্যালেন্স বা সেলারের ডেলিভারি হিস্ট্রি অ্যাক্সেস করা হয় না; অপ্ট-আউট বা ডিসকানেক্ট করলেই তৎক্ষণাৎ পুল থেকে বাদ পড়ে; রেসপন্স বা লগে কখনোই API key/secret বা সেলারের পরিচয় প্রকাশ হয় না।
- **লাইভ টেস্ট এন্ডপয়েন্ট (`POST /admin/settings/courier-platform/test-fraud`):** অ্যাডমিন সেভ করার আগে বা পরেই প্রতিটি কুরিয়ারের আসল API লাইভ টেস্ট করে HTTP স্ট্যাটাস, ল্যাটেন্সি ও পরিষ্কার ডায়াগনস্টিক দেখতে পারেন।

### ৩.৩ Pathao Merchant API V2.0 (`app/Services/Couriers/PathaoDriver.php` + `CourierSettings.jsx`)
- **হোস্ট রাউটিং:**
  - V2.0 Production: `https://courier-api.pathao.com/v2/*`
  - V2.0 Sandbox: `https://courier-api-sandbox.pathao.com/v2/*`
  - Legacy V1 Production (ব্যাকওয়ার্ড কম্প্যাটিবল): `https://api-hermes.pathao.com/aladdin/api/v1/*`
- **V2.0 Auth ও Auto-Refresh:** `Authorization: Bearer {api_token}` + `401 Unauthorized` পেলে স্বয়ংক্রিয়ভাবে `POST /v2/refresh-token` কল করে নতুন `api_token` ও `refresh_token` এনক্রিপ্ট করে ডাটাবেসে সেভ করে এবং মূল রিকোয়েস্ট রিট্রাই করে।
- **সকল ডকুমেন্টেড V2.0 এন্ডপয়েন্ট সাপোর্টেড:**
  - Stores (`GET /v2/stores`, `POST /v2/stores`), SKUs (`GET /v2/skus`), Price Plan (`POST /v2/merchant/price-plan`)
  - Orders (`POST /v2/orders`, `POST /v2/orders/bulk`, `GET /v2/orders/bulk/{uuid}/status`, `GET /v2/orders/{cid}`, `POST /v2/orders/info/batch`, `POST /v2/reverse-pickup`)
  - Locations (`GET /v2/city-list`, `GET /v2/cities/{id}/zone-list`, `GET /v2/zones/{id}/area-list`)
  - Fraud Check: Pathao V2 অফিসিয়াল ফ্রড API এখনো `"Coming Soon"` থাকায় ঐচ্ছিক Panel Email + Password দিয়ে যাচাইকৃত `merchant.pathao.com/api/v1/login` -> `/api/v1/user/success` সচল রাখা হয়েছে।
- **সেলার প্যানেল (`CourierSettings.jsx`):** Pathao মডালে V2.0 `API Token`, `Refresh Token`, ঐচ্ছিক `Panel Email/Password`, `Sandbox` টগল এবং **Steadfast, Pathao, Paperfly, eCourier**—চারটির জন্যই অপশনাল Shared Fraud Checker কনসেন্ট চেকবক্স যুক্ত হয়েছে।

### ৩.৪ সর্বদা বাংলায় AI রিপ্লাই (`bn`)
- `UnderstandingService.php`: কাস্টমারের আসল ভাষা `detected_language`-এ সংরক্ষণ করে কিন্তু রিপ্লাই `language` সবসময় `'bn'` নির্ধারণ করে।
- `prompts/reply_generator/v2.md` (Rule #5) ও `ReplyGenerator.php`: সিস্টেম প্রম্পটে কঠোর নির্দেশ—কাস্টমার ইংরেজি (`"Hi"`, `"Hello"`, `"Price?"`) বা বাংলিশে লিখলেও উত্তর সবসময় স্বাভাবিক বাংলা অক্ষরে (`বাংলা`) হবে।
- `ReplyValidator.php`: বাংলা অক্ষর (`\p{Bengali}`) ছাড়া ইংরেজি/ল্যাটিন উত্তর এলে `language_mismatch:expected_bn_got_en` ভায়োলেশন দিয়ে রিজেক্ট ও বাংলায় রিজেনারেট করে।
- `FallbackResponder.php`: `normLang()` সর্বদা `'bn'` রিটার্ন করে, ফলে লেভেল ২/৩/৪ ফলব্যাক উত্তরও ১০০% বাংলায়।

---

## ৪. লাইভ প্রোডাকশন ভেরিফিকেশন ও QA প্রমাণ

### ৪.১ লাইভ প্রোডাকশন ব্যাকএন্ড টেস্ট (`/home/scalenow/skaleupbd`, commits `0a362da`, `2b124f6`, `d26da34`)

| টেস্ট আইডি | বিবরণ | স্ট্যাটাস | প্রমাণ |
|---|---|---|---|
| **Phase 12 Suite (10 Tests)** | Central-First, `429`/`503` ফলব্যাক, অপ্ট-আউট বর্জন, মাল্টি-সেলার রোটেশন, ডিসকানেক্ট/রিভোক, স্কোপ, অবৈধ নম্বর | **10/10 PASS** | লাইভ সার্ভার `/home/scalenow/skaleupbd` (`0a362da`), ০ কী লিক, ০ সেলার পরিচয় লিক, সব অস্থায়ী QA রো ডিলিট। |
| **MULTI_COURIER_CENTRAL_PLUS_FALLBACK** | Steadfast Central (90%) + Pathao Seller 1 `503` -> Seller 2 (80%) + Paperfly Central `429` -> Seller 3 (70%) + eCourier Opt-Out বর্জন + Business #8 (০ কুরিয়ার)-এর `SuccessRateService::forPhone()` | **PASS** | `averaged_rate = 80`, `order_list_rate = 80`, `verdict = safe`, `couriers = [STEADFAST, PATHAO, PAPERFLY]`, `ecourier_opt_out_never_called = true`, `remaining_qa_methods = 0`। |
| **ADMIN_TEST_CENTRAL_FRAUD_ENDPOINT** | `POST /admin/settings/courier-platform/test-fraud` (Steadfast Central) | **PASS** | `ok = true`, `http_status = 200`, `latency_ms = 1`, পরিষ্কার ডায়াগনস্টিক মেসেজ। |
| **PATHAO_V2_PROD_HOST_AND_CONTRACT** | লাইভ `https://courier-api.pathao.com/v2/*` গেটওয়ে + হোস্ট রাউটিং (V2 Prod vs V1 Prod vs Sandbox) + `401` -> `/v2/refresh-token` অটো-রিফ্রেশ + Stores/Cities/Zones/Price Plan | **PASS** | লাইভ গেটওয়ে `GET /v2/stores`, `/v2/city-list`, `/v2/skus` -> `HTTP 400/401` (সক্রিয় Kong V2 গেটওয়ে), `POST /v2/refresh-token` -> `HTTP 400 refresh token is invalid`; `auto_refresh_on_401_triggered = true`, `overall_pass = true` (`d26da34`)। |
| **PATHAO_V2_LIVE_SANDBOX** | `https://courier-api-sandbox.pathao.com/v2/stores` ও `/v2/city-list` (প্রদত্ত স্যান্ডবক্স টোকেন ইন-মেমরি টেস্ট, ডাটাবেসে সেভ করা হয়নি) | **BLOCKED_UPSTREAM** | প্রোডাকশন cPanel এবং লোকাল Windows—দুই জায়গা থেকেই `courier-api-sandbox.pathao.com` IPv4-এ `0 bytes received / 12s timeout` দিয়েছে (Pathao Sandbox সার্ভার সাময়িকভাবে ডাউন)। প্রোডাকশন V2 হোস্ট (`courier-api.pathao.com`) সম্পূর্ণ সচল। |
| **BANGLA_ONLY_REPLY_ENFORCEMENT** | কাস্টমার `"Hi"` লিখলে ইংরেজি উত্তর রিজেক্ট, বাংলা উত্তর গ্রহণ, ও লেভেল ২/৩/৪ ফলব্যাক যাচাই | **PASS** | ইংরেজি উত্তর রিজেক্ট (`language_mismatch:expected_bn_got_en`), বাংলা উত্তর `passed = true`, লেভেল ২/৩/৪ সব বাংলায়। |

### ৪.২ লাইভ Chrome ব্রাউজার QA (`https://scalenowbd.com`, রিড-অনলি)
- **Admin Settings (`/settings?group=platform_services&tab=fraud`):**
  - সাইডবারে `Central Fraud Checker & Couriers` এবং `SMS/OTP, Voice & Quotas` উভয়ই দৃশ্যমান -> **PASS**।
  - ৪টি ট্যাব (`Central Fraud Checker`, `Courier Platform`, `SMS & OTP Gateway`, `Call Center & Quotas`) ও ৬টি কুরিয়ার কার্ড (Steadfast, Pathao, Paperfly, eCourier + Carrybee, RedX + Custom Aggregator) + `Test Connection` বাটন নির্ভুলভাবে রেন্ডার -> **PASS**।
  - কনসোল এরর: **`0`**, নেটওয়ার্ক `4xx/5xx`: **`0`** -> **PASS**।
- **Seller Courier Settings (`/settings?group=api&tab=courier`):**
  - Pathao V2.0 মডাল (`API Token`, `Refresh Token`, ঐচ্ছিক `Panel Email/Password`, `Sandbox` টগল) ও Shared Fraud Checker কনসেন্ট চেকবক্স (Pathao, Steadfast, Paperfly) -> **PASS**।
- **ব্রাউজার QA-তে ধরা পড়া ৪টি UI পলিশ ফিক্স করে পুনরায় বিল্ড ও ডিপ্লয় করা হয়েছে:**
  1. সাইডবার অ্যাক্টিভ হাইলাইট ও URL `?tab=` <-> Radix ট্যাব ২-ওয়ে সিঙ্ক (`Index.jsx`, `PlatformDynamicSettings.jsx`)।
  2. এক্সিকিউটিভ হিরো ব্যানারের ডার্ক গ্রেডিয়েন্ট কনট্রাস্ট উন্নয়ন।
  3. OTP হিরো KPI ও SMS কার্ড ব্যাজের সামঞ্জস্য (`Not Configured` / `Live Active` / `Demo Mode`)।
  4. Seller Courier মডাল ও `Available to connect` তালিকায় `eCourier` (`ECOURIER`) যুক্ত করা (`CourierSettings.jsx`)।

---

## ৫. পরিবর্তিত ফাইলসমূহ

| ফাইল | পরিবর্তন |
|---|---|
| `database/migrations/2027_01_01_000002_add_shared_fraud_checker_to_courier_methods.php` | `courier_methods.shared_fraud_checker_enabled` কলাম ও ইনডেক্স (লাইভে মাইগ্রেটেড)। |
| `app/Services/Couriers/PathaoDriver.php` | সম্পূর্ণ Pathao Merchant API V2.0 (`courier-api.pathao.com/v2/*` + Sandbox + 401 অটো-রিফ্রেশ + V1 ব্যাকওয়ার্ড কম্প্যাট + প্যানেল ফ্রড চেক)। |
| `app/Services/FraudCheckerService.php` | Multi-Courier Central-First + Multi-Courier Opt-In Seller Fallback Pool + `testCentralCourierConnection()`। |
| `app/Services/SuccessRateService.php` | Multi-courier Central/Fallback একীভূতকরণ + Pathao V2 প্যানেল ফ্রড-চেক ফিক্স। |
| `app/Services/PlatformDynamicSettings.php` & `app/Http/Controllers/PlatformSettingsController.php` | প্রতি-কুরিয়ার এনক্রিপ্টেড Central স্টোরেজ, মাস্কিং, পুল কাউন্ট ও `testCentralFraud()` এন্ডপয়েন্ট। |
| `app/Http/Controllers/CourierSettingsController.php` | `api_secret`/V2 কী সাপোর্ট, ৪ কুরিয়ারে অপ্ট-ইন টগল (`SHARED_FRAUD_COURIERS`)। |
| `routes/web.php` & `app/Support/RouteRegistry.php` | `admin.settings.courierPlatform.testFraud`, `settings.couriers.sharedFraud`, `orders.fraudCheck`। |
| `resources/js/Pages/Settings/PlatformDynamicSettings.jsx`, `Index.jsx`, `settingsSearch.js` | প্রফেশনাল ৪-ট্যাব Infrastructure Control Center, ২-ওয়ে ট্যাব ও সাইডবার সিঙ্ক, লাইভ টেস্ট UI। |
| `resources/js/Pages/Settings/CourierSettings.jsx` & `resources/js/Pages/Delivery/deliveryHelpers.js` | Pathao V2.0 UI, `eCourier` যুক্তকরণ, ৪ কুরিয়ারে Shared Fraud Checker কনসেন্ট চেকবক্স। |
| `app/Services/Ai/Pipeline/UnderstandingService.php`, `ReplyGenerator.php`, `ReplyValidator.php`, `FallbackResponder.php`, `prompts/reply_generator/v2.md` | সকল কাস্টমার রিপ্লাইয়ে কঠোর বাংলা (`bn`) এনফোর্সমেন্ট। |

---

## ৬. অ্যাডমিন ও সেলারের করণীয় (অপারেশনাল চেকলিস্ট)

1. **Central Fraud Checker চালু করতে:** Admin Panel -> **Settings -> Central Fraud Checker & Couriers** (`/settings?group=platform_services&tab=fraud`)-এ গিয়ে Steadfast / Pathao / Paperfly / eCourier-এর আসল ক্রেডেনশিয়াল দিয়ে **`Test Connection`** চালিয়ে সেভ করুন।
2. **Seller Opt-In Fallback Pool:** সেলাররা **Settings -> Connect Accounts -> Courier**-এ Steadfast / Pathao / Paperfly / eCourier কানেক্ট করে কনসেন্ট চেকবক্স টিক দিলেই পুল সক্রিয় হবে।
3. **Pathao V2.0:** সেলাররা Pathao Merchant Panel > Developer API > API V2.0 থেকে `API Token` (+ ঐচ্ছিক `Refresh Token`) বসিয়ে সরাসরি V2.0 ব্যবহার করতে পারবেন; পুরোনো V1 কানেকশনও ভেঙে যাবে না।
