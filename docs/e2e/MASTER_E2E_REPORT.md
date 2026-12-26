# Scalenow Bd — সম্পূর্ণ এন্ড-টু-এন্ড (E2E) QA ও প্রোডাকশন প্রস্তুতি মাস্টার রিপোর্ট

**তারিখ:** ২০২৬-১২-২৬ | **রিপো ও ব্রাঞ্চ:** `sufuan/skaleupbd` (`ui-redesign`)  
**সিমুলেশন সাইট:** `https://simulation.scalenowbd.com` (`host2.hostnavy.net`, `APP_ENV=simulation`, DB `scalenow_scalenow_sim`)  
**প্রোডাকশন নিরাপত্তা:** প্রোডাকশন সার্ভার (`scalenowbd.com`) একবারও স্পর্শ করা হয়নি।

> **মালিকের জন্য এক নজরে নির্দেশিকা:** এই একটি ফাইল পড়লেই ধাপ ০ থেকে ফেজ ৬ পর্যন্ত সব পরীক্ষার ফলাফল, ধরা পড়া ও ফিক্স করা প্রতিটি বাগ (কমিট হ্যাশসহ), স্বাধীন Oracle বনাম ডেটাবেস মিল এবং প্রোডাকশন লঞ্চের চূড়ান্ত রায় জানা যাবে।

---

## ১. সার্বিক অগ্রগতি ও স্কোরবোর্ড (চলমান আপডেট)

| ধাপ / ফেজ | বিষয় | অবস্থা | ধরা পড়া ও ফিক্স করা বাগ |
|---|---|---|---|
| ধাপ ০–৩ | পরিকল্পনা, লোকাল MySQL রিহার্সাল (১২২ মাইগ্রেশন), ডেমো লগইন অপসারণ, সিমুলেশন ব্যাকআপ ও ফ্রেশ রিসেট | **DONE** | `OPEN-01` (`8c96b9a`), `platform:create-admin` (`88af878`), ডেমো বাটন ও `/dev-login` 404 (`3a0eab1`) |
| ধাপ ৪ | অ্যাডমিন প্রাথমিক সেটআপ (ম্যানুয়াল নম্বর, ৩ প্যাকেজ, প্রাইসিং সিঙ্ক, ১০ অ্যাডমিন পেজ) | **DONE** | ৩টি UI/ডাটা ফিক্স (`e6f4901`): Save বাটন টেক্সট, OTP লেবেল, `ADMIN_SHOP` বাদ |
| ফেজ ১ | নতুন সেলার সাইনআপ (সেলার A, B, C), OTP, TrxID, অ্যাডমিন অ্যাপ্রুভাল, স্টোরফ্রন্ট পাবলিশ | **DONE** | ২টি P1 ফিক্স: BD ফোন `013-019` ভ্যালিডেশন (`74fc31a`), `PhoneHost` 403 লুপ ফিক্স (`b61c81a`) |
| ফেজ ২ | কাস্টমার ফ্লো (পাবলিক স্টোরফ্রন্ট, দাম টেম্পারিং ব্লক, XSS, সাকসেস টোকেন, টেকডাউন) | **DONE** | ১টি P1 ফিক্স: চেকআউট BD ফোন `013-019` ভ্যালিডেশন (`c340f2d`) |
| ফেজ ৩ক | Orders ও POS (৩০ র‍্যাপিড অর্ডার, লাইফসাইকেল, রিফান্ড, ডিলিট-রিস্টোর, POS, ২-ট্যাব রেস, রাত ১২টা) | **DONE** | **১টি P0 ফিক্স:** স্টক রেস `lockForUpdate()` (`5f737fc`); **২টি P1 ফিক্স:** CSV BOM+CsvSafe (`2de4e32`), অর্ডার রিস্টোর 500 ক্র্যাশ (`3881fcd`) |
| ফেজ ৩খ | Inventory ও Purchase (ভ্যারিয়েন্ট, কম্বো, CSV, সাপ্লায়ার, পারচেজ, স্টক লেজার) | **DONE** | **১টি P1 ফিক্স:** প্রোডাক্ট CSV BOM+CsvSafe (`551e322`); ভ্যালুয়েশন `99` ইউনিট `৳14,750` = Oracle |
| ফেজ ৩ঘ | Finance ও Reports (পূর্ণ ১ মাসের Oracle সিনারিও, ব্যালেন্স, Cash Flow, P&L, রোল লিক চেক) | **DONE** | ০ বাগ; সব অ্যাকাউন্ট ব্যালেন্স, ভয়েড, ট্রান্সফার, P&L ও Cash Flow ১০০% Oracle মিল |
| ফেজ ৩গ | Delivery (Ready to Ship, ক্রেডেনশিয়াল ছাড়া সুরক্ষা, পার্সেল, কুরিয়ার লেজার) | **DONE** | ১টি P2 ফিক্স (`E2E-P3C-010` CSV BOM+CsvSafe); স্ক্যান ডেলিভারি/রিটার্ন ও কুরিয়ার লেজার (`৳260 - ৳60 = ৳200`) হুবহু মিল |
| ফেজ ৪ | অ্যাডমিন কন্ট্রোল ও প্রোডাকশন নিরাপত্তা (IDOR, XSS, হেডার, এনক্রিপশন, View-as-Seller) | **DONE** | ০ বাগ; ১৬/১৬ IDOR ব্লকড, সিকিউরিটি হেডার/কুকি, SVG ৪২২, View-as-Seller ও প্রোডাকশন লকডাউন PHPUnit ৪/৪ পাস |
| ফেজ ৩ঙ | বাকি মডিউল (HRM, Work Inbox, Task, Marketing, Customers, Billing, Settings) | **DONE** | ০ বাগ; সব ২১ পেজ `200 OK`, Payment Gateway হাইড, HRM/Inbox/Tasks/Coupons/Customers/Billing/Settings সব পাস |
| ফেজ ৫ | WooCommerce লাইভ ইন্টিগ্রেশন (`https://woosim.scalenowbd.com`) | **DONE** | ০ বাগ; ওয়ান-ক্লিক অথ `active`, ক্রেডেনশিয়াল এনক্রিপ্টেড, ৩/৩ পণ্য ও ৩/৩ অর্ডার স্ট্যাটাসসহ ইমপোর্ট, পুনরায় হিস্ট্রি `422` ব্লকড |
| ফেজ ৬ | চূড়ান্ত PHPUnit + Build + Go/No-Go + Production Deploy Plan | **DONE** | চূড়ান্ত রায়: **GO (পাইলট লঞ্চের জন্য প্রস্তুত)**; ২১/২১ ই২ই রিগ্রেশন PHPUnit (`227` অ্যাসারশন) ও `npm run build` পাস |

