# Scalenow Bd — পরিচিত খোলা সমস্যা ও যাচাই তালিকা (`KNOWN_OPEN_ISSUES.md`)

**তারিখ:** ২০২৬-১২-২৬ | **উৎস:** গিট হিস্ট্রি (`e8aa20b`: `docs/finance/FORENSIC_AUDIT.md`, `docs/quality/FINDINGS_INDEX.md`, `docs/DEPLOY_CHECKLIST.md`), বর্তমান কোডবেস (`cea0e97`), এবং লাইভ `composer audit` / `npm audit`।

---

## ১. এখনো খোলা P0 ও P1 সমস্যা (এই E2E ও প্রি-লঞ্চে সরাসরি যাচাই/সমাধানযোগ্য)

| আইডি | গুরুত্ব | বিষয় | বর্তমান কোডের অবস্থা | E2E-তে যেভাবে যাচাই হবে |
|---|---|---|---|---|
| **OPEN-01** | **P0 (মালিকের নতুন নিয়ম)** | **প্রোডাকশনে Admin `View-as-Seller` ব্লক হয়ে যাওয়া** | `app/Support/ShopContext.php:63-67`-এ `crossPanelAllowed()` `SIMULATION_MODE=true` ছাড়া `false` রিটার্ন করে, ফলে প্রোডাকশনে (`SIMULATION_MODE=false`) অ্যাডমিনের `View-as-Seller` `403` হয়ে যায়। অথচ মালিক জানিয়েছেন প্রোডাকশনে অ্যাডমিনের জন্য `View-as-Seller` **অবশ্যই চালু রাখতে হবে** (সেলারের অ্যাডমিন অ্যাক্সেস `403` ও ডেমো লগইন `404` অক্ষুণ্ণ রেখে)। | **মালিকের `"ফিক্স করো"` অনুমোদন প্রয়োজন (নিয়ম ১.৬ — auth/tenancy)।** ফিক্সের পর PHPUnit ও ফেজ ৪-এ `SIMULATION_MODE=false` অবস্থায় Admin View-as `200` এবং Seller -> `/admin` `403` যাচাই হবে। |
| **OPEN-02** | **P1** | **Call Center `PhoneHost.jsx` অবিরাম `403` পোলিং লুপ (`Q7-002`)** | `resources/js/Layouts/AppLayout.jsx:1085` কল সেন্টার ছাড়া সেলারদের জন্যও `<PhoneHost />` মাউন্ট করে; `resources/js/lib/phone.js:294-319` প্রতি ২ সেকেন্ডে `GET /call-center/incoming/pending` ও প্রতি ৩০ সেকেন্ডে `GET /call-center/phone-config` কল করে `403` কনসোল/নেটওয়ার্ক এরর ছড়ায়। | নিয়ম ২ অনুযায়ী অপ্রত্যাশিত `403` কনসোল/নেটওয়ার্ক এরর সব E2E কেস ফেল করাবে। পাইলটে Call Center বাদ থাকায় `<PhoneHost />`-কে `callcenter` অনুমতি/প্যাকের ওপর গেট করতে হবে (P1 বাগ — ধাপ ২ বা ফেজ ১-এর আগে ফিক্স অনুমোদিত)। |
| **OPEN-03** | **P1** | **লগইন পেজে ডেমো বাটন ও `dev-login` রুট** | `resources/js/Pages/Auth/Login.jsx:142-147`-এ `"Login as Admin"` ও `"Login as Seller"` বাটন আছে; `routes/web.php:43-87`-এ `/dev-login/{role}` সিমুলেশনে খোলা আছে। | ধাপ ২-এ বাটন সরানো ও `dev-login` সিমুলেশন/প্রোডাকশনে `404` করা হবে এবং আগে-পরে স্ক্রিনশট ও টেস্টে যাচাই হবে। |
| **OPEN-04** | **P1** | **নিরাপদ Admin তৈরির Artisan কমান্ড নেই** | `app/Console/Commands/`-এ কোনো `platform:create-admin` কমান্ড নেই। | ধাপ ১.৩-এ তৈরি করে PHPUnit ও লোকাল `migrate:fresh` রিহার্সালে যাচাই হবে। |
| **OPEN-05** | **P1** | **Composer সিকিউরিটি অ্যাডভাইজরি (৩১টি: ৮ HIGH, ১৬ MEDIUM, ৬ LOW)** | লাইভ `composer audit` রিপোর্টে `symfony/*` (২৩টি — Symfony v8 আপগ্রেড স্থগিত), `web-token/jwt-library` (৩টি, ২ HIGH — WebPush), `nesbot/carbon` (২টি), `vlucas/phpdotenv` (২টি)। **`npm audit --omit=dev` = ০ ভলনারেবিলিটি।** | ফেজ ৬ `GO_NO_GO.md`-এ ঝুঁকি ও পাইলট লঞ্চের পর আপগ্রেড রোডম্যাপ হিসেবে নথিভুক্ত হবে। |
| **OPEN-06** | **P2** | **P&L ক্যাটাগরি ফিল্টারে মাইনর অমিল (`FinanceReportingService`)** | `app/Services/FinanceReportingService.php:70-89` ক্যাটাগরি লুপে ইংরেজি `'courier'` (যদি `system_key` null হয়) বা `'return_loss'`/`'return ক্ষতি'` বাদ দেয় না, যেখানে `FinanceService::figures()` (`:547-557`) বাদ দেয়। | ফেজ ৩ঘ-এ ম্যানুয়াল Return ক্ষতি এন্ট্রি দিয়ে Finance Dashboard বনাম `/reports` P&L তুলনা করে যাচাই হবে। |
| **OPEN-07** | **P2** | **অসমাপ্ত/স্থগিত মডিউল যা পাইলটে বন্ধ/লুকানো থাকবে** | ১) **Call Center** (পাইলটে বাদ) ২) **Payment Gateway** (সেলার UI ইতিমধ্যেই হাইড, কমিট `e8aa20b`) ৩) **Help & Support** (`/module/support` এখনো প্লেসহোল্ডার) ৪) **TikTok** (ভেরিফিকেশন বাকি) ৫) **Order List ডিজাইন Note 17**। | ফেজ ৩ঙ ও ফেজ ৬-এ পাইলট লঞ্চের মডিউল-ভিত্তিক সুপারিশে স্পষ্টভাবে উল্লেখ থাকবে। |
| **OPEN-08** | **P2** | **অন্যান্য কোড-হাইজিন আইটেম (`FINDINGS_INDEX.md`)** | `public/favicon.ico` না থাকায় 403 পেজে 404; ৩৮টি মডেলে গ্লোবাল টেন্যান্ট স্কোপের বদলে কন্ট্রোলার স্কোপ; `SmsWebhookController::amarsms()`-এ সিক্রেট না থাকলে HMAC ঐচ্ছিক; `app.blade.php`-এ `Hind Siliguri` ফন্ট নেই; স্টোরেড-অনলি কিছু Admin ডায়নামিক সেটিংস। | ফেজ ৪-এ সরাসরি IDOR, হেডার, এনক্রিপশন ও কনসোল চেক দিয়ে প্রতিটি রুটের বাস্তব সুরক্ষা যাচাই হবে। |

