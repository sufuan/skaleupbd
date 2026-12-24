# Scalenow Bd — সম্পূর্ণ কোডবেস, UI/UX, নিরাপত্তা ও প্রোডাকশন প্রস্তুতি অডিট রিপোর্ট (Parts 0–10)

> **তারিখ:** ২৪ ডিসেম্বর ২০২৬  
> **রিপো / ব্রাঞ্চ / Commit:** `sufuan/skaleupbd` · `ui-redesign` · `2efcf50`  
> **মোড:** ১০০% Read-Only (কোনো অ্যাপ ফাইল, PHP, JS, JSX, CSS, কনফিগ, মাইগ্রেশন বা প্যাকেজ পরিবর্তন করা হয়নি)  
> **সিমুলেশন নোট:** এই অডিটে মনে রাখা হয়েছে যে এটি বর্তমানে **সিমুলেশন/ডেভেলপমেন্ট** অবস্থায় আছে — ডামি ডেটা ও এখনো চালু না-হওয়া অপশনাল ফিচার (যেমন Payroll, Task/Support placeholder, নিষ্ক্রিয় WhatsApp templates) স্বাভাবিক। **শুধু প্রকৃত বাগ, নিরাপত্তা ঝুঁকি, পারফরম্যান্স সমস্যা, ডিজাইন বিশৃঙ্খলা ও UX বাধাগুলোকেই সমস্যা হিসেবে চিহ্নিত করা হয়েছে।**

---

## নির্বাহী সারাংশ (Executive Summary)

**প্রোডাকশন প্রস্তুতির রায়:** **READY WITH CONDITIONS (শর্তসাপেক্ষে প্রস্তুত)**

Scalenow Bd-এর **কোর কমার্স আর্কিটেকচার খুবই মজবুত** — অর্ডার প্রাইসিং, স্টক রিজার্ভেশন, পয়েন্ট কাটা (`TokenService`), SSRF-নিরাপদ বাহ্যিক কল (`SafeHttp`), এবং ৭৪৭টি ফ্রন্টএন্ড URL ও ১০১টি মেনু লিংকের মধ্যে **০টি স্থায়ী 404/405 লিংক এরর** প্রমাণ করে যে ভিত্তিটি শক্ত।

তবে **প্রোডাকশনে যাওয়ার আগে (Wave 1)** কিছু গুরুত্বপূর্ণ নিরাপত্তা, সার্ভার লোড ও নির্ভরযোগ্যতার ঝুঁকি অবশ্যই ঠিক করতে হবে — বিশেষ করে ১টি **P0 SSRF ঝুঁকি**, **১৬টি throttle-বিহীন API/webhook রাউট**, **প্রতি ২ সেকেন্ডে সব পেজে চলা Call Center পোলিং**, **`composer audit`-এর ১৭টি HIGH advisory**, **গ্লোবাল `invoice_seq`**, **HTTP Security Headers না থাকা**, **বাংলা ওয়েবফন্ট না থাকা**, এবং **Stored-only অ্যাডমিন সেটিংস ফর্ম**।

### এক নজরে সব ফাইন্ডিংয়ের সংখ্যা
| গুরুত্ব | সংখ্যা | অর্থ |
|---|---:|---|
| **P0** (প্রোডাকশন ব্লকার) | **1** | এখনই ঠিক না করলে নিরাপত্তা/ডেটা ক্ষতি নিশ্চিত |
| **P1** (লঞ্চের আগে ঠিক করুন) | **19** | লঞ্চের আগে ফিক্স করা অত্যন্ত জরুরি |
| **P2** (লঞ্চের পরপরই ঠিক করুন) | **26** | মান, UX ও রক্ষণাবেক্ষণ উন্নত করবে |
| **P3** (সুবিধামতো পরিষ্কার করুন) | **5** | ছোটখাটো পরিচ্ছন্নতা |
| **মোট** | **51** | **VERIFIED: 50 · SUSPECTED: 1** |

---

## Part 0 — ইনভেন্টরি ও বেসলাইন স্বাস্থ্য (Inventory & Baseline)

### ০.১ কোডবেসের আসল সংখ্যা
| উপাদান | সংখ্যা | আকার / নোট |
|---|---:|---|
| PHP ফাইল (`app/`) | **473** | 4,220.5 KB (473টির সবকটিই syntax error-মুক্ত) |
| JS/JSX ফাইল (`resources/js/`) | **230** | 161টি Inertia পেজসহ |
| CSS ফাইল | **12** | `resources/css` ও `resources/js` মিলিয়ে |
| রাউট (`routes/web.php` ও `auth.php`) | **626** | POST: 357 · GET: 191 · DELETE: 36 · PATCH: 27 · PUT: 9 · ANY: 6 |
| Controllers | **78** | |
| Models | **141** | `$guarded=[]`: 122 · Global Scope ছাড়া `business_id`: 38 |
| Services | **172** | |
| Background Jobs | **21** | |
| Artisan Commands | **28** | |
| Migrations | **112** | `no_down`: 0 · FK refs: 130 · `softDeletes`: 2 · index/unique: 297 |
| Laravel Policies (`app/Policies/`) | **0** | পারমিশন চলে `RouteRegistry` + `PermissionGate` দিয়ে |
| Translation Keys | **bn: 4,897 / en: 4,488** | 409টি কী-র পার্থক্য |
| Test Files (`tests/`) | **198** | 197 PHP + 5 JS test files |

