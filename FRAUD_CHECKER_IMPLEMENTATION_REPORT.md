# Central-First Fraud Checker + Authorized Seller-Connected Steadfast Fallback — Complete Audit & Implementation Report

**প্রজেক্ট:** Scalenow Bd (Multi-Seller Courier & Order Management SaaS)  
**প্রোডাকশন URL:** `https://scalenowbd.com`  
**প্রোডাকশন পাথ:** `/home/scalenow/skaleupbd`  
**Git Branch:** `ui-redesign` (`origin/ui-redesign`)  
**ডিপ্লয়েড কমিট:** `0a362da`  
**রিপোর্টের তারিখ:** ১ জানুয়ারি ২০২৭ (Asia/Dhaka)

---

## A. Existing Codebase & Live Production Audit (পূর্বের সিস্টেম ও সমস্যার মূল কারণ)

কোনো কোড পরিবর্তনের আগে সম্পূর্ণ রিপোজিটরি এবং লাইভ প্রোডাকশন ডাটাবেস (`scalenow_skaleup`) ও `.env` অডিট করা হয়।

### ১. পূর্বের Fraud Checker কীভাবে কাজ করছিল
- **Order List (`resources/js/Pages/Orders/Index.jsx` -> `<SuccessCell fraud={o.fraud} />`)**: প্রতিটি অর্ডারে সংরক্ষিত `fraud_rate`, `fraud_verdict`, `fraud_note` স্ন্যাপশট দেখায় (যা `SuccessRateService::refreshOrderSnapshot()` এবং `RefreshFraudCheckJob` দ্বারা আপডেট হয়)।
- **Order Details (`resources/js/Pages/Orders/Show.jsx` -> `OrderController::show()`)**: `SuccessRateService::forPhone($biz, $phone, deferNetwork: true)` কল করে এবং `customer.per_courier` দিয়ে ৪টি কুরিয়ার কার্ড (**Pathao, Steadfast, RedX, CarryBee**) ও **Overall** কার্ড (Recheck বাটন -> `POST /delivery/{order}/force-check`) রেন্ডার করে।
- **Network Averaging (`app/Services/SuccessRateService.php`)**: যে কুরিয়ারগুলো বৈধ রেট দেয় সেগুলোর সরল গড় (`avg`) করে Order List ও Overall কার্ডে `headlineRate` দেখানো হয়।
- **Existing Steadfast Fraud Endpoint (`app/Services/Couriers/SteadfastDriver.php`)**: অফিশিয়াল read-only এন্ডপয়েন্ট `GET https://portal.packzy.com/api/v1/fraud_check/score/{phone}` (`Api-Key` + `Secret-Key` হেডার)।

### ২. ঠিক কী কী ভাঙা বা অনুপস্থিত ছিল (Root Causes)
১. **লাইভে ৫৪/৫৪টি অর্ডারে `fraud_verdict = 'not_checked'`:**
   - লাইভ `platform_settings`-এ কোনো Central Fraud Checker কনফিগারেশন/ক্রেডেনশিয়াল ছিল না এবং `.env`-এও কোনো Central Fraud API কী ছিল না।
   - `SuccessRateService::networkCheck()` শুধু অনুরোধকারী সেলারের নিজের `CourierMethod` চেক করত; কিন্তু লাইভ ৮টি সেলারের মধ্যে কারও Steadfast বা Pathao কানেক্টেড ছিল না (শুধু ১টি সেলারের Paperfly ছিল)।
২. **গুরুতর বাগ — `CourierSettingsController::ALLOWED_CREDENTIAL_KEYS` Steadfast-এর `api_secret` কেটে ফেলছিল:**
   - `CourierSettings.jsx` থেকে Steadfast-এর সিক্রেট পাঠানো হতো `credentials.api_secret` নামে এবং `SteadfastDriver` ও `SuccessRateService` পড়ত `api_secret`।
   - কিন্তু `CourierSettingsController.php` (লাইন ১১৮)-এ অনুমোদিত তালিকায় `'secret_key'` ছিল, **`'api_secret'`, `'client_email'`, `'client_context'`, `'pickup_store'`, `'default_weight'` অনুপস্থিত ছিল!** ফলে কোনো সেলার Steadfast (বা Pathao/Carrybee/RedX) কানেক্ট করতে গেলেই সিক্রেট কী সাইলেন্টলি বাদ পড়ে কানেকশন ফেইল করত!
