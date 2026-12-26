# ধাপ ১: লোকাল মাইগ্রেশন রিহার্সাল ও টেস্ট রিপোর্ট (`MIGRATE_REHEARSAL.md`)

তারিখ: 2026-12-26 | ব্রাঞ্চ: `ui-redesign` | পরিবেশ: লোকাল উইন্ডোজ (সিমুলেশন বা প্রোডাকশন সার্ভার স্পর্শ করা হয়নি)

---

## ১. লোকাল খালি MySQL রিহার্সাল (ধাপ ১.১)

সিমুলেশন ও প্রোডাকশনের সাথে মিল রেখে SQLite নয়, সরাসরি লোকাল **MySQL 8.4.3** ইঞ্জিনে একটি সম্পূর্ণ খালি ডেটাবেস (`scalenow_rehearsal_e2e`, `utf8mb4 / utf8mb4_unicode_ci`) তৈরি করে পরীক্ষা চালানো হয়েছে (`.env` পরিবর্তন না করে শুধু শেল এনভায়রনমেন্ট ভেরিয়েবল দিয়ে)।

### ডেটাবেস কনফিগারেশন ও ভার্সন
- **MySQL Version:** `8.4.3`
- **PHP Binary:** `C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe` (`pdo_mysql` ও `pdo_sqlite` সক্রিয়)
- **Server Charset / Collation:** `utf8mb4` / `utf8mb4_0900_ai_ci` (DB তৈরি: `utf8mb4_unicode_ci`)
- **SQL Mode (Strict):** `ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION`

### ফলাফল সারসংক্ষেপ

| ধাপ | কমান্ড | এক্সিট কোড | সময় | ফলাফল ও প্রমাণ |
|---|---|---|---|---|
| প্রথমবার `migrate:fresh` | `php artisan migrate:fresh --force --no-interaction` | `0` | `61.0s` (`61021ms`) | ১২২টি মাইগ্রেশন সম্পন্ন, ১৭৩টি টেবিল তৈরি, ০টি ত্রুটি/সতর্কতা |
| মূল Seeder | `php artisan db:seed --class=SettingsSeeder --force --no-interaction` | `0` | `112ms` | `settings` টেবিলে ৩টি মূল রো যুক্ত |
| নিরাপদ Admin তৈরি | `ADMIN_SEED_PASSWORD=*** php artisan platform:create-admin --email=platform@skaleup.test --no-interaction` | `0` | <1s | `users` টেবিলে ১ জন অ্যাডমিন (`id=1`, `is_platform_admin=1`, `business_id=NULL`, `role=admin`); আউটপুটে পাসওয়ার্ড প্রিন্ট হয়নি |
| দ্বিতীয়বার পুনরাবৃত্তি (Repeatability) | `migrate:fresh` + `SettingsSeeder` + `platform:create-admin` | `0` | `70.7s` (`70673ms`) | হুবহু একই ফল: `173` টেবিল, `122` মাইগ্রেশন, `1` ইউজার, `3` সেটিংস |
| Rollback Pretend (৫ ধাপ) | `php artisan migrate:rollback --step=5 --pretend --no-interaction` | `0` | <1s | SQL প্রিভিউ সফল (কোনো ক্র্যাশ নেই) |
| Rollback প্রকৃত (৫ ধাপ) | `php artisan migrate:rollback --step=5 --force --no-interaction` | `0` | `~936ms` | শেষ ৫টি মাইগ্রেশন রোলব্যাক সম্পন্ন |
| Rollback-এর পর পুনরায় Migrate | `php artisan migrate --force --no-interaction` | `0` | `~1.63s` | ৫টি মাইগ্রেশন পুনরায় সফলভাবে চলেছে |
| ক্লিনআপ | `DROP DATABASE IF EXISTS scalenow_rehearsal_e2e` + অস্থায়ী `mysqld` বন্ধ | `0` | <1s | লোকাল পরিবেশ পরিষ্কার রাখা হয়েছে |

### পর্যবেক্ষণ (MySQL-নির্দিষ্ট ও Rollback)
1. **শূন্য স্কিমা ত্রুটি (ধাপ ১.২):** MySQL 8.4 Strict Mode-এ কোনো foreign key, key length (`utf8mb4`), duplicate index, ordering বা charset ত্রুটি ধরা পড়েনি। তাই কোনো migration বা seeder প্যাচের প্রয়োজন হয়নি।
2. **Rollback নোট (সততা ও স্বচ্ছতা):** শেষ ৫টি মাইগ্রেশনের মধ্যে ২টি (`2026_12_25_000210_create_marketing_step4_tables` এবং `2026_12_25_000220_add_marketing_step5_columns`) এর `down()` মেথড ফাঁকা (no-op, `0.07ms` ও `0.14ms`-এ শেষ হয়েছে)। তবে তাদের `up()` মেথডে `Schema::hasTable` / `Schema::hasColumn` থাকায় পুনরায় `migrate` নিরাপদে চলেছে। প্রোডাকশনে কখনো রোলব্যাক দরকার হলে কোড + ডেটাবেস ব্যাকআপ থেকে রিস্টোর করাই নিরাপদ পদ্ধতি।
3. **সার্ভারে PHP এক্সটেনশন চেক (ধাপ ৩-এর জন্য নোট):** লোকাল PHP 8.3.33-এ `ZipArchive` (`ext-zip`) না থাকায় একটি টেস্ট ফেল করেছে। সিমুলেশন ও প্রোডাকশন PHP 8.4-এ `ext-zip` ও `ext-openssl` আছে কি না ধাপ ৩-এ যাচাই করতে হবে।