### ০.২ বেসলাইন চেকের ফলাফল
| চেক | ফলাফল | বিস্তারিত |
|---|---|---|
| `php -l app/` | **PASS** | 473 ফাইল, **0 syntax error** |
| `composer validate --no-check-publish` | **PASS** | বৈধ `composer.json` |
| `npm run build` | **PASS (11.83s)** | বড় JS chunks: `app.js` **400.22 kB**, `AppLayout.js` **359.10 kB**, `Landing.js` **238.56 kB**, `Settings/Index.js` **121.62 kB**, `Dashboard.js` **65.95 kB**, `Inbox.js` **56.58 kB** |
| JS Unit Tests (`node --test`) | **1 FAIL** | **`Q0-001`:** `resources/js/Pages/Orders/orderHelpers.test.mjs:100` (`null !== 100`) — `evaluateSuccessRate` এর নিরাপত্তা ফিক্সের পর পুরনো টেস্ট আপডেট হয়নি |
| `composer audit` | **85 Advisories** | **17 HIGH · 56 MEDIUM · 12 LOW · 0 abandoned** (13 packages) |
| `npm audit` | **1 Moderate** | `axios` 1.21.1 (`GHSA-26pv-57r2-4g6r`, CWE-918) |
| `php artisan schedule:list` | **Not verified** | লোকাল MySQL (`127.0.0.1:3306`) বন্ধ থাকায় `cache_locks` কোয়েরি ব্যর্থ |
| Full PHPUnit Suite | **1,402 PASS / 4 FAIL / 1 ERR** | **1,408 tests · 16,298 assertions · 524.9s (~8m 55s)** · 1 SKIPPED · 1 DEPRECATION |

### ০.৩ সবচেয়ে বড় ফাইলসমূহ (Hotspots — Top 10)
| লাইন | PHP ফাইল | লাইন | JSX/JS ফাইল |
|---:|---|---:|---|
| 6,379 | `app/Services/RuleBrainService.php` | 3,834 | `resources/js/Pages/Settings/Index.jsx` |
| 2,440 | `app/Http/Controllers/SettingsController.php` | 2,107 | `resources/js/Pages/Orders/Show.jsx` |
| 1,801 | `app/Http/Controllers/OrderController.php` | 2,095 | `resources/js/Pages/Messages/Inbox.jsx` |
| 1,643 | `app/Http/Controllers/MessagesController.php` | 2,090 | `resources/js/Pages/Dashboard.jsx` |
| 1,498 | `app/Services/StorefrontService.php` | 1,827 | `resources/js/Pages/Pos/Index.jsx` |
| 1,482 | `app/Services/OrderService.php` | 1,541 | `resources/js/Pages/Settings/AiSettingsWorkspace.jsx` |
| 1,388 | `app/Http/Controllers/InventoryController.php` | 1,336 | `resources/js/Pages/Storefront/Setup.jsx` |
| 1,328 | `app/Http/Controllers/CallCenterController.php` | 1,268 | `resources/js/Pages/Inventory/Products.jsx` |
| 1,292 | `app/Services/AiTalkerService.php` | 1,191 | `resources/js/Pages/Orders/Index.jsx` |
| 1,249 | `app/Support/RouteRegistry.php` | 1,191 | `resources/js/Pages/Delivery/Parcels.jsx` |

**সবচেয়ে বেশি পরিবর্তন হওয়া (Churn) ফাইল (গত ১০০ কমিট):** `AiPipelineOrchestrator.php` (18x), `Settings/Index.jsx` (16x), `routes/web.php` (15x), `ReplyValidator.php` (13x), `Inbox.jsx` (12x), `SettingsController.php` (12x), `MessagesController.php` (12x), `ReplyGenerator.php` (12x), `RouteRegistry.php` (11x)।

বিস্তারিত ম্যাপ: [ROUTES_MATRIX.md](ROUTES_MATRIX.md) · [PAGES_MAP.md](PAGES_MAP.md) · [SETTINGS_MAP.md](SETTINGS_MAP.md)

---

## মডিউল-ভিত্তিক পূর্ণ রিভিউ (Module-by-Module Summary)