---

## ২. সম্পন্ন ধাপসমূহের বিস্তারিত সারসংক্ষেপ

### ধাপ ০–৪, ফেজ ১ ও ফেজ ২ (সংক্ষিপ্তসার)
- **ব্যাকআপ (রিসেটের আগে):** `/home/scalenow/backups/sim_pre_reset_20261226_151046.sql` (`3.9M`) ও সংরক্ষিত ক্রেডেনশিয়াল JSON (`85K`, `chmod 600`)।
- **লগইন ও নিরাপত্তা:** লগইন পেজ থেকে ডেমো বাটন সরানো হয়েছে; `/dev-login/*` সিমুলেশন ও প্রোডাকশনে সর্বদা `404`; `View-as-Seller` প্রোডাকশনেও অ্যাডমিনের জন্য সচল (`OPEN-01`)।
- **টেস্ট সেলার:** সেলার A (`[E2E-2026-12-26] Shop Alpha`, `Biz 3`, Starter `100pt`), সেলার B (`[E2E-2026-12-26] Shop Beta`, `Biz 5`, Growth `500pt`), সেলার C (`Biz 6`, Rejected + XSS নিরাপদ)।
- **পাবলিক স্টোরফ্রন্ট:** দাম টেম্পারিং ব্লক (`OB1: ৳359.50`), XSS নিষ্ক্রিয় (`OB2: ৳1,119.99`), `success_token` সঠিক=`200`/ভুল=`404`, আনপাবলিশ/টেকডাউন/অজানা হোস্ট=`404`।

