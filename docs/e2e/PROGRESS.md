# Scalenow Bd — E2E টেস্ট ও প্রোডাকশন প্রস্তুতি অগ্রগতি (PROGRESS)

ব্রাঞ্চ: `ui-redesign` | সিমুলেশন: `https://simulation.scalenowbd.com` | প্রোডাকশন: নিষিদ্ধ

| ক্রম | আইটেম | অবস্থা | নোট / কমিট |
|---|---|---|---|
| init | প্রথম সেশন সেটআপ (`E2E_PROMPT.md`, `PROGRESS.md`) | DONE | `docs/e2e/` তৈরি |
| 0.1 | `docs/e2e/FLOW_MAP.md` (সব মডিউলের প্রবাহ ও টেবিল ম্যাপ) | DONE | ধাপ ০ সম্পন্ন |
| 0.2 | `docs/e2e/RESET_PLAN.md` (Seeder, Admin কমান্ড, Demo পথ, রিসেট তালিকা) | DONE | মালিক অনুমোদন দিয়েছেন (2026-12-26) |
| 0.3 | `docs/e2e/KNOWN_OPEN_ISSUES.md` (খোলা P0/P1 তালিকা ও যাচাই পদ্ধতি) | DONE | ধাপ ০ সম্পন্ন |
| 0.4 | `docs/e2e/TEST_PLAN.md` (২৬০টি কেস, Tier 1/2/3, বিদঘুটে সংখ্যা) | DONE | ধাপ ০ সম্পন্ন + WooCommerce সাইট যুক্ত |
| 0.5 | `docs/e2e/ORACLE_DESIGN.md` ও `e2e/oracle.mjs` কাঠামো | DONE | self-test পাস |
| 1.1 | লোকাল রিহার্সাল (`migrate:fresh`, মূল seeder, admin, rollback চেক) | DONE | MySQL 8.4.3-এ ১২২ মাইগ্রেশন (১৭৩ টেবিল) ২ বার পাস, ৫ ধাপ rollback ও re-migrate পাস |
| 1.2 | Migration/Seeder ত্রুটি ফিক্স (যদি থাকে) | DONE | কোনো migration/seeder ত্রুটি পাওয়া যায়নি; OPEN-01 ফিক্স সম্পন্ন |
| 1.3 | নিরাপদ Admin তৈরির Artisan কমান্ড যাচাই/নির্মাণ | DONE | `platform:create-admin` তৈরি ও ২/২ টেস্ট পাস |
| 1.4 | পুরো PHPUnit সুইট, `npm run build` ও `docs/e2e/MIGRATE_REHEARSAL.md` | DONE | `npm run build` পাস (8.28s); PHPUnit 1495/1527 পাস (৩০টি পূর্ব-বিদ্যমান ফেইল + ২ এরর নথিভুক্ত) |
| 2.1 | লগইন পেজ থেকে ডেমো বাটন ("Admin Login", "Seller Login") সরানো | DONE | `Login.jsx` থেকে `Login as Admin` ও `Login as Seller` অপসারণ (`3a0eab1`) |
| 2.2 | ডেমো লগইন রুট (`dev-login`) ও dev ফাইল fail-closed বন্ধ করা | DONE | সিমুলেশন ও প্রোডাকশনে সর্বদা 404; শুধু `local` + `DEV_LOGIN_ENABLED=true` + `localhost`; `dev-autofill.js` অনুপস্থিত (`3a0eab1`) |
| 2.3 | লগইন ও ডেমো 404 টেস্ট + পুরো PHPUnit সুইট সবুজ | DONE | টার্গেটেড ৪২/৪২ পাস; সম্পূর্ণ PHPUnit ১,৪৯৫/১,৫২৭ (০ নতুন রিগ্রেশন); `npm run build` পাস |
| 2.4 | আগে-পরে স্ক্রিনশট (ডেস্কটপ ও মোবাইল, লাইট ও ডার্ক) | DONE | ৮টি স্ক্রিনশট `docs/e2e/screenshots/step2/`-এ সংরক্ষিত ও যাচাইকৃত |
| 3.1 | সিমুলেশন সার্ভার পরিচয় যাচাই (নিয়ম ১.১) | DONE | `host2.hostnavy.net`, `/home/scalenow/simulation`, `APP_ENV=simulation`, `scalenow_scalenow_sim` |
| 3.2 | সার্ভারের `git status`, `git stash list` ও স্থানীয় পরিবর্তন রিপোর্ট | DONE | ৩টি ফাইল নিরাপদে স্ট্যাশ (`pre-step3-reset-20261226`), ৬টি পুরোনো স্ট্যাশ অক্ষত |
| 3.3 | ওয়েব রুটের বাইরে `mysqldump` ব্যাকআপ + ক্রেডেনশিয়াল ব্যাকআপ (নিয়ম ১.২/১.৩) | DONE | `/home/scalenow/backups/sim_pre_reset_20261226_151046.sql` (3.9M) ও JSON (85K), `chmod 600` |
| 3.4 | মালিকের রিসেট অনুমোদন | DONE | মালিক ডামি ফাইল ও রিসেটের অনুমোদন দিয়েছেন |
| 3.5 | সিমুলেশন `git pull`, `migrate:fresh --force`, মূল seeder, admin, build, preflight | DONE | `e8aa20b -> ebaed25`, ১২২ মাইগ্রেশন, `SettingsSeeder`, `platform@skaleup.test`, Node 22 build (9.09s), `PREFLIGHT PASSED` |
| 3.6 | ডামি storage ফাইল তালিকা ও অনুমোদন সাপেক্ষে পরিষ্কার | DONE | অনুমোদিত ৪টি ফাইল (২টি `.mp4` ও ২টি অ্যাভাটার) অপসারণ |
| 3.7 | সিমুলেশন স্মোক টেস্ট ও লগ চেক | DONE | `/`, `/admin/login`, `/register`, `/pricing` সব `200`; `/dev-login/*` `404`; ০ নতুন লগ এরর |
| 3.8 | রিসেটে হারানো সংযোগ/কী-র নামের তালিকা হস্তান্তর | DONE | ধাপ ৩ রিপোর্টে শুধু নাম হস্তান্তর (মান নয়) |
| 4.0 | অ্যাডমিন প্রাথমিক সেটআপ (আসল ব্রাউজারে লগইন, ম্যানুয়াল নম্বর, প্যাকেজ, প্রাইসিং যাচাই) | DONE | ১৫/১৫ চালানো কেস PASS (`E2E-S4-013` ফেজ ১-এ), ৩টি UI/ডাটা ফিক্স (`e6f4901`), ০ কনসোল/HTTP/ওভারফ্লো এরর |
| P1 | ফেজ ১: নতুন সেলার সাইনআপ (সেলার A ও B), OTP, TrxID, অ্যাডমিন অ্যাপ্রুভাল, স্টোরফ্রন্ট পাবলিশ | DONE | ৩২/৩৫ PASS (২ NOT-TESTED: Terms checkbox ও ১০-মিনিট OTP expiry; ১ ডকুমেন্টেড নোট: `E2E-P1-008` ডুপ্লিকেট ফোন); ২টি P1 ফিক্স (`74fc31a`, `b61c81a`); `E2E-S4-013` PASS |
| P2 | ফেজ ২: কাস্টমার ফ্লো (পাবলিক স্টোরফ্রন্ট, COD, দাম বদলানো ব্লক, XSS, ট্র্যাকিং) | DONE | ২৩/২৪ PASS (১ NOT-TESTED: আলাদা `/track` নেই, টোকেন-গেটেড `/order-success` PASS); `E2E-P2-007` ফিক্স (`c340f2d`); `wallet=98 === Oracle=98` |
| P3A | ফেজ ৩ক: Orders ও POS (অর্ডার প্রবাহ, পয়েন্ট, স্টক, POS, রাত ১২টা সীমানা) | DONE | ১টি P0 (`5f737fc` স্টক রেস `lockForUpdate`) ও ২টি P1 (`2de4e32` CSV BOM+CsvSafe, `3881fcd` রিস্টোর 500) ফিক্স ও লাইভ ভেরিফাইড; `wallet=56 === ledger=56 === Oracle=56`; `OB1..OB44` ইউনিক |
| P3B | ফেজ ৩খ: Inventory ও Purchase (ভ্যারিয়েন্ট, কম্বো, CSV, সাপ্লায়ার, ক্রয়, স্টক লেজার) | DONE | ১টি P1 ফিক্স (`551e322` প্রোডাক্ট CSV BOM+CsvSafe); ভ্যালুয়েশন `99` ইউনিট `৳14,750` = Oracle; সাপ্লায়ার ক্রেডিট FIFO, আংশিক/নষ্ট রিসিভ, কুইক স্টক ও ব্রাঞ্চ ট্রান্সফার পাস |
| P3D | ফেজ ৩ঘ: Finance ও Reports (পূর্ণ ১ মাসের সিনারিও ও স্বাধীন Oracle মিলানো) | DONE | ০ P0/P1 বাগ; Cash `৳5,422.56` (ভয়েডসহ), bKash `৳5,950.25`, Bank `৳26,965.50` = Oracle ১০০%; POS bKash/Card সঠিক অ্যাকাউন্টে পোস্ট; Finance বনাম Reports P&L হুবহু মিল; ১৫ পেজ 200 OK ও ০ ওভারফ্লো |
| P3C | ফেজ ৩গ: Delivery (Ready to Ship, ক্রেডেনশিয়াল ছাড়া সুরক্ষা, COD ও রিটার্ন) | DONE | ক্রেডেনশিয়াল ছাড়া সুরক্ষা পাস; ম্যানুয়াল কুরিয়ার বুকিং (`OB32`, `OB33`); স্ক্যান ডেলিভারি ও রিটার্ন পাস; কুরিয়ার লেজার (`COD ৳260 - Charge ৳60 = Net ৳200`) হুবহু মিল; `E2E-P3C-010` CSV BOM+CsvSafe ফিক্স; ৫ পেজ 200 OK ও ০ ওভারফ্লো |
| P4 | ফেজ ৪: অ্যাডমিন কন্ট্রোল ও প্রোডাকশন নিরাপত্তা চেক (IDOR, XSS, এনক্রিপশন, 403 লুপ) | DONE | ১৬/১৬ ক্রস-টেন্যান্ট IDOR ব্লকড (`403/404`), গেস্ট ৩0২ ও `/dev-login/*` ৪0৪, সিকিউরিটি হেডার ও কুকি পাস, SVG আপলোড ৪২২ ব্লকড, ০ `PhoneHost` ৪0৩, অ্যাডমিন ৬ পেজ ও `View-as-Seller` পাস, PHPUnit `Lockdown` ৪/৪ (১০৯ অ্যাসারশন) পাস |
| P3E | ফেজ ৩ঙ: বাকি মডিউল (HRM, Work Inbox, Task, Marketing, Customers, Billing, Settings) | DONE | সব ২১টি পেজ `200 OK`, ০ কনসোল/HTTP/ওভারফ্লো এরর; Payment Gateway সেলার Billing ও Settings-এ সম্পূর্ণ হাইড; Department, Work Inbox টাস্ক + Run Now, Task Board টাস্ক, Coupon, Customer, Business Profile সেভ, Billing টপ-আপ ক্লেইম পাস |
| P5 | ফেজ ৫: WooCommerce (`https://woosim.scalenowbd.com` — ওয়ান-ক্লিক কানেক্ট, পণ্য, অর্ডার স্ট্যাটাস সিঙ্ক) | DONE | ওয়ান-ক্লিক অথ `active`, ক্রেডেনশিয়াল এনক্রিপ্টেড (`eyJ...`), ৩/৩ পণ্য (`Baseball Cap 39`, `Panjabi 15`, `Cotton T-Shirt 22`) ও ৩/৩ অর্ডার (`#22/#24 Processing -> Pending`, `#23 Completed -> Delivered`, Woo ব্যাজসহ) ইমপোর্ট, পুনরায় হিস্ট্রি ইমপোর্ট `422` ব্লকড, `failed_jobs=0` |
| P6.1 | `docs/e2e/GO_NO_GO.md` (স্কোরবোর্ড, P0/P1, প্রতি এলাকার রায়) | DONE | চূড়ান্ত রায়: **GO (শর্তসাপেক্ষ পাইলট লঞ্চের জন্য প্রস্তুত)** |
| P6.2 | `docs/e2e/PRODUCTION_DEPLOY_PLAN.md` (গিট ট্যাগসহ ধাপে ধাপে প্রোডাকশন প্ল্যান) | DONE | `v2.0.0-pilot-20261226` রিলিজ প্ল্যান প্রস্তুত (প্রোডাকশন ছোঁয়া হয়নি) |
| P6.3 | `docs/e2e/PRODUCTION_SMOKE_SCRIPT.md` (মালিকের ৩০ মিনিটের স্মোক স্ক্রিপ্ট) | DONE | প্রোডাকশন ডিপ্লয়ের পর ৩০ মিনিটের চেকলিস্ট প্রস্তুত |
| P6.4 | `docs/e2e/FIRST_WEEK_MONITORING.md` (প্রথম সপ্তাহের দৈনিক মনিটরিং) | DONE | দৈনিক ৫ মিনিটের লগ, কিউ, ফাইন্যান্স সিঙ্ক ও ওয়ালেট চেক গাইড প্রস্তুত |
| A1 | প্রি-প্রড শেষ যাচাই ১: PHPUnit, `npm run build`, JS টেস্ট, `ai:eval --validate` | DONE | PHPUnit ১,৫০৫/১,৫৩৬ (৩০ পূর্ব-বিদ্যমান ফেইল, ১ এরর), JS ৪২/৪২, `ai:eval` ৩২০/৩২০, build পাস |
| A2 | প্রি-প্রড শেষ যাচাই ২: লোকাল প্রোডাকশন-মোড রিহার্সাল (ক্যাশ, কিউ, শিডিউলার, ৪ ভূমিকা, `env()` অডিট) | DONE | ০ `env()` কল `app/` ও `routes/`-এ; সব ক্যাশ ও ৪-ভূমিকা স্মোক পাস (`trustProxies` নোটসহ) |
| A3 | প্রি-প্রড শেষ যাচাই ৩: SSRF, ১৬ ওয়েবহুক throttle, Security Headers, `dev-login`/`dev-autofill.js` | DONE | ৪/৪ ঠিক আছে (কোড ও প্রোডাকশন রিহার্সালে প্রমাণিত) |
| A4 | প্রি-প্রড শেষ যাচাই ৪: শেষ ইউনিটের রেস পরীক্ষা (সিমুলেশনে ২ সেশন) ও `shortagesForTargets` অডিট | DONE | ড্যাশবোর্ড/অ্যাপ্রুভ/Woo পাস; **নতুন P0 (`addItem`/`updateItem` ট্রানজ্যাকশন লক অনুপস্থিত)** ও P1 স্টোরফ্রন্ট রেস রিপোর্টেড |
| A5 | প্রি-প্রড শেষ যাচাই ৫: `composer audit` ও `npm audit` | DONE | `npm` ০ vulnerability; `composer` ৩৯ advisory (০ CRITICAL, ১০ HIGH — `CVE-2026-149603` FileBag অগ্রাধিকার) |
| A6 | প্রি-প্রড শেষ যাচাই ৬: ফাইন্যান্সের ৭টি অপরীক্ষিত পথ (সিমুলেশনে + Oracle) | DONE | ৪ ঠিক আছে, ১ P2 খোলা (ম্যানুয়াল নষ্ট স্টক P&L), ২ পরীক্ষা হয়নি (আগের দিনের POS বাকি ও SMS খরচ) |
| A7 | প্রি-প্রড শেষ যাচাই ৭: Reports মডিউলের পুরোনো অসঙ্গতি যাচাই | DONE | কুরিয়ার %, `qty=0`, SMS রিপোর্ট, তারিখ ভিত্তি ঠিক আছে (`OPEN-06` ছোট P2 নোট) |
| A8 | প্রি-প্রড শেষ যাচাই ৮: প্রথম সপ্তাহে মেসেজিং ও AI বন্ধ/লুকানোর প্রস্তাব | DONE | জিরো-কোড অ্যাডমিন UI উপায় ও ঐচ্ছিক কোড গার্ড প্রস্তাবিত (অনুমতির অপেক্ষায়) |
| A9 | প্রি-প্রড শেষ যাচাই ৯: সেলার HTML-এ `"zernio"` Vite chunk উৎস ও ফিক্স প্রস্তাব | DONE | `app.jsx` `import.meta.glob` থেকে ৩ চাঙ্ক শনাক্ত; রিনেম ফিক্স প্রস্তাবিত (অনুমতির অপেক্ষায়) |
| A10 | প্রি-প্রড শেষ যাচাই ১০: ইমেইল, SMS ও রেজিস্ট্রেশন OTP কনফিগ তালিকা | DONE | সিমুলেশন `MAIL_MAILER=log` (আসল ইনবক্সে যায়নি); প্রোডাকশন `.env` ও UI কী তালিকা নথিভুক্ত |
| A11 | প্রি-প্রড শেষ যাচাই ১১: স্টোরফ্রন্ট সাবডোমেইন ও কাস্টম ডোমেইন DNS/SSL ধাপ | DONE | ওয়াইল্ডকার্ড DNS/SSL ও কাস্টম ডোমেইন ধাপ মালিকের জন্য নথিভুক্ত |
| A12 | প্রি-প্রড শেষ যাচাই ১২: `FIRST_WEEK_MONITORING.md` সিমুলেশনে লাইভ যাচাই ও হালনাগাদ | DONE | সব কমান্ড লাইভ চালানো হয়েছে; অন্ধ `queue:retry all` বাদ ও নতুন চেক যুক্ত |
| A13 | প্রি-প্রড শেষ যাচাই ১৩: সিমুলেশন বনাম `ui-redesign` HEAD পার্থক্য ও রিলিজ ট্যাগ প্রস্তাব | DONE | `d49d5dd..23442fa`-এ ০ কোড পরিবর্তন; P0 ফিক্সের পর ট্যাগের প্রস্তাব |
| A14 | প্রি-প্রড শেষ যাচাই ১৪: `e2e/` স্পেক কমিট যাচাই ও `docs/e2e/RERUN.md` | DONE | ২৫টি `e2e/` ফাইল কমিটেড ও `RERUN.md` তৈরি |
| A15 | প্রি-প্রড শেষ যাচাই ১৫: `PRODUCTION_DEPLOY_PLAN.md` ও `PRODUCTION_SMOKE_SCRIPT.md` হালনাগাদ | DONE | ব্যাকআপ, রিস্টোর, `.env`, ক্রন/ওয়ার্কার, রোলব্যাক ও স্মোক চেক হালনাগাদ সম্পন্ন; `PREPROD_FINAL_AUDIT.md` তৈরি |
| H0 | হটফিক্স ধাপ ০: `TEST_BASELINE.md` (৩০ ফেইল + ১ এরর, `Module10AdsCustomersTest` বিশ্লেষণ, ৬ `zernio` টেস্ট) | DONE | `b8cf2d4` — ৬/৬ `zernio` লিক অ্যাসারশন `SIMULATION_MODE=false`-এ পাস; `7===1` ডেমো-মোড অটোমেশন SMS লগ শনাক্ত |
| H1 | হটফিক্স ধাপ ১: `PREPROD-P0-01` (সব রিজার্ভেশন পথ অডিট + ৫ পথ ফিক্স: `addItem`, `updateItem`, `destroyItem`, `callPanelUpdate`, `restoreDeletion`) | DONE | `70a2026` — `PreprodReservationTransactionTest` ৩/৩ + সিমুলেশন ৪/৪ লাইভ ২-সেশন রেস পাস (`reserved <= stock`) |
| H2 | হটফিক্স ধাপ ২: `vite.config.js` `chunkFileNames: 'assets/c-[hash].js'` | DONE | `be22469` + `2c40492` — `ZERNIO_ASSET_COUNT=0`, `PreprodZernioHtmlCleanTest` পাস (PHP 8.3 ও 8.4) |
| H3 | হটফিক্স ধাপ ৩: `trustProxies` (মালিক: Cloudflare লাগবে না) | DONE | কোনো কোড পরিবর্তন নেই; `PRODUCTION_DEPLOY_PLAN.md`-এ `at: '*'` নিষেধাজ্ঞা নোট যুক্ত |
| H4 | হটফিক্স ধাপ ৪: `Messages` মেনু লুকানো অবস্থায় সিমুলেশনে সরাসরি URL যাচাই | DONE | `/messages/*` ও চ্যানেল কানেক্ট `403`; তবে `/settings?tab=connections`, `/settings?tab=ai` `200` ও `POST /settings/ai-reply` `422` — ফিক্স প্রস্তাবিত (অনুমতির অপেক্ষায়) |
| H5 | হটফিক্স ধাপ ৫: Composer নিরাপত্তা আপডেট (শুধু `symfony/http-foundation`, `mime`, `http-kernel` -> `v7.4.27`) | DONE | `141d5a7` — ৩৯ -> ১৮ advisory (সব ৮ Symfony HIGH শেষ); PHP 8.3 ও 8.4-এ ০ নতুন ফেইল |
| H6 | হটফিক্স ধাপ ৬: সিমুলেশনে ডিপ্লয় (ব্যাকআপসহ) + PHP 8.4 পূর্ণ PHPUnit + ৫টি E2E স্পেক পুনঃযাচাই | DONE | প্রি-ডিপ্লয় ব্যাকআপ `80K`, `PREFLIGHT PASSED`, PHP 8.4 `1,540` টেস্ট (`0` এরর), ৪/৪ রেস ও DB `ok=YES` |
| H7 | হটফিক্স ধাপ ৭: `PRODUCTION_DEPLOY_PLAN.md` ও `PRODUCTION_SMOKE_SCRIPT.md`-এ মালিকের ৮ সংশোধন (ক–জ) | DONE | `90624aa` — `read -rs`, `down/up`, `~/.my.cnf`, অফ-সার্ভার/`storage/app`/`APP_KEY`, প্রি-মাইগ্রেট ডাম্প, `trustProxies` নোট, একক `schedule:run` ক্রন, পাসওয়ার্ড-রিসেট ইমেইল স্মোক |
| H8 | হটফিক্স ধাপ ৮: রিলিজ ক্যান্ডিডেট কমিট প্রস্তাব (ট্যাগ এখনো বসানো হয়নি) | WAITING | মালিকের `"ট্যাগ করো"` অনুমতির অপেক্ষায় |