| # | মডিউল | রাউট | কী ঠিক আছে (ভালো দিক) | কী ঠিক নেই / উন্নতির সুযোগ | সিমুলেশন নোট |
|---|---|---|---|---|---|
| ১ | **Orders ও POS** | 37 + 6 | `DB::transaction()` + `lockForUpdate()`, শূন্য পয়েন্টেও পুরনো অর্ডার লাইফসাইকেল চালু | `Q3-001` গ্লোবাল `invoice_seq`; `Q3-005` Auto Pick claim lock নেই; `Q0-001` স্টেল JS টেস্ট; বিশাল ফাইল (`OrderController` 1,801 / `Orders/Show.jsx` 2,107 লাইন) | ডামি অর্ডার স্বাভাবিক |
| ২ | **Products ও Inventory** | 34 | ভ্যারিয়েন্ট ও কম্বো স্টক আলাদা হিসাব, CSV ইমপোর্ট/এক্সপোর্ট, ইমেজ হ্যাশ ম্যাচিং | **`Q4-001` (P0) SSRF** (`storeRemoteImage` `:940-946`); `Q4-009` `dangerouslySetInnerHTML` (`Products.jsx:722`) | — |
| ৩ | **Customers** | 9 | `aggregatesFor()`-এ N+1 ফিক্সড (১ গ্রুপড কোয়েরি); Delivered বনাম Returned আলাদা | গ্লোবাল tenant scope নেই (`Q2-002`) | ডামি ক্রেতা স্বাভাবিক |
| ৪ | **Messages ও AI** | 34 | নতুন AI-first পাইপলাইন + `OrderBreakdownFormatter` (OB325 ফিক্স); `ZernioWebhookController` fail-closed + dedupe | `Q2-001` লিগ্যাসি `RuleBrainService` (6,379 লাইন) পাশাপাশি চালু; `Q8-002` `Inbox.jsx` প্রতি ৩.৫ সেকেন্ডে পোল করে | `WhatsAppTemplatesPanel` শুধু চালু+কানেক্ট থাকলে দেখায় |
| ৫ | **Marketing** | 17 | ৯টি অটোমেশন ফ্লো, গ্রোথ ফানেল ও ROI রিপোর্ট | `Q1-005` হার্ডকোডেড `FEST10`/`RETURN50` (৫ ফাইলে); `sms/nishchit` throttle-বিহীন (`Q4-002`); Sent History UI ও শিডিউলিং নেই | SMS গেটওয়ে সিমুলেশন স্বাভাবিক |
| ৬ | **Ads ও Pixel** | 18 | ভ্যালিডেশন ফেইলে এখন error toast দেখায়; `ads/accounts` ও `ads/auto-sync`-এ throttle আছে | `ads/connect`, `ads/sync`, `ads/test-connection`, `pixel/*/test`-এ throttle নেই | — |
| ৭ | **Finance** | 16 | এন্ট্রি-অনলি স্টাফদের ব্যালেন্স সঠিকভাবে মাস্ক করা; void/reversal হিসাব | `Q3-002` ডাবল `accountsPayload` কল (`FinanceController:86`); `Q3-003` সব Delivered অর্ডার মেমোরিতে লোড (`:121-125`) | — |
| ৮ | **Courier ও Delivery** | 21 | ৬টি কুরিয়ার ড্রাইভার (`Pathao`, `Steadfast`, `RedX`, `Carrybee`, `Paperfly`, `ECourier`); স্বয়ংক্রিয় স্ট্যাটাস সিঙ্ক | **৬টি কুরিয়ার ওয়েবহুকে throttle নেই (`Q4-002`)** | — |
| ৯ | **Storefront ও WooCommerce** | 66 | `SafeHttp.php` (চমৎকার SSRF গার্ড); পাবলিক `/order`-এ rate limit + honeypot + DB প্রাইস | **২টি WooCommerce + ৭টি storefront webhook-এ throttle নেই (`Q4-002`)**; `WooConnectSection` ৮ সেকেন্ডে পোল (`Q8-002`); `home.blade.php:83,134` unescaped `{!! !!}` (`Q4-008`) | WooCommerce **HIGH risk** — আগে টেস্ট ছাড়া হাত দেবেন না |
| ১০ | **Call Center ও PBX** | 43 | `/api/pbx/*` fail-closed + throttle; `CallCenterSetupGate` | **`Q7-002` (P1) প্রতি ২ সেকেন্ডে সব পেজে `/call-center/incoming/pending` পোল**; `Q8-003` `phone.js` টাইমার লিক (4 set / 3 clear) | প্যাক না থাকলে সেটআপ পেজ স্বাভাবিক |
| ১১ | **Settings ও Staff/Roles** | 100 | `settingsSearch.js` বাংলা+ইংরেজি+Banglish সার্চ; এনক্রিপ্টেড কী (`last4`) | **`Q2-004` Stored-only ফর্ম** (`ai_limits`, `sms_otp`, `courier_platform`, `call_center_pricing`); `Q1-003` ডুপ্লিকেট `SELLER_CATALOG`; বিশাল ফাইল (`Index.jsx` 3,834 লাইন) | — |
| ১২ | **Purchase / HRM / Work Inbox / Reports / Billing / Admin** | 18+27+10+10+7+71 | সুসংগঠিত কন্ট্রোলার, `PlatformHomeService`, পেরোল ডিফল্ট বন্ধ | `Q1-006` `task` ও `support` এখনো `Module/Placeholder.jsx`; `Q3-004` কাঁচা `$e->getMessage()` | Placeholder এখন সিমুলেশন হিসেবে গ্রহণযোগ্য, লঞ্চে লুকানো ভালো |

---

## Part 1 — ডুপ্লিকেট ও অব্যবহৃত কোড (Duplication & Dead Code)