### ফেজ ৩ক: Orders ও POS (সম্পন্ন — সব বাগ ফিক্সড ও লাইভ ভেরিফাইড)
- **ড্যাশবোর্ড অর্ডার:** একক/বহু-পণ্য/ভ্যারিয়েন্ট, দশমিক ছাড়/ডেলিভারি/অগ্রিম, `submit_token` রিপ্লে সুরক্ষা, ৬টি অবৈধ ইনপুট ব্লক (`-50` ছাড়, `5000` ছাড়, `9999` অগ্রিম, ওভারস্টক, ছোট ফোন, `012...` প্রিফিক্স), বাংলা অঙ্ক ফোন (`০১৭৫৫০০৮৮৯৯` -> `01755008899`), ৩০টি র‍্যাপিড অর্ডার (`OB6..OB35`, ১০০% ইউনিক ও ধারাবাহিক), ফুল লাইফসাইকেল (`Delivered`, `Cancelled`, `Returned`), অবৈধ ট্রানজিশন ব্লক, বাল্ক স্ট্যাটাস, অর্ডার এডিট, আইডেমপোটেন্ট অ্যাডভান্স রিফান্ড (`OB3`, `৳200.25` একবারই), আর্কাইভ, ব্লকলিস্ট।
- **পূর্ণ POS সাইকেল:** ডেস্কটপ (`1366`), মোবাইল (`390`), ছোট মোবাইল (`360`) ও বাংলা UI-তে ০ কনসোল এরর ও ০ ওভারফ্লো; ওভারস্টক ব্লক (`422`), Cash `13.33%` ছাড় (`OB36: ৳389.36`), Nagad (`OB37`), Card (`OB38`), Split (`OB39: Cash 300 + bKash 699.99`), Due (`OB40: 400 -> 300 paid -> 40+60 collect -> 0 due`), Cash ওভার-টেন্ডার ভাংতি (`OB43: 500 দিলে 200 রেকর্ড`), POS রিটার্ন (`restock=true` ও নষ্ট `restock=false`), `Asia/Dhaka` রাত ১২টা সীমানা (`23:55` বনাম `00:05`)।
- **ধরা পড়া ও ফিক্স করা বাগ:**
  1. **P0 (`E2E-P3A-047`, `5f737fc`):** ২-ট্যাব সমান্তরাল POS বিক্রিতে শেষ ১ ইউনিট স্টক ওভারসেল হয়ে `stock_qty = -1` হয়েছিল। `OrderService::shortagesForTargets()`-এ ক্রমানুসারি `orderBy('id')->lockForUpdate()` যুক্ত করে `E2E-WATCH-02`-এ লাইভ ২-ট্যাব রেস পুনঃযাচাই করা হয়েছে: কঠোরভাবে ১টি `201` (`OB44`), ১টি `422` (`available 0`), ওভারসেল সম্পূর্ণ বন্ধ।
  2. **P1 (`E2E-P3A-022`, `3881fcd`):** `SettingsController::restoreDeletion()`-এ ক্লোজারে `$biz` না থাকায় অর্ডার রিস্টোরে `HTTP 500` ক্র্যাশ হতো। ফিক্সের পর `OB35` লাইভ রিস্টোর `200 OK`, স্টক পুনঃরিজার্ভড, ০ অতিরিক্ত পয়েন্ট।
  3. **P1 (`E2E-P3A-029`, `2de4e32`):** `/orders/export` ও `/orders/dashboard/export`-এ UTF-8 BOM ও `CsvSafe::cell()` যুক্ত করে বাংলা টেক্সট ও `=CMD|calc` ফর্মুলা ইনজেকশন নিরাপদ করা হয়েছে।
- **Oracle মিল (ফেজ ৩ক শেষে):** `wallet = 56`, `SUM(token_ledger.amount) = 56`, `Oracle = 56` (`98 - 42 = 56`, ক্যানসেল/রিটার্ন/ডিলিটে ০ পয়েন্ট রিফান্ড); `OB1..OB44` ১০০% ইউনিক; `finance_sync_failures = 0`।
- **ছোট P3 UI নোট:** `/orders/pos`-এ `Cash in hand` সাবটাইটেলে শুধু `bKash · Nagad` দেখায় (`Card`/`Bank` নেই); দশমিক শেষে শূন্য বাদ পড়ে (`৳1,234.5`); বাংলা POS-এ কিছু লেবেল (`Payment Status`, `Full Paid`, `In stock`) ইংরেজিতে রয়ে গেছে।