৩. **কোনো Central-First -> Authorized Seller Steadfast Fallback ইঞ্জিন ছিল না:**
   - `courier_methods` টেবিলে সেলারের অপ্ট-ইন অনুমতি (`shared_fraud_checker_enabled`) ছিল না।
   - Central API কোটা শেষ, টাইমআউট বা ডাউন হলে অনুমোদিত সেলার পুল থেকে ফলব্যাক নেওয়ার কোনো ব্যবস্থা ছিল না।
৪. **Provider Error Classification ও Cooldown অনুপস্থিত ছিল:**
   - `SteadfastDriver::fraudCheck()` যেকোনো এরর (401 auth fail, 429 quota, 503 outage, timeout, malformed JSON) এবং বৈধ "কোনো রেকর্ড নেই" (`delivery_ratio: null`)—সবগুলোকেই একই `null` হিসেবে ফেরত দিত।

### ৩. যা পুনর্ব্যবহার করা হয়েছে (Zero Duplication)
- বিদ্যমান `CourierMethod` মডেল ও এনক্রিপ্টেড `credentials` (`encrypted:array`) স্টোরেজ।
- বিদ্যমান `SuccessRateService`, `RefreshFraudCheckJob`, `OrderController::show()`, `DeliveryController::forceCheck()`, এবং `Orders/Index.jsx` + `Orders/Show.jsx` ফ্রন্টএন্ড ডিজাইন।
- বিদ্যমান সেলার কুরিয়ার সেটিংস (`CourierSettings.jsx`) ও প্ল্যাটফর্ম কুরিয়ার সেটিংস (`PlatformDynamicSettings.jsx`) — কোনো নতুন ড্যাশবোর্ড বা আলাদা কুরিয়ার সিস্টেম তৈরি করা হয়নি।

---

## B. Implementation Summary (নতুন ও সংশোধিত আর্কিটেকচার)

### ১. ডাটাবেস মাইগ্রেশন (ন্যূনতম ও Backward-Compatible)
- **ফাইল:** `database/migrations/2027_01_01_000002_add_shared_fraud_checker_to_courier_methods.php`
- **পরিবর্তন:** `courier_methods` টেবিলে `shared_fraud_checker_enabled` (`boolean`, ডিফল্ট `false`, ইনডেক্সড `cm_shared_fraud_idx`) কলাম যোগ করা হয়েছে।
- **লাইভ স্ট্যাটাস:** প্রোডাকশনে `65.12ms`-এ সফলভাবে মাইগ্রেট হয়েছে; বিদ্যমান কোনো সেলারকে স্বয়ংক্রিয়ভাবে অপ্ট-ইন করা হয়নি।

### ২. Platform Central Fraud Checker (Priority 1)
- বিদ্যমান `PlatformDynamicSettings` (`courier_platform` সেকশন) ও `PlatformSettingsController::courierPlatform()`-এ এনক্রিপ্টেড Central Fraud Checker সেটিংস (`central_fraud_enabled`, `central_fraud_provider`, `central_fraud_endpoint`, `central_fraud_api_key_enc`, `central_fraud_api_secret_enc`) এবং `.env` ফলব্যাক (`CENTRAL_FRAUD_API_KEY`, `CENTRAL_FRAUD_API_SECRET`, `CENTRAL_FRAUD_ENDPOINT`) যুক্ত করা হয়েছে।
- `PlatformDynamicSettings::courierPlatformView()` অ্যাডমিন ভিউতে কী শুধু মাস্কড (`••••xxxx`) দেখায় এবং `publicView()`-এ কখনোই প্রকাশ করে না।
- `PlatformDynamicSettings.jsx`-এর বিদ্যমান **Courier Platform Settings** কার্ডেই Central API কনফিগারেশন ও `Opted-in Fallback Pool` কাউন্ট দেখানো হয়েছে।

