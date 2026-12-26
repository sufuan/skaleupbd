# Scalenow Bd — সিমুলেশন রিসেট ও প্রোডাকশন বুটস্ট্র্যাপ পরিকল্পনা (`RESET_PLAN.md`)

**তারিখ:** ২০২৬-১২-২৬ | **লক্ষ্য সার্ভার (শুধু সিমুলেশন):** `/home/scalenow/simulation` (`https://simulation.scalenowbd.com`, DB: `scalenow_scalenow_sim`)
**প্রোডাকশন (`scalenowbd.com`):** সম্পূর্ণ নিষিদ্ধ — এই পরিকল্পনা শুধু সিমুলেশনে চলবে; প্রোডাকশনে মালিক নিজে ধাপ ৬.২ দেখে চালাবেন।

---

## (ক) সব Seeder ও Factory-র শ্রেণিবিন্যাস

### ১. প্রয়োজনীয় মূল-ডেটা Seeder (ক্লিন রিসেটে শুধু এগুলো চলবে)
| Seeder | কী বসায় | ক্লিন রিসেটে চালাবো? | মন্তব্য |
|---|---|---|---|
| `SettingsSeeder` | `security.totp_enabled='0'`, `app.locale_default='en'`, `organization.name='Scalenow Bd'` (`firstOrCreate`) | **হ্যাঁ (বাধ্যতামূলক)** | অ্যাপের মূল সেটিংস |
| `CallCenterSeeder` | ৩টি `call_packages`, ৫টি `call_minute_packs`, ২টি `callcenter.*` সেটিংস | **ঐচ্ছিক / সতর্কতা** | নন-প্রোডাকশন এনভায়রনমেন্টে `L47-51`-এ ৫টি ডেভ `call_numbers` বসায়; যেহেতু পাইলট লঞ্চে Call Center বাদ, তাই ক্লিন রিসেটে এটি **চালানোর দরকার নেই** (অ্যাপ এটি ছাড়াই ১০০% চলে) |

### ২. Migration দিয়েই স্বয়ংক্রিয়ভাবে বসা মূল ডেটা (আলাদা Seeder লাগে না)
- `2026_11_21_000025_create_pricing_tables.php`: ৬টি ডিফল্ট `point_packs` বসায় (ধাপ ৪-এ অ্যাডমিন প্যানেল থেকে এগুলো রিভিউ/এডিট বা টেস্ট প্যাকেজ সেট করা যাবে)।
- `2026_11_21_000022_turn_off_totp_master_switch.php`: `security.totp_enabled='0'` নিশ্চিত করে।
- `BusinessProvisioner::ensureSeeds()`: প্রতিটি নতুন সেলার রেজিস্ট্রেশনের সময় তার শপের মূল ডেটা (Cash অ্যাকাউন্ট, ফিন্যান্স ক্যাটাগরি, অর্ডার সোর্স, SMS টেমপ্লেট, Manual কুরিয়ার, ৩৬টি Work Inbox রুল, ০-পয়েন্ট ওয়ালেট) স্বয়ংক্রিয়ভাবে সিড করে।
- জেলা/থানার কোনো ডেটাবেস টেবিল নেই (কোডে স্ট্যাটিক তালিকা আছে)।

### ৩. ডেমো / ডামি Seeder (ক্লিন রিসেট ও প্রোডাকশনে কখনোই চালানো যাবে না)
- `DatabaseSeeder` (ডেমো অর্কেস্ট্রেটর — সব ডামি সিডার চালায়)
- `PlatformSeeder` (**বিপজ্জনক:** ল্যাব Meta ID/টোকেন ও `demo-shop`/`other-shop`-এ ফ্রি পয়েন্টস বসায়)
- `OrdersSeeder`, `DeliverySeeder`, `InventorySeeder`, `MessagesSeeder`, `FinanceSeeder`, `HrmSeeder`, `MarketingSeeder`, `SimulationSeeder`

### ৪. Factory তালিকা (`database/factories/` — শুধু PHPUnit টেস্টের জন্য)
`UserFactory`, `EvalCaseFactory`, `KnowledgeChunkFactory`, `PolicyFactory`, `SellerSettingFactory`, `WebhookEventFactory`, `WhatsAppAccountFactory`, `WhatsAppNotificationLogFactory`, `WhatsAppTemplateFactory`।

---

