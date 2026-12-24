# Scalenow Bd — Findings Index (সব আবিষ্কারের তালিকা)

| ID | শিরোনাম | ধরন | গুরুত্ব | নিশ্চিততা | সময় (Effort) | ঝুঁকি (Risk) | স্ট্যাটাস |
|---|---|---|---|---|---|---|---|
| Q0-001 | JS unit test ফেইল: `orderHelpers.test.mjs:100` (`null !== 100`) | test-gap | P2 | VERIFIED | S | LOW | FIXED (`03d3f74`) |
| Q0-002 | `public/.htaccess` রিপোতে নেই (cPanel/Apache ডিপ্লয়মেন্ট ঝুঁকি) | maintainability | P2 | VERIFIED | S | LOW | Open |
| Q0-003 | `app.blade.php:27`-এ বাংলা ওয়েবফন্ট নেই (শুধু Figtree) | accessibility | P1 | VERIFIED | S | LOW | Open |
| Q0-004 | `Settings/Index.jsx` (3,834 লাইন) ও `SettingsController.php` (2,440 লাইন) অতিরিক্ত বড় | maintainability | P2 | VERIFIED | L | MEDIUM | Open |
| Q1-001 | ১১৭টি PHP এবং ২৫১টি JS/JSX ডুপ্লিকেট কোড ক্লোন (৮+ লাইন) | duplicate | P2 | VERIFIED | M | LOW | Open |
| Q1-002 | ৫টি Storefront partial-এ `xsrf()` + `call()` হুবহু কপি-পেস্ট | duplicate | P2 | VERIFIED | S | LOW | Open |
| Q1-003 | `Settings/Index.jsx:199-231` (`SELLER_CATALOG`/`PLATFORM_CATALOG`) ডুপ্লিকেট ও পুরনো লেবেল | duplicate | P2 | VERIFIED | S | LOW | Open |
| Q1-004 | ৭টি অব্যবহৃত Breeze Component (`Checkbox`, `PrimaryButton`, ইত্যাদি) | maintainability | P3 | VERIFIED | S | LOW | Open |
| Q1-005 | Marketing কুপন কোড (`FEST10`, `RETURN50`) ৫ জায়গায় হার্ডকোডেড | duplicate | P2 | VERIFIED | M | MEDIUM | Open |
| Q1-006 | `task` ও `support` মেনু এখনো `Module/Placeholder.jsx` | UX | P2 | VERIFIED | M | LOW | Open |
| Q2-001 | লিগ্যাসি `RuleBrainService.php` (6,379 লাইন) ও নতুন AI পাইপলাইন একসাথে চালু | maintainability | P1 | VERIFIED | L | HIGH | Open |
| Q2-002 | ১৪১ মডেলের মধ্যে ৩৮টি `business_id` মডেলে কোনো Global Tenant Scope নেই | security | P1 | VERIFIED | L | HIGH | Open |
| Q2-003 | `app/Policies/` সম্পূর্ণ ফাঁকা (০টি Laravel Policy) | maintainability | P2 | VERIFIED | L | HIGH | Open |
| Q2-004 | Stored-only অ্যাডমিন ফর্ম: `ai_limits`, `sms_otp`, `courier_platform`, `call_center_pricing` | inconsistency | P1 | VERIFIED | M | MEDIUM | Open |
| Q2-005 | ৫৮টি multi-line swallowed catch block (`app/`) | maintainability | P2 | VERIFIED | M | LOW | Open |
| Q2-006 | ২১টি Job-এর মধ্যে ৫টিতে `$tries` নেই, ১৬টিতে `$backoff` নেই, ১৬টিতে `failed()` নেই | performance | P1 | VERIFIED | M | MEDIUM | Open |
| Q2-007 | ৭টি Scheduled কমান্ডে `withoutOverlapping()` নেই (`ai:process-pending` প্রতি মিনিটে) | performance | P1 | VERIFIED | S | LOW | Open |
| Q2-008 | `env('GEMINI_API_KEY')` সরাসরি `PlatformDynamicSettings.php:254-255`-এ | bug | P2 | VERIFIED | S | LOW | Open |
| Q3-001 | `OrderService::nextInvoice()`-এ গ্লোবাল `business.invoice_seq` (শপ-আইসোলেশন ও রেস-কন্ডিশন ঝুঁকি) | bug | P1 | VERIFIED | S | HIGH | FIXED (`55547b6`) |
| Q3-002 | `FinanceController.php:86`-এ `!$canSee` হলেও ব্যালেন্সসহ `accountsPayload($biz)` ডাবল কল | performance | P2 | VERIFIED | S | LOW | Open |
| Q3-003 | `FinanceController.php:121-125`-এ সব Delivered অর্ডার মেমোরিতে এনে filter/sum | performance | P2 | VERIFIED | S | LOW | Open |
| Q3-004 | ৪৬টি জায়গায় কাঁচা `$e->getMessage()` সরাসরি error flash/JSON-এ পাঠানো হয় | security | P2 | VERIFIED | M | LOW | Open |
| Q3-005 | Auto Pick-এ claim lock নেই (`orders` টেবিলে `picked_by`/`picked_at` নেই) | bug | P2 | VERIFIED | M | MEDIUM | DEFERRED (`docs/quality/AUTOPICK_CLAIM_DESIGN.md`) |
| Q4-001 | `InventoryController::storeRemoteImage()` (`:940-946`)-এ **SSRF ঝুঁকি** (`SafeHttp`/`IpGuard` নেই) | security | **P0** | VERIFIED | S | LOW | Open |
| Q4-002 | **১৬টি API/Webhook রাউটে `throttle:` নেই** (৬ কুরিয়ার, ২ WooCommerce, `sms/nishchit`, ৭ storefront webhook) | security | P1 | VERIFIED | S | LOW | Open |
| Q4-003 | `composer audit`: **৮৫টি advisory (১৭ HIGH, ৫৬ MEDIUM, ১২ LOW)** (`laravel/framework`, `guzzle`, `symfony`, `pki-framework`) | security | P1 | VERIFIED | M | HIGH | Open |
| Q4-004 | `npm audit`: **১টি moderate advisory** (`axios` 1.21.1, CWE-918) | security | P2 | VERIFIED | S | LOW | Open |
| Q4-005 | **কোনো গ্লোবাল HTTP Security Headers মিডলওয়্যার নেই** (CSP, HSTS, X-Frame-Options, Referrer-Policy) | security | P1 | VERIFIED | S | LOW | Open |
| Q4-006 | **১২২/১৪১টি মডেলে `$guarded = []`** (ম্যাস-অ্যাসাইনমেন্ট ডিফেন্স শুধু কন্ট্রোলারের ওপর নির্ভরশীল) | security | P1 | VERIFIED | L | MEDIUM | Open |
| Q4-007 | `SmsWebhookController::amarsms()`-এ কোনো সিগনেচার যাচাই নেই (unauthenticated DLR) | security | P2 | VERIFIED | S | LOW | Open |
| Q4-008 | `home.blade.php:83, 134` ও `page.blade.php:121,127,133`-এ unescaped `{!! !!}` (লিগ্যাসি ব্লক) | security | P2 | SUSPECTED | S | MEDIUM | Open |
| Q4-009 | `Inventory/Products.jsx:722`-এ একমাত্র `dangerouslySetInnerHTML` (প্যাজিনেশন লেবেল) | security | P3 | VERIFIED | S | LOW | Open |
| Q4-010 | `config/session.php`-এ `encrypt=false` ও `secure=env(...)` (প্রোডাকশনে `.env` চেক আবশ্যক) | security | P2 | VERIFIED | S | LOW | Open |
| Q5-001 | **৩৮১টি ভিন্ন `<button>` className স্ট্রিং** (একাধিক ডিজাইন সিস্টেম একসাথে) | inconsistency | P1 | VERIFIED | L | MEDIUM | Open |
| Q5-002 | JS-এ **১২৬টি unique hex** (৫৫টি ১ বার ব্যবহৃত), CSS-এ **৪৬২টি**, **৮৪৬টি inline color style** | inconsistency | P2 | VERIFIED | L | LOW | Open |
| Q5-003 | **লাইভ মোবাইল (390px) UI ওভারল্যাপ:** `/storefront/wizard` iframe-এ `৩ Theme` ও কার্ডের সাথে Mobile প্রিভিউ ধাক্কা খায় | UX | P1 | VERIFIED | S | LOW | Open |
| Q5-004 | **লাইভ মোবাইল (390px) ক্লিপ:** `/dashboard` চার্টের তারিখ (`Nov 25`–`Dec 23`) `11px` বক্সে কেটে যায় | UX | P2 | VERIFIED | S | LOW | FIXED (`cf44297`) |
| Q6-001 | সেলার UI/JS-এ প্রচুর টেকনিক্যাল jargon (`token` 297x, `window` 163x, `API` 137x, `webhook` 68x, `WABA` 32x, `PBX` 45x) | content | P2 | VERIFIED | M | LOW | Open |
| Q6-002 | `resources/js`-এ ৩টি ফাইলে `SkaleUp` নাম (কোড ইভেন্ট/localStorage কী — UI লিক নয়, তবে পরিষ্কার করা ভালো) | content | P3 | VERIFIED | S | LOW | Open |
| Q6-003 | **লাইভ UX:** Settings সার্চে `"টাকা"` লিখলে **০ ফলাফল**; Messaging ট্যাবে একই Facebook Page-এর ২টি কার্ড দেখায় | UX | P2 | VERIFIED | S | LOW | Open |
| Q7-001 | **৭৪৭টি JS URL ও ১০১টি মেনু লিংকে ০টি স্থায়ী 404, ০টি 405, ০টি `href="#"`** (+ লাইভ পাবলিক/অ্যাডমিন সব `200`) | bug | P3 | VERIFIED | S | LOW | Pass |
| Q7-002 | **লাইভ 403 লুপ:** প্রতি ২ সেকেন্ডে সব সেলার পেজে `/call-center/incoming/pending` (7x/10s) ও `phone-config` **403** দেয়; `/call-center/dashboard` ও `setup` **403** | performance | **P1** | VERIFIED | S | LOW | Open |
| Q7-003 | **লাইভ View-as বাগ:** `/admin/sellers`-এর `View shop` বাটনে View-as চালু হয় না; টুলবার দিয়ে ঢুকলে `/dashboard` ও সাইডবার `Create Storefront`-এ আটকে যায় | bug | **P1** | VERIFIED | M | MEDIUM | FIXED (`b111535`) |
| Q8-001 | বড় JS বান্ডেল: `app.js` 400.22 kB, `AppLayout.js` 359.10 kB (সব পেজে লোড হয়), `Landing.js` 238.56 kB | performance | P1 | VERIFIED | M | MEDIUM | Open |
| Q8-002 | `Inbox.jsx:815` প্রতি ৩.৫ সেকেন্ডে ও `WooConnectSection.jsx:99` প্রতি ৮ সেকেন্ডে পোল করে (cPanel লোড ঝুঁকি) | performance | P1 | VERIFIED | S | LOW | Open |
| Q8-003 | `resources/js/lib/phone.js`-এ ৪টি `setInterval` বনাম ৩টি `clearInterval` (সম্ভাব্য টাইমার লিক) | bug | P2 | VERIFIED | S | LOW | Open |
| Q8-004 | `storeRemoteImage` সহ ৬টি `Http::get/post($url)` কলের মধ্যে `InventoryController:943` আনগার্ডেড | security | P1 | VERIFIED | S | LOW | Open |
| Q8-005 | **লাইভ পারফরম্যান্স/SEO:** `/` ও `/pricing`-এ ~৩৩৩–৩৪০টি অ্যাসেট রিকোয়েস্ট; `/inventory/*`, `/messages/*`, `/delivery/*`-এ পেজ-টাইটেল নেই; 403 পেজে `favicon.ico` 404 | performance | P2 | VERIFIED | S | LOW | Open |
| Q9-001 | PHPUnit FAIL: `AiPhase3PipelineTest::test_per_conversation_cache_lock_prevents_concurrent_runs` (60.52s, `1 !== 0`) | bug | P1 | VERIFIED | M | MEDIUM | FIXED (`34d0fc0`) |
| Q9-002 | PHPUnit FAIL: `Part2DeepScanFullCycleTest` — `/settings`-এ **১৭৩টি DB কোয়েরি** (সীমা `< 150`) | performance | P1 | VERIFIED | M | LOW | FIXED (`8319561`) |
| Q9-003 | PHPUnit FAIL (২টি স্টেল Ads টেস্ট): `AdsAutoConnectTest:190` ও `AdsModuleTest:154` | test-gap | P2 | VERIFIED | S | LOW | FIXED (`1e2d07f`) |
| Q6-NEW-001 | সেলার HTML রেসপন্সে Ziggy `@routes` স্ক্রিপ্ট ও `lang/*.json` ট্রান্সলেশনে `zernio` স্ট্রিং লিক (Inertia পেজ-প্রপস পরিষ্কার থাকলেও) | security / content | P2 | VERIFIED | S | LOW | Open (Step 0.5-এ ধরা পড়েছে) |

*(মোট নথিভুক্ত ফাইন্ডিং: ৫১টি — **P0: 1**, **P1: 19**, **P2: 26**, **P3: 5**; **VERIFIED: 50**, **SUSPECTED: 1**)*