---

## ২. নিরাপদ Admin কমান্ড ও অনুমোদিত `OPEN-01` ফিক্স (ধাপ ১.৩)

### ক. নতুন Artisan কমান্ড: `platform:create-admin`
- ফাইল: `app/Console/Commands/CreatePlatformAdminCommand.php`
- কনফিগ (`Q2-008` মেনে `config/`-এ রাখা): `config/app.php` (`admin_seed_password` ও `dev_login_enabled`)
- টেস্ট: `tests/Feature/CreatePlatformAdminCommandTest.php` (২/২ টেস্ট পাস)
- নিরাপত্তা বৈশিষ্ট্য:
  - পাসওয়ার্ড নেয় `ADMIN_SEED_PASSWORD` env ভেরিয়েবল থেকে অথবা ইন্টারঅ্যাক্টিভ হিডেন `secret()` প্রম্পটে।
  - `--no-interaction` মোডে পাসওয়ার্ড না থাকলে নিরাপদে `exit 1` দিয়ে থামে (হ্যাং হয় না)।
  - ন্যূনতম ৮ অক্ষর যাচাই করে, সেলার অ্যাকাউন্টকে ভুল করে অ্যাডমিন বানানো ব্লক করে, এবং কখনো পাসওয়ার্ড প্রিন্ট বা লগ করে না।
  - পুনরায় চালালে ইডেমপোটেন্ট (নতুন ডুপ্লিকেট রো তৈরি না করে বিদ্যমান অ্যাডমিন আপডেট করে)।

### খ. মালিকের অনুমোদিত `OPEN-01` ফিক্স (প্রোডাকশনেও Admin View-as-Seller চালু রাখা)
- মালিকের সিদ্ধান্ত (2026-12-26): প্রোডাকশনে `SIMULATION_MODE=false` থাকলেও Platform Admin-এর জন্য `View-as-Seller` চালু থাকবে; কিন্তু View-as ছাড়া সরাসরি সেলার রুট ও সেলারের জন্য সব `/admin/*` রুট কঠোরভাবে `403` থাকবে।
- পরিবর্তিত ফাইল: `app/Support/ShopContext.php`, `app/Http/Controllers/ViewAsController.php`, `app/Http/Middleware/ViewAsReadOnly.php`, `app/Support/RouteRegistry.php`, `resources/js/Pages/Platform/Sellers.jsx`, `resources/js/Pages/Platform/SellerDetail.jsx`, `resources/js/Pages/Settings/PlatformDynamicSettings.jsx`, `tests/Feature/Module18SettingsPlatformAdminLockdownTest.php`।
- যাচাই: টার্গেটেড সিকিউরিটি ও কমান্ড টেস্ট (`CreatePlatformAdminCommandTest`, `Module18SettingsPlatformAdminLockdownTest`, `Module8SettingsSecurityTemplatesTest`) **১০/১০ পাস (১৮৪টি অ্যাসারশন, ৭.০৭ সেকেন্ড)**।

---

## ৩. সম্পূর্ণ PHPUnit সুইট ও Vite প্রোডাকশন বিল্ড (ধাপ ১.৪)

### ক. Vite বিল্ড (`npm run build`)
- ফলাফল: **PASS (`BUILD_EXIT=0`, `8.28s`)**, কোনো বান্ডলিং বা সিনট্যাক্স ত্রুটি নেই।

### খ. সম্পূর্ণ PHPUnit সুইট (`vendor/bin/phpunit`)
- মোট টেস্ট ফাইল: `221` | মোট টেস্ট: `1,527` | অ্যাসারশন: `17,843` | সময়: `541.25s` (~৯ মিনিট ১ সেকেন্ড)
- **পাস:** `1,495`
- **ফেইল:** `30` (ধাপ ১-এর পরিবর্তনের কারণে একটিও নয় — সবগুলোই পূর্ব-বিদ্যমান)
- **এরর:** `2`

#### এরর ২টির বিশ্লেষণ
1. `WebPushTest::test_push_keys_command_sets_once_and_never_overwrites` (`Unable to create the key`) — **পূর্বপরিচিত লোকাল Windows OpenSSL সীমাবদ্ধতা** (প্রম্পটে উল্লিখিত)।
2. `OrderDeleteTest::test_processing_delete_releases_reservation_points_stay_and_restore_re_reserves` (`No query results for model [App\Models\Order]`, line 95) — **নতুন চিহ্নিত P1/P0 প্রার্থী**; অর্ডার ডিলিট/রিস্টোর লজিক ফেজ ৩ক-তে (অথবা মালিকের অনুমতিতে আগে) খতিয়ে দেখতে হবে।