## (খ) প্ল্যাটফর্ম অ্যাডমিন তৈরির নিরাপদ পথ
- **বর্তমান অবস্থা:** `app/Console/Commands/`-এ কোনো অ্যাডমিন তৈরির Artisan কমান্ড (`admin:create` বা `make:admin`) **নেই**। বর্তমানে `DatabaseSeeder`/`PlatformSeeder`-এ হার্ডকোডেড টেস্ট পাসওয়ার্ড দিয়ে `platform@skaleup.test` তৈরি হয়।
- **ধাপ ১-এ প্রস্তাবিত নিরাপদ কমান্ড (`php artisan platform:create-admin`):**
  - `--email` এবং `--name` অপশন নেবে; পাসওয়ার্ড নেবে `ADMIN_SEED_PASSWORD` এনভায়রনমেন্ট ভেরিয়েবল থেকে অথবা ইন্টারেক্টিভ `secret()` প্রম্পট থেকে (কখনো কমান্ড আর্গুমেন্ট বা আউটপুটে পাসওয়ার্ড প্রিন্ট হবে না)।
  - `User::updateOrCreate(['email' => $email], ['name' => $name, 'business_id' => null, 'role' => 'admin', 'is_platform_admin' => true, 'email_verified_at' => now(), 'password' => Hash::make($password)])` — আইডেমপোটেন্ট, পাসওয়ার্ড সর্বনিম্ন ১২ অক্ষর চেক করবে, এবং প্রথম লগইনে পাসওয়ার্ড বদলানোর বার্তা দেখাবে।
  - সিমুলেশন টেস্টে মালিকের অনুমতি অনুযায়ী সিডারের ইমেইল (`platform@skaleup.test`) অথবা মালিকের দেওয়া env পাসওয়ার্ড ব্যবহার করে এই কমান্ড দিয়েই পরিষ্কার অ্যাডমিন তৈরি করা হবে (কোনো ডেমো শপ ছাড়াই)।

---

## (গ) ডেমো লগইনের সব পথ ও ধাপ ২-এ যা পরিষ্কার হবে
1. **লগইন পেজের দুটো ডেমো বাটন:** `resources/js/Pages/Auth/Login.jsx` (`L31-34`, `L142-147`) — `"Login as Admin"` ও `"Login as Seller"` বাটন (`isDevHost` চেকসহ)। `/admin/login` (নাম `login`) হলো একমাত্র লগইন পেজ (`/login` এখানে রিডাইরেক্ট করে)। **ধাপ ২-এ বাটন দুটো ও `devLogin`/`isDevHost` সম্পূর্ণ সরানো হবে।**
2. **ডেমো লগইন রুট:** `routes/web.php` (`L43-87`) `GET /dev-login/{role}` — বর্তমানে `local`, `simulation`, `testing` তিন এনভায়রনমেন্টেই চালু আছে এবং ক্লিক করলে `platform@skaleup.test` বা `demo-shop` বানিয়ে দেয়। **ধাপ ২-এ এটি fail-closed করা হবে (শুধু `APP_ENV=local` এবং সুস্পষ্ট `config('app.dev_login_enabled') === true` হলে চলবে; `simulation` ও `production`-এ সবসময় `404`)।**
3. **`public/dev-autofill.js`:** রিপোতে ইতিমধ্যেই নেই (যাচাইকৃত); সিমুলেশন সার্ভারেও নেই কি না ধাপ ৩-এ চেক করা হবে।
4. **`SimulationToolbar` ও `POST /simulation/switch`:** `routes/web.php:L932-944` — `SIMULATION_MODE=true` হলে চলে। সিমুলেশন রিসেটের পর E2E টেস্টে সব লগইন আসল ফর্ম দিয়ে হবে।
5. **`AppLayout.jsx` ও `PhoneHost.jsx`:** `AppLayout.jsx:L1085` Call Center না থাকা সেলারদের জন্যও `<PhoneHost />` মাউন্ট করে যা প্রতি ২ সেকেন্ডে `/call-center/incoming/pending` পোল করে `403` লুপ তৈরি করে (`Q7-002`) — এটি ফিক্সের তালিকাভুক্ত।
6. **সিমুলেশন সার্ভারে স্থানীয় পরিবর্তন (আগের ডিপ্লয়ে দেখা গেছে):** `package-lock.json`, `resources/js/Components/PhoneHost.jsx`, `resources/js/Layouts/AppLayout.jsx` এবং আনট্র্যাকড `battery_*.out`, `sim_backfill_and_verify.php`, `public/.htaccess`, `public/.user.ini`, `public/php.ini` — ধাপ ৩.২-এ পুরো `git status` ও `git stash list` পড়ে মালিককে দেখানো হবে (অনুমতি ছাড়া কিছুই ফেলা হবে না)।

---

## (ঘ) রিসেটে যা মুছে যাবে ও রিসেটের আগে যা ব্যাকআপ হবে