### ৩. Independent Central-First + Seller Fallback Engine (`App\Services\FraudCheckerService`)
অনুরোধের কার্যকরী ক্রম:
1. **`validatePhoneNumber()`:** ১১-ডিজিটের বাংলাদেশি নম্বর (`01[3-9]xxxxxxxx`) যাচাই করে। ভুল ইনপুটে কখনো Central বা Seller API কল হয় না (`INVALID_PHONE_NUMBER`)।
2. **Priority 1 — `checkCentralProvider()`:** প্রথমেই Platform Central API চেষ্টা করে। সফল হলে (`ok_with_data` বা বৈধ `ok_no_records`) তৎক্ষণাৎ রিটার্ন করে—কোনো সেলার API কল হয় না।
3. **Priority 2 — `getEligibleSellerProviders()` + `checkSellerProvider()`:** Central API কোটা শেষ (`429`), অথ ফেইল (`401/403`), টাইমআউট, সার্ভার এরর (`5xx`), আনকনফিগার্ড বা ম্যালফর্মড রেসপন্স দিলে শুধুমাত্র `courier_type = 'STEADFAST' AND is_active = true AND shared_fraud_checker_enabled = true` ও বৈধ ক্রেডেনশিয়ালযুক্ত (কুলডাউনের বাইরে থাকা) সেলার পুল থেকে রাউন্ড-রবিন রোটেশনে সর্বোচ্চ `MAX_FALLBACK_ATTEMPTS = 3`টি চেষ্টা করে।
4. **Provider Failure Classification ও Cooldowns:**
   - `INVALID_PHONE_NUMBER` -> ফলব্যাক নয়।
   - `ok_no_records` (`HTTP 200` + `delivery_ratio: null`) -> বৈধ রেজাল্ট, ফলব্যাক নয়।
   - `CENTRAL_QUOTA_EXHAUSTED` / `CENTRAL_AUTH_FAILURE` / `CENTRAL_PROVIDER_UNAVAILABLE` / `MALFORMED_PROVIDER_RESPONSE` -> অ্যাডমিন লগ + কুলডাউন + ফলব্যাক।
   - `SELLER_PROVIDER_AUTH_FAILURE` (৩০ মি.), `SELLER_PROVIDER_QUOTA_EXHAUSTED` (১৫ মি.), `SELLER_PROVIDER_TIMEOUT` / `5xx` (৩ মি.) -> কুলডাউন + পরবর্তী অনুমোদিত সেলার চেষ্টা।
5. **Clear Unavailable Response (`returnUnavailableResponse()`):** সব প্রোভাইডার ব্যর্থ হলে ভুয়া ০% বা ১০০% না বানিয়ে পরিষ্কার মেসেজ দেয়: `"Fraud Checker is temporarily unavailable. Please try again later."` (`ALL_PROVIDERS_UNAVAILABLE`)।

### ৪. Seller Opt-In Control ও API Routes
- `CourierSettingsController.php`:
  - `ALLOWED_CREDENTIAL_KEYS`-এ `api_secret`, `client_email`, `client_context`, `pickup_store`, `default_weight` যোগ করে Steadfast/Pathao/Carrybee/RedX কানেকশন বাগ ফিক্স করা হয়েছে।
  - `store()`, `update()` এবং নতুন `POST /settings/couriers/{courier}/shared-fraud` (`settings.couriers.sharedFraud`) এন্ডপয়েন্টে `shared_fraud_checker_enabled` সেভ/টগল যুক্ত হয়েছে (শুধু নিজ ব্যবসার সক্রিয় Steadfast কানেকশনের জন্য)।
  - ডিসকানেক্ট (`destroy`) বা অফ (`toggle`) করলে তৎক্ষণাৎ ফলব্যাক পুল থেকে বাদ পড়ে।
- `OrderController::fraudCheck()` (`POST /orders/fraud-check`, `throttle:30,1`, `orders.fraudCheck`) — প্রমাণিত সেলার-স্কোপড স্ট্যান্ড্যালোন ফ্রড চেক API।
- `SuccessRateService::networkCheck()` ও `refreshOrderSnapshot()`: Central-First + Authorized Seller Steadfast Fallback যুক্ত করে Order List সাকসেস রেট কলাম এবং Order Details-এর ৪ কুরিয়ার কার্ডে সম্পূর্ণ সামঞ্জস্য বজায় রাখা হয়েছে।

---

## C. Security Verification (নিরাপত্তা যাচাই)