- **PHP ডুপ্লিকেট ক্লোন (৮+ নন-এম্পটি লাইন):** **117টি** (`ReplyGenerator`/`SummaryUpdater`/`UnderstandingService`-এ LLM usage logging ব্লক ৩ বার; `AiSimulateInbound` ও `AiSimulateMetaDeletion`; `TikTokCheckLinksCommand` ও `WhatsAppCheckLinksCommand`)।
- **JS/JSX ডুপ্লিকেট ক্লোন:** **251টি** — সবচেয়ে উল্লেখযোগ্য: **`Q1-002`** ৫টি Storefront partial-এ (`ApiKeySection.jsx`, `ProductMappingSection.jsx`, `WebhookSection.jsx`, ইত্যাদি) `xsrf()` ও `call()` হুবহু কপি-পেস্ট! এছাড়া `Auth/*` ফর্ম ফিল্ড এবং `Help/*` লিংক টেমপ্লেট।
- **কপি-পেস্ট ড্রিফট (`Q1-003`):** `resources/js/Pages/Settings/Index.jsx:199-231` (`SELLER_CATALOG` ও `PLATFORM_CATALOG`) ডুপ্লিকেট হয়ে পড়ে আছে পুরনো লেবেলসহ (`API Connection`, `Calls & Orders`), অথচ আসল সার্চ চলে `settingsSearch.js` দিয়ে।
- **Dead Code (`Q1-004`):** ৭টি অব্যবহৃত Breeze কম্পোনেন্ট — `Checkbox.jsx`, `DangerButton.jsx`, `InputError.jsx`, `InputLabel.jsx`, `PrimaryButton.jsx`, `SecondaryButton.jsx`, `TextInput.jsx`। *(নোট: `StorefrontTheme.php` PHP-তে অব্যবহৃত দেখালেও Blade view `storefront/*.blade.php`-এ সক্রিয়ভাবে ব্যবহৃত — তাই এটি dead নয়!)*
- **ওভারল্যাপিং ফিচার (`Q1-005`):** হার্ডকোডেড কুপন (`FEST10`, `RETURN50`) ৫টি ফাইলে ছড়ানো; `AiSettingsWorkspace` বনাম লিগ্যাসি `RuleBrainService` নিয়মাবলী।

---

## Part 2 — আর্কিটেকচার ও রক্ষণাবেক্ষণ (Architecture & Maintainability)

### বর্তমান আর্কিটেকচার চিত্র (Mermaid)
```mermaid
flowchart TD
    UI["Inertia React 18 (161 Pages, 381 Button Styles)"] --> MW["Middleware: ForceHttps -> StorefrontHost -> Locale -> Inertia -> PlatformDynamicGate -> PermissionGate -> TokenGate"]
    MW --> CTRL["78 Controllers (Settings 2,440L, Orders 1,801L, Messages 1,643L)"]
    CTRL --> SVC["172 Services (No Global Tenant Scope, No Policies)"]
    SVC --> LEG["Legacy RuleBrainService (6,379L)"]
    SVC --> NEW["New AI Pipeline (16 files + 11 Tools)"]
    SVC --> CORE["OrderService / StockService / TokenService (lockForUpdate)"]
    CORE --> DB[("MySQL (141 Models, 122 guarded=[])")]
    SVC --> Q["Database Queue (21 Jobs, 1-min cPanel cron)"]
```

### প্রস্তাবিত টার্গেট আর্কিটেকচার (ভবিষ্যৎ রিফ্যাক্টর — এখন নয়)
```mermaid
flowchart LR
    UI["Design System (12 Core Components, Bangla Font)"] --> HTTP["Thin Controllers + Policies + FormRequests"]
    HTTP --> DOMAIN["Focused Domain Services (Scoped by Tenant Context)"]
    DOMAIN --> AI["Single AI-First Pipeline (RuleBrain retired)"]
    DOMAIN --> JOBS["Hardened Jobs (tries + backoff + failed + unique)"]
```

### মূল আর্কিটেকচারাল আবিষ্কার
- **লিগ্যাসি বনাম নতুন AI (`Q2-001`):** `RuleBrainService.php` (6,379 লাইন) ও `AiPipelineOrchestrator.php` (1,216 লাইন) দুটি ইঞ্জিনই চালু। `SellerAiSettingsService::pipelineMode()` (`legacy`/`shadow`/`ai_first`) দিয়ে নিয়ন্ত্রিত। **অপসারণের শর্ত:** আগে characterization test, সব শপ `ai_first`-এ নিয়ে অন্তত ২ সপ্তাহ স্থিতিশীল চলা, তারপরই লিগ্যাসি মুছুন।
- **টেন্যান্সি (`Q2-002`):** ১৪১টি মডেলের মধ্যে **৩৮টি `business_id` মডেলে কোনো Global Tenant Scope নেই**; `app/Policies/` সম্পূর্ণ ফাঁকা (**`Q2-003`**)।
- **Configuration Sprawl (`Q2-004`):** সেটিংস ছড়িয়ে আছে `.env`, `config/` (20 ফাইল), `platform_settings`, `settings`, `seller_settings`, JSON blob-এ। **`ai_limits`, `sms_otp`, `courier_platform`, `call_center_pricing` শুধু সেভ হয়, লাইভ ইঞ্জিন পড়ে না!**
- **Error Handling (`Q2-005`):** `app/`-এ **৫৮টি multi-line swallowed catch block** পাওয়া গেছে।
- **Background Work (`Q2-006`, `Q2-007`):** ২১টি জবের মধ্যে **৫টিতে `$tries` নেই** (`ProcessAiReplyJob`, `ProcessMediaMessageJob`, `ProcessVoiceMessageJob`, `RefreshFraudCheckJob`, `SendWebPushJob`), **১৬টিতে `$backoff` নেই**, **১৬টিতে `failed()` নেই**। ৭টি scheduled কমান্ডে (`ai:process-pending`, `workinbox:run`, `pricing:expire-cycles`, `storefront:lapse-sweep`, `growth:rollup`, `growth:tasks`, `growth:reconcile`) `withoutOverlapping()` নেই।
- **`env()` বাইরে (`Q2-008`):** `PlatformDynamicSettings.php:254-255`-এ `env('GEMINI_API_KEY')` সরাসরি ব্যবহার।

---

## Part 3 — ব্যাকএন্ড সঠিকতা ও ডেটা ইন্টিগ্রিটি