---

## ২. পূর্বে রিপোর্ট হওয়া P0 ফিন্যান্স ও সিকিউরিটি ইস্যু — কোডে ফিক্সড, তবে E2E-তে পুনরায় প্রমাণিত হবে

| বিষয় | কোডবেস স্ট্যাটাস (`cea0e97`) | E2E-তে যাচাই পদ্ধতি |
|---|---|---|
| ভয়েডের পর অ্যাকাউন্ট ব্যালেন্স ও Cash Flow রানিং ব্যালেন্স | ফিক্সড (`FinanceAccount::balanceExact()`, `FinanceController::cashflow()`) | ফেজ ৩ঘ: লেজারের মাঝখানে এন্ট্রি ভয়েড করে Oracle-এর সাথে মিলানো। |
| Same-account Deposit/Withdrawal ফ্রি-মানি বাগ | ফিক্সড (`FinanceService::transfer()` দুই ভিন্ন অ্যাক্টিভ অ্যাকাউন্ট বাধ্যতামূলক) | ফেজ ৩ঘ: একই অ্যাকাউন্টে ট্রান্সফার চেষ্টা -> ব্লক যাচাই। |
| POS পেমেন্ট অ্যাকাউন্ট, স্প্লিট পেমেন্ট, বাকি আদায় ও রিটার্ন | ফিক্সড (`PosService`, `FinanceService::postPosPayment()`) | ফেজ ৩ক ও ৩ঘ: Cash/bKash/Bank/Split/Credit/Due/Return সব কেস Oracle-এর সাথে মিলানো। |
| কুরিয়ার ডাবল পোস্টিং ও চার্জ স্ন্যাপশট | ফিক্সড (`SettlementService::matchUpload()` ও `order_finance_snapshots`) | ফেজ ৩গ ও ৩ঘ: একই ইনভয়েস/পার্সেল দুবার আপলোড করে ডাবল পোস্টিং হচ্ছে কি না দেখা। |
| সাপ্লায়ার ক্রেডিটে পারচেজ ডাবল পেমেন্ট | ফিক্সড (`PurchaseController::store()` একই ট্রানজ্যাকশনে ক্রেডিট কেটে অবশিষ্ট বাকি হিসাব) | ফেজ ৩খ ও ৩ঘ: সাপ্লায়ার ক্রেডিট রেখে পারচেজ বিল ও পেমেন্ট করে Oracle মিলানো। |
| ভ্যারিয়েন্ট ও কম্বো ইনভেন্টরি ভ্যালুয়েশন ও COGS | ফিক্সড (`InventoryValuationService`, `FinanceService::itemUnitCost()`) | ফেজ ৩খ ও ৩ঘ: ভ্যারিয়েন্ট ও কম্বো পণ্যের ভ্যালুয়েশন ও ডেলিভার্ড COGS Oracle মিলানো। |
| চুপচাপ ফাইন্যান্স সিঙ্ক ত্রুটি | ফিক্সড (`finance_sync_failures` + `finance:retry-sync`) | ফেজ ৩ঘ: সিঙ্ক ফেলিওর টেবিল খালি (`0` আনরিজলভড) যাচাই। |
| অর্ডার Restore, ডিরেক্ট Delivered ও Edit-এর ফাইন্যান্স প্রভাব | ফিক্সড (`SettingsController::restoreDeletion`, `OrderService::create`, `OrderController::update`) | ফেজ ৩ক ও ৩ঘ: ডিলিট->রিস্টোর ও এডিট করে ফাইন্যান্স ব্যালেন্স মিলানো। |
| SSRF সুরক্ষা (রিমোট ইমেজ ইমপোর্ট) | ফিক্সড (`InventoryController::isSafeRemoteImageUrl()` ও `SafeHttp::validateShape()`) | ফেজ ৩খ: শুধু নিরীহ পাবলিক ছবি দিয়ে কার্যকরিতা যাচাই + কোড-অডিট রিপোর্ট (অভ্যন্তরীণ IP-তে অ্যাটাক নয়)। |
| ওয়েবহুক Throttle ও Security Headers | ফিক্সড (`routes/web.php` সব ওয়েবহুকে `throttle:`, `SecurityHeaders` গ্লোবাল) | ফেজ ৪: `HEAD` রিকোয়েস্টে সব সিকিউরিটি হেডার ও কুকি ফ্ল্যাগ যাচাই। |