- **Explicit Opt-In Only:** ডিফল্ট `false`; অনুমোদনবিহীন কোনো সেলার (`shared_fraud_checker_enabled = false`) বা নিষ্ক্রিয়/ডিসকানেক্টেড অ্যাকাউন্ট কখনো ফলব্যাক পুলে প্রবেশ করে না (কোড-লেভেল ডাবল গার্ড)।
- **Credential Privacy:** `courier_methods.credentials` (`encrypted:array`) ও `platform_settings` (`Crypt::encryptString`) এনক্রিপ্টেড। রেসপন্স বা লগে কখনোই API key, secret, credential-owner নাম বা `business_id` প্রকাশ হয় না।
- **Strict API Scope Restriction:** শেয়ার্ড সেলার Steadfast কী দিয়ে শুধুমাত্র হার্ডকোডেড রিড-অনলি এন্ডপয়েন্ট `GET https://portal.packzy.com/api/v1/fraud_check/score/{phone}` কল হয়। কখনোই `/create_order`, `/status_by_*`, `/payments`, `/get_balance` বা সেলারের ডেলিভারি হিস্ট্রি অ্যাক্সেস করা হয় না।
- **Ownership Enforcement:** `CourierSettingsController::toggleSharedFraud()`-এ `abort_unless((int) $courier->business_id === $this->businessId($request), 404)` ও `RouteRegistry` (`['shop', 'settings', 'edit']`) দ্বারা অন্য সেলারের সেটিংস পরিবর্তন সম্পূর্ণ বন্ধ।
- **Immediate Revocation:** অপ্ট-আউট বা ডিসকানেক্ট করার সাথে সাথে পরবর্তী রিকোয়েস্ট থেকে বাদ পড়ে, আর সেলারের নিজস্ব কুরিয়ার বুকিং আগের মতোই সচল থাকে।

---

## D. Testing Results (Phase 12 — ১০/১০ টেস্ট লাইভ সার্ভারে পরিচালিত)

সব টেস্ট লাইভ প্রোডাকশন এনভায়রনমেন্টে (`/home/scalenow/skaleupbd`, commit `0a362da`) `Http::fake()` ও অস্থায়ী সিন্থেটিক ক্রেডেনশিয়াল দিয়ে চালানো হয়েছে (কোনো রিয়েল কোটা নষ্ট করা হয়নি এবং টেস্ট শেষে সব অস্থায়ী রো মুছে ফেলা হয়েছে):

| টেস্ট | বিবরণ | স্ট্যাটাস | প্রমাণ |
|---|---|---|---|
| **Test 1** | Central API Success | **PASS** | ১টি কল (শুধু Central), ০টি সেলার কল, `rate = 88.5`, `source_tier = central`, ০ কী লিক। |
| **Test 2** | Central Quota Exhausted (`429`) | **PASS** | Central `429` -> অনুমোদিত সেলার ফলব্যাক `rate = 92`, Seller C বাদ, ০ কী/ওনার লিক। |
| **Test 3** | Central API Unavailable (`503`) | **PASS** | Central `503` -> অনুমোদিত সেলার ফলব্যাক `rate = 75`, অ্যাপ স্থিতিশীল। |
| **Test 4** | Unauthorized Seller C Exclusion | **PASS** | Seller A & B (`true`) এলিজিবল, Seller C (`false`) সম্পূর্ণ বাদ। |
| **Test 5** | Multiple Fallback Providers | **PASS** | Central `429` -> Seller A `503` (কুলডাউনে গেল) -> Seller B `200` (`rate = 84`), Seller C কখনো কল হয়নি। |
| **Test 6** | All Providers Fail | **PASS** | `ok = false`, `status = unavailable`, `rate = null`, `ALL_PROVIDERS_UNAVAILABLE` (কোনো ভুয়া স্কোর নয়)। |
| **Test 7** | Authorization Revoked | **PASS** | Seller A অপ্ট-আউট করতেই পুল থেকে বাদ, কিন্তু তার `is_active = true` পার্সোনাল কানেকশন অক্ষুণ্ণ। |
| **Test 8** | Seller Disconnects Steadfast | **PASS** | `is_active = false` করতেই পুল থেকে তাৎক্ষণিক বাদ (`eligible = 0`)। |
| **Test 9** | Strict Endpoint Scope + No-Records + Invalid Input | **PASS** | ১২/১২ HTTP কল শুধু `/fraud_check/score/{phone}`-এ; অবৈধ ফোনে ০ কল (`INVALID_PHONE_NUMBER`); Central `200 {delivery_ratio: null}` -> `no_records`, ০ ফলব্যাক কল। |
| **Test 10** | Existing System Compatibility | **PASS** | `SuccessRateService` ২ কুরিয়ারের গড় (`90` ও `80` -> `85%`, `safe`), `api_secret`/`client_email`/`client_context` allowlist ফিক্সড, `failed_jobs = 0`। |
| **Real Provider Live Verification** | প্রকৃত Central/Steadfast কী দিয়ে লাইভ কল | **REQUIRES REAL CREDENTIALS** | বর্তমানে প্রোডাকশনে কোনো বাস্তব Central বা Steadfast API কী সেভ করা নেই; অ্যাডমিন বা কোনো সেলার আসল Steadfast কী যোগ করলেই লাইভে সরাসরি কাজ শুরু করবে। |