- **অর্ডার, স্টক ও পয়েন্ট (Production Critical — GREEN ভিত্তি + ১টি P1 ঝুঁকি):**
  - `OrderService`, `TokenService`, এবং `StockService`-এ যথাযথ `DB::transaction()` ও `lockForUpdate()` আছে।
  - **`Q3-001` (P1):** `OrderService::nextInvoice()` (`:36-45`) **গ্লোবাল** `business.invoice_seq` কী ব্যবহার করে (`business.{$businessId}.invoice_seq` নয়) এবং atomic লক ছাড়া আপডেট করে — দুই শপের অর্ডার সিকোয়েন্স মিশে যায় এবং একসাথে ২টি অর্ডারে সংঘর্ষ হতে পারে।
- **Finance পারফরম্যান্স (`Q3-002`, `Q3-003`):**
  - `FinanceController.php:86`-এ `!$canSee` হলেও ব্যালেন্সসহ `accountsPayload($biz)` ডাবল কল হয় (ডেটা লিক নয় — লাইন ১০৩-এ মাস্কড — তবে অপ্রয়োজনীয় কোয়েরি)।
  - `FinanceController.php:121-125`-এ সব Delivered কুরিয়ার অর্ডার মেমোরিতে এনে `filter()`/`sum()` করা হয়।
- **কাঁচা এরর মেসেজ (`Q3-004`):** ৪৬টি জায়গায় `$e->getMessage()` সরাসরি error flash/JSON-এ রিটার্ন হয়।
- **Auto Pick Lock (`Q3-005`):** `orders` টেবিলে `picked_by`/`picked_at` না থাকায় দুজন স্টাফ একসাথে একই অর্ডার নিতে পারে।
- **Timezone:** `config/app.php:68`-এ DB UTC ও UI `Asia/Dhaka` (`DhakaTime`) — সামঞ্জস্যপূর্ণ।

---

## Part 4 — নিরাপত্তা ও প্রাইভেসি (Security & Privacy)

> **P0 নিরাপত্তা সতর্কতা:** **`Q4-001`** (SSRF) প্রোডাকশনের আগে অবশ্যই ফিক্স করতে হবে!

| ID | গুরুত্ব | নিরাপত্তা সমস্যা | প্রমাণ |
|---|---|---|---|
| **Q4-001** | **P0** | **SSRF ঝুঁকি:** `InventoryController::storeRemoteImage()` কোনো `SafeHttp`/`IpGuard` ছাড়াই যেকোনো URL ডাউনলোড করে | `app/Http/Controllers/InventoryController.php:940-946` |
| **Q4-002** | **P1** | **১৬টি API/Webhook রাউটে `throttle:` নেই** (৬ কুরিয়ার, ২ WooCommerce, `sms/nishchit`, ৭ স্টোরফ্রন্ট ওয়েবহুক) | `routes/web.php:837-838, 852-859` |
| **Q4-003** | **P1** | **`composer audit`:** **85টি advisory (17 HIGH, 56 MEDIUM, 12 LOW)** — `laravel/framework` 13.42.0 (25), `guzzle` 8.5.0 (6), `spomky-labs/pki-framework` (13), `symfony/*` | `audit-scratch/composer_audit.json` |
| **Q4-005** | **P1** | **গ্লোবাল HTTP Security Headers নেই** (CSP, HSTS, X-Frame-Options, Referrer-Policy, Permissions-Policy) | শুধু `DeliveryController.php:49`-এ `nosniff` |
| **Q4-006** | **P1** | **১২২/১৪১টি মডেলে `$guarded = []`** (ম্যাস-অ্যাসাইনমেন্ট ডিফেন্স শুধু কন্ট্রোলার ভ্যালিডেশনের ওপর) | `app/Models/*.php` |
| **Q4-004** | **P2** | **`npm audit`:** ১টি moderate advisory (`axios` 1.21.1, CWE-918) | `audit-scratch/npm_audit.json` |
| **Q4-007** | **P2** | `SmsWebhookController::amarsms()` unauthenticated (AmarSMS সিগনেচার দেয় না; forward-only গার্ড আছে) | `SmsWebhookController.php:24-50` |
| **Q4-008** | **P2** | স্টোরফ্রন্ট Blade-এ unescaped `{!! !!}` (লিগ্যাসি `home.blade.php:83,134`; `page.blade.php:121,127,133`) | `resources/views/storefront/` *(SUSPECTED)* |
| **Q4-010** | **P2** | `config/session.php`-এ `encrypt=false`, `secure` env-নির্ভর (প্রোডাকশনে `.env` চেক আবশ্যক) | `config/session.php:50, 172` |
| **Q4-009** | **P3** | একমাত্র `dangerouslySetInnerHTML` (`Inventory/Products.jsx:722`, প্যাজিনেশন লেবেল) | `Products.jsx:722` |

**নিরাপত্তার ভালো দিক:** `/dev-login/{role}` কঠোরভাবে fail-closed (`routes/web.php:43-50`), `public/dev-autofill.js` মুছে ফেলা হয়েছে, `SafeHttp.php` চমৎকার SSRF প্রতিরক্ষা দেয়, `User.php:15` পাসওয়ার্ড/TOTP লুকায়, এবং `console.log`/`debug` ০টি।

---

## Part 5 — ডিজাইন কনসিস্টেন্সি (UI & Design System)