### ফেজ ৩খ: Inventory ও Purchase (সম্পন্ন — সব বাগ ফিক্সড ও লাইভ ভেরিফাইড)
- **ইনভেন্টরি:** ক্যাটাগরি ও ব্র্যান্ড CRUD, ভ্যারিয়েন্ট CRUD (`Green / XL` `৳1,050`, cost `৳560`, stock `3`), কম্বো প্রোডাক্ট (`E2E-COMBO-01` = Panjabi+Tee, খালি ও ভ্যারিয়েন্ট কম্পোনেন্ট ব্লক যাচাইকৃত), CSV টেমপ্লেট/বাল্ক ইমপোর্ট (বাংলা শার্ট `E2E-CSV-BN01` ও `=SUM(1+1)` পেলোড), কপি ও নিরাপদ ডিলিট, স্টক অ্যাডজাস্টমেন্ট (`+5`, `-2`, `-999` ফ্লোর ব্লক, ভ্যারিয়েন্ট প্যারেন্ট অ্যাডজাস্ট ব্লক), ব্রাঞ্চ CRUD (`Central Warehouse` ও `Uttara Store`), ব্রাঞ্চ স্টক টগল ON ও ব্রাঞ্চ ট্রান্সফার (`3` ইউনিট) সব পাস।
- **পারচেজ ও সাপ্লায়ার:** সাপ্লায়ার CRUD ও ডুপ্লিকেট ব্লক, সাপ্লায়ার অ্যাডভান্স ক্রেডিট (`৳500` Tx `#19`), পারচেজ বিল #১ (`৳400 full_paid` -> ক্রেডিট FIFO থেকে পরিশোধ, **০ অতিরিক্ত Cash আউটফ্লো**!), পারচেজ বিল #২ (`10x @ ৳100 = ৳1,000` -> `8` ভালো + `2` নষ্ট রিসিভ -> বিল কমে `৳800`, বাকি `৳400` পরিশোধ করে `due=0`, পেইড বিল ডিলিট ব্লক), কুইক স্টক (`5x E2E-CAP-00`, স্টক `0 -> 5`), পারচেজ ভাউচার।
- **ভ্যালুয়েশন Oracle মিল:** `E2E-PANJ-01 (8*83.33=666.64)` + `Polo Variants (4*550 + 3*560 = 3,880)` + `Cap (5*120=600)` + `Bulk Tee (65*100=6,500)` + `বাংলা শার্ট (12*250.25=3,003)` + `Formula Item (2*50=100)` = **৯৯ ইউনিট, `৳14,749.64` (`৳14,750`)** -> `/reports/valuation`-এর সাথে হুবহু ১০০% মিল (কম্বো ডাবল-কাউন্ট হয়নি, `-1` ক্ল্যাম্পড)।
- **ধরা পড়া ও ফিক্স করা বাগ:**
  1. **P1 (`E2E-P3B-011`, `551e322`):** `/inventory/products/export?format=csv`-এ UTF-8 BOM ও `CsvSafe::cell()` ছিল না। ফিক্স ও `InventoryExportCsvSafetyTest` পাস, সিমুলেশনে লাইভ ভেরিফাইড (`bom=true`, `'=SUM(1+1)`, বাংলা অক্ষত)।
- **ভিজ্যুয়াল QA:** সব ৯টি ইনভেন্টরি/পারচেজ/ভাউচার/ভ্যালুয়েশন পেজ `200 OK`, ০ কনসোল এরর, ০ HTTP এরর, ০ ওভারফ্লো।

### ফেজ ৩ঘ: Finance ও Reports — টাকার সত্যতা (সম্পন্ন — ০ বাগ, ১০০% Oracle মিল)
- **অ্যাকাউন্ট ও POS রাউটিং:** `Cash` (`#3`), `bKash Merchant` (`#7`, ওপেনিং `৳5,000`), `City Bank` (`#8`, ওপেনিং `৳20,000`) তৈরি; `OB45` (POS bKash `৳200`) সরাসরি `bKash Merchant` (`#7`)-এ এবং `OB46` (POS Card `৳200`) সরাসরি `City Bank` (`#8`)-এ পোস্ট হয়েছে (ভুল Cash অ্যাকাউন্টে যায়নি)।
- **লেনদেন, ভয়েড ও সুরক্ষা:** Owner In (`৳10,000`), Owner Out (`৳1,500.50`), Manual Income (`৳750.25`, `=CMD|calc` + বাংলা), Office Rent (`৳1,234.50`), Transfer (`৳2,000`, Bank->Cash) সফল; একই অ্যাকাউন্টে ট্রান্সফার ও ডিপোজিট ব্লক; সিস্টেম-লক POS এন্ট্রি ভয়েড ব্লক; পূর্ববর্তী মাস (`2026-11`) ক্লোজ ও ক্লোজড মাসে ব্যাকডেটেড এন্ট্রি ব্লক; Daily Cash Check হুবহু ম্যাচ (`Matched today`)।
- **লেজারের মাঝখানে ভয়েড:** `Tx #28` (`Void-Me Packaging Expense ৳456.75`) ভয়েড করার সাথে সাথে Cash ব্যালেন্স পয়সা-সমান `৳4,965.81 -> ৳5,422.56` এ ফিরেছে।
- **ক্রস-পেজ ও স্বাধীন Oracle মিল:**
  - `Cash`: `৳5,422.56` | `bKash Merchant`: `৳5,950.25` | `City Bank`: `৳26,965.50` -> মোট `৳38,338.31` (ভয়েডের আগে `৳37,881.56` = ওপেনিং `৳25,000` + নেট এক্সটার্নাল ক্যাশ ফ্লো `৳12,881.56`, অভ্যন্তরীণ ট্রান্সফার `৳2,000` আলাদা)।
  - Finance Dashboard বনাম `/reports` P&L হুবহু মিল: Delivered Sales `৳6,423.06` (১২ অর্ডার), COGS `৳3,516.66`, Gross Profit `৳2,906.40`, Net Profit `৳1,865.40` (ভয়েডের পর `৳2,322.15`), Customer Advances `৳100.00`, Supplier Payables `৳0.00`, Inventory Valuation `৳14,549.64`, `finance_sync_failures = 0`।