---

## E. Files Changed

| ফাইল | ধরন | প্রয়োজনীয়তা |
|---|---|---|
| `database/migrations/2027_01_01_000002_add_shared_fraud_checker_to_courier_methods.php` | Created | `courier_methods.shared_fraud_checker_enabled` অপ্ট-ইন কলাম (ডিফল্ট `false`)। |
| `app/Services/FraudCheckerService.php` | Created | স্বাধীন Central-First + Authorized Seller Steadfast Fallback ইঞ্জিন, এরর ক্লাসিফিকেশন, কুলডাউন ও রেসপন্স নরমালাইজেশন। |
| `app/Models/CourierMethod.php` | Modified | `shared_fraud_checker_enabled` বুলিয়ান কাস্ট। |
| `app/Services/SuccessRateService.php` | Modified | `networkCheck()` ও `refreshOrderSnapshot()`-এ Central-First + Fallback যুক্ত করা ও Order List/Details সামঞ্জস্য রাখা। |
| `app/Services/PlatformDynamicSettings.php` | Modified | `courier_platform`-এ এনক্রিপ্টেড Central Fraud Checker সেটিংস, মাস্কড অ্যাডমিন ভিউ ও পুল কাউন্ট। |
| `app/Http/Controllers/PlatformSettingsController.php` | Modified | `courierPlatform()`-এ Central Fraud API Key/Secret এনক্রিপ্ট করে সেভ ও কুলডাউন ক্লিয়ার। |
| `app/Http/Controllers/CourierSettingsController.php` | Modified | `api_secret` / `client_email` / `client_context` বাগ ফিক্স, `shared_fraud_checker_enabled` সংরক্ষণ ও `toggleSharedFraud()` এন্ডপয়েন্ট। |
| `app/Http/Controllers/OrderController.php` | Modified | স্ট্যান্ড্যালোন `POST /orders/fraud-check` এন্ডপয়েন্ট। |
| `routes/web.php` & `app/Support/RouteRegistry.php` | Modified | `settings.couriers.sharedFraud` ও `orders.fraudCheck` রাউট ও পারমিশন রেজিস্ট্রেশন। |
| `resources/js/Pages/Settings/CourierSettings.jsx` | Modified | বিদ্যমান Steadfast মডাল ও কানেক্টেড কার্ডে একটিমাত্র অপশনাল শেয়ার্ড Fraud Checker অপ্ট-ইন চেকবক্স। |
| `resources/js/Pages/Settings/PlatformDynamicSettings.jsx` | Modified | বিদ্যমান Courier Platform Settings কার্ডে Central Fraud Checker API Key/Secret ফর্ম। |

---

## F. Remaining Operational Items (স্বচ্ছ তালিকা)

1. **Central Fraud Checker API Credentials (অ্যাডমিন অ্যাকশন প্রয়োজন):** প্ল্যাটফর্ম অ্যাডমিন প্যানেলে **Settings -> SMS/OTP, Courier & Voice -> Courier Platform Settings -> Central Fraud Checker (Priority 1)**-এ প্ল্যাটফর্মের আসল Steadfast (বা Central Aggregator) API Key ও Secret Key বসিয়ে সেভ করলে সব সেলারের Order List ও Order Details-এ তাৎক্ষণিকভাবে Central Fraud Checker চালু হয়ে যাবে।
2. **Seller Fallback Pool:** যেসব সেলার **Settings -> Courier Integration**-এ নিজেদের Steadfast অ্যাকাউন্ট কানেক্ট করে অপশনাল চেকবক্সটি টিক দেবেন, তারাই স্বয়ংক্রিয়ভাবে Priority 2 Fallback Pool-এ যুক্ত হবেন (এবং `api_secret` বাগ ফিক্স হওয়ায় এখন Steadfast কানেকশন সঠিকভাবেই সেভ হবে)।
3. **RedX ও CarryBee Fraud Endpoints:** অফিসিয়াল API ডকুমেন্টেশন অনুযায়ী RedX ও CarryBee-এর কোনো পাবলিক ফ্রড-চেক এন্ডপয়েন্ট নেই (যদি না কোনো Multi-Courier Central Aggregator কনফিগার করা হয়); তাই সরাসরি কুরিয়ার মোডে এরা নিজস্ব শপ-হিস্ট্রি দেখায় এবং Central Aggregator কনফিগার করলে ৪টি কুরিয়ার কার্ডেই নেটওয়ার্ক ডেটা দেখাবে।