- **Headline আবিষ্কার (`Q5-001`):** পুরো `resources/js/` জুড়ে **৩৮১টি ভিন্ন `<button>` className স্ট্রিং**! একাধিক ডিজাইন সিস্টেম একসাথে চলছে (`btn pri`, `btn primary`, `sn-btn sn-btn-pri`, `sn-btn sn-btn-primary`, `cca-btn`, `sn-auth-submit`)।
- **রঙের বিশৃঙ্খলা (`Q5-002`):** JS-এ **126টি unique hex** (55টি মাত্র ১ বার ব্যবহৃত), CSS-এ **462টি unique hex**, এবং **846টি inline color style prop**।
- **ফন্ট ও বাংলা টাইপোগ্রাফি (`Q0-003`):** `resources/views/app.blade.php:27`-এ শুধু `Figtree` লোড হয় — **কোনো বাংলা ওয়েবফন্ট (`Hind Siliguri` / `Noto Sans Bengali`) নেই**! Android ও Windows-এ বাংলা যুক্তাক্ষর অসমান দেখাতে পারে।
- বিস্তারিত: [DESIGN_TOKENS_FOUND.md](DESIGN_TOKENS_FOUND.md) · [COMPONENT_INVENTORY.md](COMPONENT_INVENTORY.md) · [DESIGN_SYSTEM_PROPOSAL.md](DESIGN_SYSTEM_PROPOSAL.md)

---

## Part 6 — সাধারণ দোকানদারের জন্য UX (Bangla-first, Mobile)

- **টেকনিক্যাল Jargon (`Q6-001`):** ফ্রন্টএন্ডে সাধারণ দোকানদারের না-বোঝা বহু শব্দ রয়েছে: `token` (297x), `window` (163x), `API` (137x), `webhook` (68x), `template` (60x), `SKU` (57x), `PBX` (45x), `WABA` (32x), `handoff` (28x), `intent` (26x), `shadow` (19x), `pipeline` (18x), `legacy` (17x), `SIP` (16x), `transport` (12x)।
- **ব্র্যান্ড পরিচ্ছন্নতা (`Q6-002`):** `resources/js`-এ `SkaleUp` শুধু ১০ বার আছে — সবগুলোই internal event/localStorage key (`skaleup:push-toast`, `skaleup_theme`, `skaleup_translations`), কোনো পাবলিক UI লিক নেই।
- **সিম্প্লিফিকেশন প্ল্যান:** টপ ১০টি jargon বাংলা করা, "Advanced Settings" টগলের নিচে API/Webhook/Pixel লুকানো, এবং নতুন সেলারের জন্য বাংলা ডিফল্ট সেট করা (দেখুন [QUICK_WINS.md](QUICK_WINS.md))।

---

## Part 7 — লিংক ইন্টিগ্রিটি (404 / 405 / 403 / 500) ও পুরনো লিড চেক

- **লিংক অডিট (`Q7-001` — PASS):** `resources/js/`-এর **747টি URL রেফারেন্স** এবং `RouteRegistry.php`-এর **101টি মেনু লিংক** ৬২৬টি রাউটের সাথে মিলিয়ে দেখা হয়েছে:
  - **স্থায়ী 404 লিংক:** **0টি** *(মাত্র ৩টি ডাইনামিক টেমপ্লেট স্ট্রিং ছিল: `/ads/${platform}`, `/settings/devices/${d.id}/${action}`, `/storefront/pages/${p.id}/${...}` — সবগুলোই আসল রাউট)*
  - **HTTP Method mismatch (405):** **0টি**
  - **Dead `href="#"`:** **0টি**
  - **সেলারদের জন্য "Zernio" সার্চ লিক:** নেই (`settingsSearch.js`-এ `adminOnly: true`)
- **কল সেন্টার পোলিং সমস্যা (`Q7-002` — P1):** `PhoneHost.jsx:57` → `phone.js:282,309` প্রতি **২ সেকেন্ডে** `/call-center/incoming/pending` কল করে (যে দোকানে Call Center প্যাক নেই সেখানেও!)।

---

## Part 8 — Non-Functional Quality (Performance, Polling, Reliability, SEO)

- **বড় বান্ডেল (`Q8-001`):** `app.js` **400.22 kB** (gzip 128.61 kB), `AppLayout.js` **359.10 kB** (gzip 81.82 kB — প্রতিটি লগইন পেজে লোড হয়!), `Landing.js` **238.56 kB** (gzip 54.27 kB)।
- **পোলিং লোডের হিসাব (১০০ জন একসাথে লগইন থাকা সেলারের জন্য):**
  - `phone.js:309` (2s) = **3,000 req/min** (প্যাক না থাকলেও!)
  - `Inbox.jsx:815` (3.5s) = **~1,714 req/min** (ইনবক্স খোলা থাকলে)
  - `WooConnectSection.jsx:99` (8s) = **750 req/min** (Woo পেজ খোলা থাকলে)
  - `AppLayout.jsx:471` (15s sidebar-counts) = **400 req/min**
  - **মোট সম্ভাব্য চাপ:** শেয়ার্ড cPanel হোস্টিংয়ে **মিনিটে ৫,৮০০+ রিকোয়েস্ট** হতে পারে!
- **টাইমার লিক (`Q8-003`):** `resources/js/lib/phone.js`-এ ৪টি `setInterval` আছে কিন্তু মাত্র ৩টি `clearInterval`।
- **`public/.htaccess` (`Q0-002`):** রিপোতে নেই — cPanel/LiteSpeed ডিপ্লয়ে rewrite ও security headers নিশ্চিত করতে হবে।

---

## Part 9 — টেস্ট সুইট মান (Test Suite Quality)