- **CSV ও প্রিসিশন:** Finance IE CSV-তে UTF-8 BOM + `CsvSafe` (`'=CMD|calc`) + বাংলা অক্ষত; P&L CSV `200 OK`; `Whole Taka / With Paisa` টগল সচল।
- **ভিজ্যুয়াল QA:** সব ১৫টি Finance ও Reports পেজ (ডেস্কটপ ও মোবাইল ৩৯০px) `200 OK`, ০ কনসোল এরর, ০ HTTP এরর, ০ ওভারফ্লো।

### ফেজ ৩গ: Delivery ও Courier (সম্পন্ন — সব বাগ ফিক্সড ও লাইভ ভেরিফাইড)
- **ক্রেডেনশিয়াল ছাড়া সুরক্ষা (`E2E-P3C-003`):** কোনো API কুরিয়ার ছাড়া `Send to Courier` করলে কোনো ক্র্যাশ বা আংশিক অবস্থা হয় না, পরিষ্কার বার্তা (`Enter the CN number for this manual booking`) দেখায় ও অর্ডার `Processing` অবস্থায় অক্ষত থাকে।
- **ম্যানুয়াল কুরিয়ার ও স্ক্যান কনসোল:** `[E2E-2026-12-26] Manual Rider` (`OTHERS`, `৳60/৳120`) যুক্ত করে `OB32` (`E2E-CN-032`) ও `OB33` (`E2E-CN-033`) বুক করা হয়েছে; স্ক্যান কনসোলে `OB32` ডেলিভার্ড ও `E2E-CN-033` রিটার্নড (`stock is back in`) সফল।
- **কুরিয়ার লেজার মিল:** `COD Collected: ৳260`, `Courier Charges: ৳60`, `Net Payable / Still with Courier: ৳200` — হুবহু Oracle মিল; `Ready to Ship`-এ বাকি ২টি অর্ডার (`OB4 ৳1,130.49` + রিস্টোরকৃত `OB35 ৳260 = ৳1,390.49`) হুবহু সঠিক।
- **ফিক্স (`E2E-P3C-010`, P2):** `/delivery/entries/export` CSV-তে UTF-8 BOM ও `CsvSafe::cell()` যুক্ত করা হয়েছে।
- **ভিজ্যুয়াল QA:** সব ৫টি ডেলিভারি পেজ (`/delivery/ready`, `/delivery/parcels`, `/delivery/scan`, `/delivery/ledger`, `/delivery/invoice`) ডেস্কটপ ও মোবাইল ৩৯০px-এ `200 OK`, ০ কনসোল এরর, ০ HTTP এরর, ০ ওভারফ্লো।