### ১. রিসেটের আগে বাধ্যতামূলক ব্যাকআপ (ওয়েব রুটের বাইরে `/home/scalenow/backups/`)
- পূর্ণ `mysqldump --single-transaction --no-tablespaces scalenow_scalenow_sim > /home/scalenow/backups/sim_pre_reset_YYYYMMDD_HHMM.sql` (পথ ও আকার রিপোর্টে লেখা হবে)।
- **গুরুত্বপূর্ণ ক্রেডেনশিয়াল আলাদা টেক্সট/JSON ফাইলে (রিপো ও ওয়েব রুটের বাইরে `/home/scalenow/backups/sim_preserved_credentials_YYYYMMDD.txt`, `chmod 600`; কখনো চ্যাট বা গিটে প্রিন্ট হবে না):**
  - `settings` থেকে Meta App ID/Secret/Verify Token, Zernio, SMS, Ads/Pixel কী
  - `platform_settings` থেকে AI Integration ও SMS/OTP কী
  - `courier_methods` থেকে Pathao/Steadfast/Carrybee/RedX/Paperfly ক্রেডেনশিয়াল
  - `channel_connections`, `whatsapp_accounts`, `integration_connections`

### ২. `php artisan migrate:fresh --force`-এ যা মুছে যাবে
- সব ডেমো ব্যবসা (`demo-shop`, `other-shop`, `sim-*`), সব ডেমো ইউজার, অর্ডার, POS বিক্রি, প্রোডাক্ট, স্টক, পারচেজ, কুরিয়ার কানেকশন ও লেজার, ফাইন্যান্স ট্রানজ্যাকশন, কাস্টমার, HRM রেকর্ড, চ্যাট মেসেজ, পয়েন্ট ওয়ালেট, ক্লেইম, এবং ডেটাবেসে থাকা সব এনক্রিপ্টেড কী।
- রিসেটের পর `php artisan optimize:clear` দিয়ে ক্যাশ/ভিউ/রাউট ক্লিয়ার হবে; `sessions` ও `jobs` টেবিল খালি হয়ে যাবে।
- `storage/app/public/`-এর ডামি আপলোড ফাইল (`products/`, `storefront/`, `order-attachments/`, `purchase-attachments/`, `chat-media/`, `platform/`)-এর তালিকা ধাপ ৩.৬-এ মালিককে দেখিয়ে অনুমতি সাপেক্ষে মুছা হবে।

---

## (ঙ) প্রোডাকশনে একই পদ্ধতির অনুবাদ
প্রোডাকশনে (নতুন ডেটাবেসে) সিমুলেশনের ডেটা কপি হবে না। শুধু পাস করা git ট্যাগ চেকআউট -> `composer install --no-dev --optimize-autoloader` -> `npm ci && npm run build` -> `php artisan migrate --pretend` ও `php artisan migrate --force` -> `php artisan db:seed --class=SettingsSeeder --force` -> `php artisan platform:create-admin` (পাসওয়ার্ড মালিকের হাতে) -> `storage:link` -> `optimize:clear` + `config/route/view:cache` -> `app:preflight` -> `webhooks:check-secrets` -> অ্যাডমিন লগইন করে প্যাকেজ ও ম্যানুয়াল পেমেন্ট নম্বর সেট।

---

## (চ) জানা ঝুঁকি
1. **View-as-Seller ও `SIMULATION_MODE` সংঘর্ষ (গুরুত্বপূর্ণ!):** বর্তমানে `ShopContext::crossPanelAllowed()` `SIMULATION_MODE=true` না থাকলে প্রোডাকশনে Admin `View-as-Seller`-ও `403` করে দেয়। কিন্তু মালিক স্পষ্ট জানিয়েছেন **প্রোডাকশনে অ্যাডমিনের জন্য `View-as-Seller` অবশ্যই চালু থাকতে হবে**। তাই `View-as-Seller`-কে `SIMULATION_MODE` থেকে আলাদা করতে হবে (P0/auth নিয়ম ১.৬ অনুযায়ী মালিকের `"ফিক্স করো"` অনুমোদন নিয়ে)।
2. **`APP_KEY` অপরিবর্তিত রাখা:** ব্যাকআপ থেকে কোনো এনক্রিপ্টেড ক্রেডেনশিয়াল রিস্টোর করতে হলে সিমুলেশনের `.env`-এর `APP_KEY` বদলানো যাবে না (আমরা `.env` কখনোই বদলাবো না)।
3. **সিমুলেশন সার্ভারে আনট্র্যাকড সার্ভার ফাইল:** `public/.htaccess`, `public/.user.ini`, `public/php.ini` কখনোই মুছা যাবে না।