- **PHP Tests:** 197টি ফাইল, ~10,911টি assertion call, ২টি skipped marker, ৫টি হালকা টেস্ট ফাইল (`ExampleTest`, `AutoApproveRetroactiveTest`, `OrderListStatusColumnTest`, `IpGuardTest` ≤ 2 asserts)।
- **JS Unit Tests:** 5টি ফাইল, **1 FAIL** (`orderHelpers.test.mjs:100`, `null !== 100`)।
- **PHPUnit পূর্ণ ফলাফল (LIVE RUN — `524.9s`):** **1,408 tests · 16,298 assertions · 1,402 PASSED · 4 FAILED · 1 ERROR · 1 SKIPPED · 1 DEPRECATION**
  - **FAIL 1 (`Q9-001`, P1):** `Tests\Feature\AiPhase3PipelineTest::test_per_conversation_cache_lock_prevents_concurrent_runs` (`:294` — 60.52s নিয়ে `Failed asserting that 1 is identical to 0.` — AI concurrent lock রিগ্রেশন!)
  - **FAIL 2 (`Q9-002`, P1):** `Tests\Feature\Part2DeepScanFullCycleTest::test_query_count_and_performance_audit_across_core_pages` (`:418` — `/settings`-এ **১৭৩টি DB কোয়েরি**, সীমা `< 150`!)
  - **FAIL 3 (`Q9-003`, P2):** `Tests\Feature\AdsAutoConnectTest::test_pixel_deep_link_opens_the_website_tab` (`:196` — Settings রিফ্যাক্টরের পর স্টেল টেস্ট assertion)
  - **FAIL 4 (`Q9-003`, P2):** `Tests\Feature\AdsModuleTest::test_tiktok_page_has_numbered_instructions_and_video` (`:154` — প্রত্যাশিত TikTok URL `https://ads.tiktok.com/business/en/how-it-works` অনুপস্থিত)
  - **ERROR 1 (পরিচিত Windows সীমাবদ্ধতা):** `Tests\Feature\WebPushTest::test_push_keys_command_sets_once_and_never_overwrites` (`:118` — OpenSSL `Unable to create the key`)
  - **SKIPPED 1:** `Tests\Feature\PlatformAdminNoShopTest::test_simulation_shop_opens_on_same_domain`
  - **DEPRECATION 1:** `Tests\Feature\StorefrontBuilderWiringTest::addressed()` (`$sub` implicitly nullable)
- **সবচেয়ে ধীর ১০টি PHPUnit টেস্ট:**
  1. `60.52s` — `AiPhase3PipelineTest::test_per_conversation_cache_lock_prevents_concurrent_runs` *(FAIL)*
  2. `14.04s` — `AiPhase4PartBReplyEngineTest::test_shadow_report_and_full_120_plus_eval_harness`
  3. `10.24s` — `ProductsCrudTest::test_update_saves_fields_but_never_stock_or_client_totals`
  4. `10.18s` — `AiPhase3PipelineTest::test_backfill_dry_run_and_eval_harness_stage_metrics`
  5. `9.11s` — `E2eAdminLifecycleTest::test_admin_first_to_last_real_lifecycle`
  6. `9.10s` — `E2eSellerLifecycleTest::test_a_real_seller_from_registration_to_zero_balance_and_back`
  7. `6.21s` — `CrudMoneyCycle20261221Test::test_full_money_cycle_reconciles_across_dashboard_finance_reports_and_ads`
  8. `5.04s` — `Part2SellerFullE2eTest::test_flows_19_and_20_security_isolation_staff_permissions_and_all_seller_pages`
  9. `3.13s` — `AdminPanelCrudTest::test_overview_counts_agree_with_seller_buckets_and_admin_shop_is_out`
  10. `3.10s` — `CallCenterSellerAcceptanceTest::test_five_step_wizard_unlocks_menus_only_on_completion_and_blocks_staff_until_done`
- **গুরুত্বপূর্ণ মিসিং টেস্ট (Wave 0):** Order + Invoice + Token একসাথে, Cross-tenant isolation (Shop A বনাম Shop B), WooCommerce HMAC webhook, এবং `storeRemoteImage()` SSRF রিজেক্ট টেস্ট।

---

## Part 10 — রোডম্যাপ, Quick Wins ও মালিকের সিদ্ধান্ত

সব বিস্তারিত আলাদা ফাইলেও রাখা হয়েছে:
- নির্বাহী সারাংশ: [EXECUTIVE_SUMMARY.md](EXECUTIVE_SUMMARY.md)
- ধাপে ধাপে সমাধান রোডম্যাপ: [ROADMAP.md](ROADMAP.md)
- সবচেয়ে দ্রুত ২৫টি উন্নতি: [QUICK_WINS.md](QUICK_WINS.md)
- মালিকের সিদ্ধান্তসমূহ: [OWNER_DECISIONS.md](OWNER_DECISIONS.md)
- প্রোডাকশন Go/No-Go চেকলিস্ট: [PRODUCTION_READINESS_CHECKLIST.md](PRODUCTION_READINESS_CHECKLIST.md)
- সব ৪৩টি ফাইন্ডিংয়ের ইনডেক্স: [FINDINGS_INDEX.md](FINDINGS_INDEX.md)

---

## লাইভ সিমুলেশন ব্রাউজার ও HTTP হেডার অডিট (`https://simulation.scalenowbd.com`)

> **যাচাই করা হয়েছে:** Public (4 পেজ), Seller (40+ রাউট), Mobile `390x844` (7 পেজ), Platform Admin (10 রাউট), View-as-Seller মোড এবং HTTP `HEAD` সিকিউরিটি হেডার।