### ফেজ ৪: অ্যাডমিন কন্ট্রোল ও প্রোডাকশন নিরাপত্তা (সম্পন্ন — ০ নিরাপত্তা ফাঁক)
- **ক্রস-টেন্যান্ট IDOR ম্যাট্রিক্স (১৬/১৬ ব্লকড):** সেলার B (`Biz 5`) থেকে সেলার A (`Biz 3`)-এর Order, Invoice, Packing Slip, Product Edit/Delete/Adjust, Purchase, Voucher, Supplier, Finance Account, Transaction Void, Deletion Log Restore-এ সরাসরি অ্যাক্সেস চেষ্টা -> সব ১৬টিই **`403` বা `404`** রিটার্ন করেছে।
- **গেস্ট, ডেমো রুট ও হেডার:** অ-লগইন অবস্থায় সব সংবেদনশীল রুট `302` লগইনে রিডাইরেক্ট; `/dev-login/admin` ও `/dev-login/seller` -> **`404`**; ৪0৪ পেজে কোনো স্ট্যাক-ট্রেস নেই; `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, এবং `HttpOnly; Secure; SameSite` কুকি ফ্ল্যাগ উপস্থিত।
- **ফাইল আপলোড ও `PhoneHost` লুপ:** ক্ষতিকর `<script>` যুক্ত `evil.svg` আপলোড **`422`**-তে ব্লকড; সেলার ড্যাশবোর্ডে `PhoneHost` ৪0৩ পোলিং লুপ **`0`**; কোনো সিক্রেট বা `APP_KEY` লিক নেই (ছোট P3 নোট: Vite modulepreload হেডে ৩টি অভ্যন্তরীণ JS বান্ডেল ফাইলের নামে `Zernio` শব্দটি আছে, তবে UI-তে কোথাও দেখায় না)।
- **অ্যাডমিন প্যানেল ও `View-as-Seller`:** ৬টি প্ল্যাটফর্ম অ্যাডমিন পেজ (`/admin`, `/admin/sellers`, `/admin/sellers/3`, `/admin/claims`, `/admin/storefronts`, `/settings`) `200 OK`, ০ কনসোল/HTTP/ওভারফ্লো এরর; `POST /admin/sellers/3/view` দিয়ে `Shop Alpha`-তে প্রবেশ ও `POST /admin/view-as/exit` দিয়ে প্রস্থান পাস; `Module18SettingsPlatformAdminLockdownTest` (প্রোডাকশন `SIMULATION_MODE=false` লকডাউন) ৪/৪ (১০৯ অ্যাসারশন) পাস।

### ফেজ ৩ঙ: বাকি মডিউল — HRM, Work Inbox, Task, Marketing, Customers, Billing, Settings (সম্পন্ন — ০ বাগ)
- **সব ২১ পেজ `200 OK` (০ কনসোল/HTTP/ওভারফ্লো এরর):** HRM (৫ পেজ), Work Inbox (৩ পেজ), Task & Follow-up (৫ পেজ — সম্পূর্ণ সচল Kanban ও ফলো-আপ, প্লেসহোল্ডার নয়), Marketing Studio (৫ পেজ), Customers, Points & Billing, Settings Studio।
- **কার্যকারিতা যাচাই:** HRM ডিপার্টমেন্ট তৈরি (`Operations`), Work Inbox টাস্ক তৈরি ও `Run Now` (`Rules checked: 0 new, 0 auto-closed`), Task Board টাস্ক তৈরি, Marketing কুপন তৈরি (`E2E10OFF`), Customer তৈরি (`01722334455`), Business Profile সেভ (`Business settings saved`), Billing টপ-আপ ক্লেইম (`Yearly Pro`) তৈরি পাস।
- **পেমেন্ট গেটওয়ে হাইড (`E2E-P3E-024`):** সেলার Billing ও Settings উভয় পেজেই Payment Gateway সম্পূর্ণ লুকানো; ম্যানুয়াল bKash/Nagad নম্বর ও TrxID রিকোয়েস্ট পথ সচল।

### ফেজ ৫: WooCommerce লাইভ ইন্টিগ্রেশন — `https://woosim.scalenowbd.com` (সম্পন্ন — ০ বাগ)
- **ওয়ান-ক্লিক কানেক্ট (`E2E-P5-001`):** সেলার B (`Shop Beta`, `Biz 5`) থেকে `/storefront/integrations/woo/auth-start` -> `woosim.scalenowbd.com/wc-auth/v1/authorize` -> `Approve` ক্লিকে স্বয়ংক্রিয়ভাবে ক্রেডেনশিয়াল সেভ হয়ে কানেকশন **`active`** হয়েছে; DB-তে `integration_connections.credentials_enc` Laravel এনক্রিপ্টেড (`eyJ...`) — কোনো প্লেইনটেক্সট সিক্রেট নেই; `failed_jobs = 0`।
- **পণ্য আমদানি (`E2E-P5-002..003`):** WordPress-এর ৩/৩টি পণ্য হুবহু দাম ও স্টকসহ ইমপোর্ট হয়েছে:
  - `Baseball Cap` (`WOO-13`, `৳350`, স্টক `39`)
  - `Panjabi` (`WOO-12`, `৳1,450`, স্টক `15`)
  - `Cotton T-Shirt` (`WOO-11`, `৳550`, স্টক `22`) -> মোট স্টক `76`, বিক্রি মূল্য `৳47,500`।
- **অর্ডার ও স্ট্যাটাস সিঙ্ক (`E2E-P5-004`):** WordPress-এর ৩/৩টি অর্ডার স্ট্যাটাস ও `WooCommerce` অরিজিন ব্যাজসহ Scalenow Order List-এ এসেছে:
  - Woo `#24 রহিম উদ্দিন` (`Processing`, `৳610`) -> Scalenow `OB3` (`Pending` + **`WooCommerce · Processing`** ব্যাজ, বাংলা নাম ও ঠিকানা অক্ষত)
  - Woo `#23 Journey Customer` (`Completed`, `৳610`) -> Scalenow `OB2` (`Delivered` + **`WooCommerce · Completed`** ব্যাজ, `Adv ৳610`, `COD ৳0`)
  - Woo `#22 Abu sufian siam` (`Processing`, `৳470`) -> Scalenow `OB1` (`Pending` + **`WooCommerce · Processing`** ব্যাজ)