#### পূর্ব-বিদ্যমান ৩০টি ফেইলের শ্রেণিবিন্যাস (একটিও ধাপ ১ থেকে সৃষ্টি নয়)

| গ্রুপ | সংখ্যা | প্রভাবিত টেস্ট | মূল কারণ ও গুরুত্ব |
|---|---|---|---|
| **A. Simulation মোডে Seller props-এ `zernio` রুট লিক** | ৬টি | `Module4PosTest`, `Module7MessagesTest`, `TikTokStep1BugFixesTest`, `TikTokSteps4To6Test`, `Wave0CharacterizationTest`, `WhatsAppStep8And9SecurityTest` | `phpunit.xml`-এ `SIMULATION_MODE=true` থাকায় `Simulation::prop()` সব সেলার পেজে `pages.admin` (যার মধ্যে `/admin/settings/zernio/status` আছে) পাঠাচ্ছে। প্রোডাকশনে (`SIMULATION_MODE=false`) `Simulation::prop()` `null` পাঠায় তাই লিক হয় না, তবে সিমুলেশনে এটি P2 ফিক্সযোগ্য। |
| **B. `REDX` কুরিয়ার তালিকা আপডেট বনাম পুরোনো টেস্ট** | ৪টি | `CourierDiscoveryTest` (৩টি), `DeliveryCourierCrudTest` (১টি) | পূর্ববর্তী কমিট `5778951`-এ `CourierMethod::TYPES`-এ `REDX` যুক্ত হওয়ায় পুরোনো টেস্টগুলো (যা ৪টি কুরিয়ার আশা করে) ফেইল করছে। REDX API অ্যাডাপ্টার বাস্তবে আছে কি না ফেজ ৩গ-তে যাচাই করতে হবে। |
| **C. লোকাল PHP `ZipArchive` অনুপস্থিত** | ১টি | `DeliveryCourierCrudTest::test_ledger_statement_payment_pull_dispute_money` | লোকাল Laragon PHP 8.3.33-এ `ext-zip` ইনস্টল নেই। সার্ভারে `ext-zip` আছে কি না ধাপ ৩-এ চেক করা হবে। |
| **D. প্রোডাকশন লকডাউন (`5778951`) বনাম পুরোনো Admin own-shop টেস্ট** | ৩টি | `Part2DeepScanFullCycleTest`, `SimQaCodSettingsTest`, `StorefrontCrudPartBTest` | পুরোনো টেস্টগুলো অ্যাডমিনের নিজস্ব শপে সরাসরি `200` আশা করে, কিন্তু বর্তমান সিকিউরিটি/ব্যালেন্স গার্ড `403` দেয়। |
| **E. `/reports` পেজে অতিরিক্ত SQL কুয়েরি (N+1)** | ১টি | `Part2DeepScanFullCycleTest::test_query_count_and_performance_audit_across_core_pages` | `/reports`-এ `215` কুয়েরি (সীমা `< 150`) — প্রকৃত পারফরম্যান্স P2 ফাইন্ডিং। |
| **F. সাম্প্রতিক UI/Settings/Payment Gateway রিফ্যাক্টরের কারণে পুরোনো টেস্ট অ্যাসারশন** | ১৫টি | `AdsModuleTest` (১), `E2eAdminLifecycleTest` (১), `Module10AdsCustomersTest` (১), `OrdersCrudPartATest` (১), `Part1AdminE2eFixesTest` (১), `Part2DeepScanFullCycleTest` (১), `Part2SellerFullE2eTest` (২), `Round3FixBatchTest` (৪), `SettingsCrudTest` (২), `SettingsRefactorStep1And2Test` (১) | Settings সাইডবার রিফ্যাক্টর (`5778951`), সেলার Payment Gateway হাইড (`e8aa20b`), এবং প্লেসহোল্ডার মডিউল রুট পরিবর্তনের পর পুরোনো টেস্টগুলো আপডেট করা হয়নি। `Module10AdsCustomersTest` (loyalty), `OrdersCrudPartATest` (SMS balance) ও `SettingsRefactorStep1And2Test` (SMS rate) ফেজ ৩-এর E2E-তে বাস্তব ব্রাউজারে যাচাই করা হবে। |

---

## ৪. ধাপ ১ সমাপ্তি সিদ্ধান্ত
- খালি MySQL 8.4.3 ডেটাবেসে `migrate:fresh` + `SettingsSeeder` + `platform:create-admin` সম্পূর্ণ নির্ভুল ও পুনরাবৃত্তিযোগ্য (repeatability verified)।
- `npm run build` সম্পূর্ণ সবুজ।
- ধাপ ২ (`লগইন পেজ পরিষ্কার ও ডেমো লগইন বন্ধ`) শুরু করার জন্য প্রস্তুত — মালিকের `"ধাপ ২ করো"` নির্দেশের অপেক্ষায়।