### ১. লাইভ নিশ্চিতকৃত ভালো দিক (সবুজ)
- **পাবলিক পেজ (`/`, `/pricing`, `/privacy-policy`, `/admin/login`):** সব `200 OK`, `0` কনসোল এরর, `0` ভাঙা ছবি, `0px` ডেস্কটপ ও মোবাইল ওভারফ্লো, সর্বত্র ব্র্যান্ড নাম **Scalenow Bd** (`0` `SkaleUp`)।
- **সেলার `Zernio` আইসোলেশন:** সেলার পেজ ও সেটিংস সার্চে `Zernio` **০ বার** এসেছে।
- **`/admin/settings/zernio/status`:** লাইভে **`200 OK`** (আগের 404 ফিক্স হয়েছে; ২টি অ্যাকাউন্ট `connected` ও `0` errors)।
- **WhatsApp Message Templates প্যানেল:** সেলার Settings → Messaging-এ **দৃশ্যমান** (`hello_world` ও `order_update`, দুটোই `APPROVED`)।
- **মোবাইল Horizontal Scroll:** পরীক্ষিত ৭টি মোবাইল পেজেই **`0px` overflow**।

### ২. লাইভ ধরা পড়া আসল বাগ ও UI/UX ত্রুটি
1. **`Q7-002` (P1 — লাইভ 403 পোলিং লুপ):** প্রতি সেলার পেজে `GET /call-center/incoming/pending` (১০ সেকেন্ডে ৭ বার!) ও `GET /call-center/phone-config` (৪ বার) **`403 Forbidden`** দেয় — কনসোলে প্রতি ১০ সেকেন্ডে ৬–১২টি এরর জমে! এছাড়া ডেমো শপ সেলারের জন্য `/call-center/dashboard` ও `/call-center/setup` দুটোই **403** দিয়েছে (403 পেজে `/favicon.ico` 404)।
2. **`Q7-003` (P1 — লাইভ View-as বাগ):** `/admin/sellers` থেকে `View shop` (`POST /admin/sellers/1/view` → `302 /dashboard`) View-as চালু করতে **ব্যর্থ** হয়! Simulation Toolbar দিয়ে View-as চালু করলে ব্যানার আসে ঠিকই, কিন্তু `/dashboard` ও সাইডবার `"Create Storefront"`-এ আটকে যায় (যদিও Settings-এ `6 of 6 done / 100% Configured`)।
3. **`Q5-003` (P1 — মোবাইল UI ওভারল্যাপ):** `390x844` মোবাইলে `/storefront/wizard` iframe (`scalenow-bd-storefront-v2.html`)-এ `৩ Theme` ধাপ পাশের টেক্সটের ওপর উঠে যায় এবং ক্যাটাগরি কার্ড `Mobile` প্রিভিউয়ের সাথে ধাক্কা খায়।
4. **`Q5-004` (P2 — মোবাইল চার্ট ক্লিপ):** `/dashboard`-এ মোবাইলে চার্টের তারিখ (`Nov 25`–`Dec 23`) `11px` বক্সে কেটে যায়।
5. **`Q6-003` (P2 — Settings সার্চ ও ডুপ্লিকেট কার্ড):** সেটিংসে `"টাকা"` সার্চ করলে **০ ফলাফল** আসে; Messaging ট্যাবে একই Facebook Page (`Scalenow Bd Test`)-এর ২টি আলাদা কার্ড দেখায়।
6. **`Q4-005` (P1 — লাইভ HTTP Security Headers):** `HEAD https://simulation.scalenowbd.com/`-এ `CSP`, `HSTS`, `X-Frame-Options`, `Referrer-Policy`, `X-Content-Type-Options` কোনোটিই নেই (শুধু `X-Robots-Tag: noindex, nofollow` ও `XSRF-TOKEN`)।
7. **`Q8-005` (P2 — লাইভ অ্যাসেট লোড ও `<title>`):** `/` ও `/pricing`-এ ~৩৩৩–৩৪০টি অ্যাসেট রিকোয়েস্ট হয়; `/inventory/*`, `/messages/*`, `/delivery/*`-এ পেজের নিজস্ব `<title>` নেই।

---

## যা যাচাই করা যায়নি ("Not verified")
1. **লোকাল MySQL `EXPLAIN` ও `php artisan schedule:list`:** লোকাল MySQL (`127.0.0.1:3306`) বন্ধ থাকায় `EXPLAIN` কোয়েরি ও live `cache_locks` স্ট্যাটাস দেখা যায়নি।
2. **PCOV/Xdebug কোড কভারেজ:** PHP এক্সটেনশন না থাকায় লাইন-বাই-লাইন কভারেজ মাপা যায়নি (ফাইল-ম্যাপিং অনুমান ব্যবহার করা হয়েছে)।
3. **সিমুলেশন ফর্ম সাবমিট (CRUD write) ও Lighthouse / axe-core স্কোর:** পড়া-ভিত্তিক (Read-Only) ক্রল করা হয়েছে; `[AI-TEST]` ডেটা তৈরি/ডিলিট ও ফর্ম সাবমিট করা হয়নি।
4. **লাইভ ডাটাবেজের ডেটা:** ডুপ্লিকেট Pathao রো বা ডুপ্লিকেট কনভারসেশন লাইভ MySQL টেবিলে সরাসরি দেখা হয়নি।