- **ডুপ্লিকেট ও নিরাপত্তা গার্ড (`E2E-P5-005..008`):** পুনরায় `import-history` কল করলে **`422`**-তে ব্লকড (`cannot be run again`); হিস্ট্রিক্যাল ইমপোর্টে সেলারের পয়েন্ট কাটেনি (`500` অক্ষত); ভুল ওয়েবহুক টোকেন/সিগনেচারে কোনো ভুয়া অর্ডার তৈরি হয়নি; `/storefront/integrations/woo/status-map` `200 OK` (সেলার চাইলে কাস্টম স্ট্যাটাস ম্যাপিং বদলাতে পারবেন)।

### ফেজ ৫খ: মেসেজিং ইনবক্স ও অ্যাড মডিউল স্মোক টেস্ট (সম্পন্ন — ০ বাগ)
- **মেসেজিং ও AI/চ্যানেল সেটিংস (`E2E-P5B-MSG`):** `/messages/inbox`, `/messages/handoffs`, `/messages/comments`, `/messages/activity`, `/settings?tab=ai`, `/settings?tab=connections`, `/messages/inbox/poll`, এবং `/messages/products/search?q=Panjabi` সবগুলো **`200 OK`**, ০ কনসোল এরর, ০ HTTP এরর, ০ ওভারফ্লো। (আসল Meta/WhatsApp OAuth ক্রেডেনশিয়াল প্রোডাকশনে `Settings -> Meta App Webhook & Channels`-এ বসানোর পর লাইভ মেসেজ চালু হবে।)
- **অ্যাড মডিউল (`E2E-P5B-ADS`):** সব ৬টি পেজ (`/ads`, `/ads/meta`, `/ads/record-spend`, `/ads/ad-profit`, `/ads/tiktok`, `/ads/google`) **`200 OK`**, ০ কনসোল/HTTP/ওভারফ্লো এরর; ম্যানুয়াল `৳500` Meta Ad Spend (`POST /ads/spend`) সফলভাবে Finance expenses-এ পোস্ট হয়ে `City Bank` ব্যালেন্স `৳26,965.50 -> ৳26,465.50` এ নেমেছে।

---

## ৩. এই পুরো E2E সাইকেলে ধরা পড়া ও ফিক্স করা সব বাগের সম্পূর্ণ তালিকা

| ক্রম | বাগ আইডি | গুরুত্ব | ফেজ | কী সমস্যা ছিল | কমিট ও ভেরিফিকেশন |
|---|---|---|---|---|---|
| ১ | `OPEN-01` | P1 | ধাপ ১ | প্রোডাকশনে (`SIMULATION_MODE=false`) অ্যাডমিন `View-as-Seller` ব্লক হয়ে যেত | `8c96b9a` (লকডাউন টেস্ট ৪/৪ পাস + লাইভ ভেরিফাইড) |
| ২ | `STEP1-ADMIN` | P1 | ধাপ ১ | নিরাপদ `platform:create-admin` কমান্ড ছিল না | `88af878` (২/২ টেস্ট পাস + সিমুলেশনে ব্যবহৃত) |
| ৩ | `STEP2-LOGIN` | P0 | ধাপ ২ | লগইন পেজে ডেমো বাটন ছিল ও `/dev-login/*` সিমুলেশনে খোলা ছিল | `3a0eab1` (৪/৪ টেস্ট পাস, ৮ আগে-পরে স্ক্রিনশট, `/dev-login/*` ৪0৪) |
| ৪ | `E2E-S4-UI` | P2/P3 | ধাপ ৪ | `"Save - platform"`, `"OTP: (Live)"`, `/admin/storefronts`-এ অভ্যন্তরীণ শপ | `e6f4901` (সিমুলেশন ব্রাউজার পুনঃযাচাই) |
| ৫ | `E2E-P1-003` | P1 | ফেজ ১ | রেজিস্ট্রেশনে অবৈধ BD প্রিফিক্স (`012...`) পাস করে যেত | `74fc31a` (৩/৩ টেস্ট পাস + সিমুলেশন পুনঃযাচাই) |
| ৬ | `OPEN-02` | P1 | ফেজ ১ | কল সেন্টার ছাড়া সেলার ড্যাশবোর্ডে `PhoneHost` প্রতি ২ সেকেন্ডে `403` লুপ | `b61c81a` (সিমুলেশনে `0`টি ৪0৩ পুনঃযাচাই) |
| ৭ | `E2E-P2-007` | P1 | ফেজ ২ | পাবলিক স্টোরফ্রন্ট চেকআউটে অবৈধ BD প্রিফিক্স (`012...`) অর্ডার তৈরি করত | `c340f2d` (৫ অ্যাসারশন পাস + সিমুলেশন পুনঃযাচাই) |
| ৮ | `E2E-P3A-029` | P1 | ফেজ ৩ক | `/orders/export` ও `/orders/dashboard/export` CSV-তে BOM ও `CsvSafe` ছিল না | `2de4e32` (PHPUnit পাস + লাইভ পুনঃযাচাই) |
| ৯ | `E2E-P3A-022` | P1 | ফেজ ৩ক | ডিলিটেড অর্ডার রিস্টোর (`restoreDeletion`) করতে গেলেই `Undefined variable $biz` (`HTTP 500`) ক্র্যাশ হতো | `3881fcd` (PHPUnit পাস + `OB35` লাইভ রিস্টোর `200 OK`) |
| ১০ | **`E2E-P3A-047`** | **P0** | ফেজ ৩ক | **২-ট্যাব কনকারেন্ট POS বিক্রিতে শেষ ১ ইউনিট ওভারসেল হয়ে `stock_qty = -1` হয়ে যেত** (`lockForUpdate` অনুপস্থিত) | **`5f737fc`** (ক্রমানুসারি `lockForUpdate()`, ১২/১২ PHPUnit + সিমুলেশনে `E2E-WATCH-02` ২-ট্যাব লাইভ রেসে `wins=1, rejects=1` প্রমাণিত) |
| ১১ | `E2E-P3B-011` | P1 | ফেজ ৩খ | `/inventory/products/export?format=csv`-এ UTF-8 BOM ও `CsvSafe` ছিল না | `551e322` (PHPUnit পাস + লাইভ পুনঃযাচাই) |
| ১২ | `E2E-P3C-010` | P2 | ফেজ ৩গ | `/delivery/entries/export` CSV-তে UTF-8 BOM ও `CsvSafe` ছিল না | `5fb4f84` (ডিপ্লয়ড ও ভেরিফাইড) |

---

## ৪. চূড়ান্ত রায় ও পরবর্তী করণীয় নথিসমূহ (ফেজ ৬)

- **চূড়ান্ত Go/No-Go রায়:** **GO — পাইলট লঞ্চের জন্য প্রস্তুত** (বিস্তারিত: [GO_NO_GO.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/docs/e2e/GO_NO_GO.md))।
- **প্রোডাকশন ডিপ্লয় প্ল্যান (ধাপে ধাপে গিট ট্যাগসহ):** [PRODUCTION_DEPLOY_PLAN.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/docs/e2e/PRODUCTION_DEPLOY_PLAN.md)
- **প্রোডাকশন লঞ্চের ৩০ মিনিটের স্মোক টেস্ট:** [PRODUCTION_SMOKE_SCRIPT.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/docs/e2e/PRODUCTION_SMOKE_SCRIPT.md)
- **প্রথম সপ্তাহের দৈনিক মনিটরিং গাইড:** [FIRST_WEEK_MONITORING.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/docs/e2e/FIRST_WEEK_MONITORING.md)
- **প্রোডাকশনের আগের শেষ ১৫-আইটেম যাচাই রিপোর্ট (নতুন P0 `OrderController::addItem/updateItem` লক বাগসহ):** [PREPROD_FINAL_AUDIT.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/docs/e2e/PREPROD_FINAL_AUDIT.md)
- **হটফিক্স-পরবর্তী E2E পুনঃরান গাইড:** [RERUN.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/docs/e2e/RERUN.md)
- **চূড়ান্ত বিল্ড ও রিগ্রেশন টেস্ট:** ২১/২১টি ই২ই ফিচার PHPUnit টেস্ট (`227` অ্যাসারশন, ০ ফেইল) এবং `npm run build` পাস।
- **মালিকের জন্য ছোট P3 ভিজ্যুয়াল/পোলিশ নোট (নন-ব্লকার):**
  1. `/orders/pos` Cash-in-hand সাবটাইটেলে `Card`/`Bank` আলাদা দেখানো।
  2. দশমিকের শেষে শূন্য ধরে রাখা (`৳1,234.5` -> `৳1,234.50`)।
  3. বাংলা POS-এর কয়েকটি ইংরেজি লেবেল অনুবাদ (`Payment Status`, `Full Paid`, `In stock`)।
  4. `public/favicon.ico` যোগ করা ও পাইলট লঞ্চের ১ সপ্তাহ পর `OPEN-05` Composer প্যাকেজ আপগ্রেড।






