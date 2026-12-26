# Scalenow Bd — প্রোডাকশন ডিপ্লয় প্ল্যান (`PRODUCTION_DEPLOY_PLAN.md`)

**হালনাগাদ:** ২০২৬-১২-২৬ (AI, মেসেজিং, চ্যানেলসহ সম্পূর্ণ পাইলট লঞ্চের জন্য চূড়ান্ত সংস্করণ)  
**লক্ষ্য ডোমেইন:** `https://scalenowbd.com` (মালিক নিজে চালাবেন — এজেন্ট প্রোডাকশনে কোনো কমান্ড চালায়নি)  
**রিলিজ ব্রাঞ্চ ও ট্যাগ:** সিমুলেশনে পুনঃপরীক্ষিত চূড়ান্ত কমিটে মালিকের অনুমোদনের পর `v2.0.0-pilot-20261226`

> **লঞ্চ নীতি (মালিকের নির্দেশনা):** AI, মেসেজিং ইনবক্স, সোশ্যাল চ্যানেল (Messenger / WhatsApp / TikTok / Instagram), অর্ডার, POS, ইনভেন্টরি, ডেলিভারি, ফাইন্যান্স, রিপোর্ট, WooCommerce, মার্কেটিং, HRM, টাস্ক, স্টোরফ্রন্ট — **সব মডিউল একসাথে চালু রেখেই পাইলট প্রোডাকশন টেস্ট চলবে**। কোনো মডিউল বা AI বন্ধ রাখা হবে না। সিমুলেশন ডেটাবেস (`scalenow_scalenow_sim`) কখনোই প্রোডাকশনে কপি হবে না; প্রোডাকশনে নতুন খালি ডেটাবেসে `migrate` ও মূল `SettingsSeeder` বসবে।

---

## ধাপ ১: রিলিজ ট্যাগ তৈরি (মালিকের অনুমোদনের পর লোকাল পিসিতে)
```bash
git checkout ui-redesign
git pull origin ui-redesign
git tag -a v2.0.0-pilot-20261226 -m "Scalenow Bd Full Pilot Production Release (AI, Messaging, Core, E2E verified)"
git push origin v2.0.0-pilot-20261226
```

## ধাপ ২: প্রোডাকশন ব্যাকআপ প্রস্তুতি, `~/.my.cnf` ও নতুন খালি ডেটাবেস
1. পুরোনো ভার্সন ১-এর ডেটাবেস সংরক্ষণ করতে চাইলে ওয়েব রুটের বাইরে ব্যাকআপ নিন:
   ```bash
   mkdir -p /home/scalenow/backups
   mysqldump --single-transaction -u PROD_OLD_USER -p PROD_OLD_DB | gzip > /home/scalenow/backups/prod_v1_archive_$(date +%Y%m%d_%H%M%S).sql.gz
   chmod 600 /home/scalenow/backups/prod_v1_archive_*.sql.gz
   ```
2. cPanel -> **MySQL Databases**-এ প্রোডাকশনের জন্য নতুন খালি ডেটাবেস ও ইউজার তৈরি করুন এবং `ALL PRIVILEGES` দিন।
3. **ব্যাকআপ ক্রনের জন্য `~/.my.cnf` তৈরি (`chmod 600` বাধ্যতামূলক, না থাকলে রাতের ক্রন নীরবে ব্যর্থ হবে):**
   ```bash
   cat <<'EOF' > /home/scalenow/.my.cnf
   [client]
   user=PROD_DB_USER
   password=PROD_DB_PASSWORD
   host=127.0.0.1
   EOF
   chmod 600 /home/scalenow/.my.cnf
   ```
4. **DNS ও Wildcard SSL (স্টোরফ্রন্ট সাবডোমেইনের জন্য):**
   - DNS-এ `*.scalenowbd.com` -> A রেকর্ড (`151.158.44.86`) সেট করুন।
   - cPanel -> **Domains** -> `*.scalenowbd.com` ওয়াইল্ডকার্ড সাবডোমেইনের DocumentRoot প্রোডাকশনের `public/` ফোল্ডারে পয়েন্ট করুন।
   - Wildcard SSL (cPanel AutoSSL/Let's Encrypt Wildcard) চালু করুন।

## ধাপ ৩: প্রোডাকশন `.env` সম্পূর্ণ কী তালিকা (AI ও চ্যানেলসহ)
প্রোডাকশন `.env`-এ নিচের প্রতিটি কী সঠিকভাবে সেট করুন (`app/` ও `routes/`-এ `config/`-এর বাইরে `0`টি `env()` কল আছে — তাই `config:cache` ১০০% নিরাপদ):
- **Core:** `APP_NAME="Scalenow Bd"`, `APP_ENV=production`, `APP_KEY` (শক্তিশালী ইউনিক কী, কখনো বদলাবেন না), `APP_DEBUG=false`, `APP_URL=https://scalenowbd.com`, `APP_TIMEZONE=Asia/Dhaka`
- **Security & Flags:** `SIMULATION_MODE=false`, `DEV_LOGIN_ENABLED=false`, `SESSION_DRIVER=database`, `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database`
- **Database:** `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT=3306`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- **Mail (SMTP — পাসওয়ার্ড রিসেট ও OTP-এর জন্য):** `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME="Scalenow Bd"`
- **AI Engine (লাইভ পাইলটের জন্য সক্রিয়):** `GEMINI_API_KEY` এবং/অথবা `ANTHROPIC_API_KEY` (Admin UI-এর `Settings -> AI Integration` থেকেও মডেল ও ক্রেডেনশিয়াল ম্যানেজ করা যাবে)
- **Messaging Channels:** `WHATSAPP_GRAPH_VERSION=v27.0` (Meta App ID, App Secret, Verify Token এবং Zernio API Key Admin UI-তে এনক্রিপ্টেড অবস্থায় সেভ হবে)
- **Storefront:** `STOREFRONT_DOMAIN=scalenowbd.com`, `STOREFRONT_SERVER_IP=151.158.44.86`, `STOREFRONT_CNAME_TARGET=scalenowbd.com`
- **গোপন ব্যাকআপ (অবশ্যই করবেন):** `.env` এবং বিশেষ করে `APP_KEY` একটি আলাদা নিরাপদ জায়গায় (অফলাইন এনক্রিপ্টেড ভল্ট / পাসওয়ার্ড ম্যানেজার) সংরক্ষণ করুন। `APP_KEY` হারালে ডেটাবেসে এনক্রিপ্টেড সব AI/Meta/WhatsApp/WooCommerce/Courier টোকেন ও 2FA সিক্রেট অপাঠ্য হয়ে যাবে।
- **Trusted Proxy নোট:** প্রোডাকশন সরাসরি cPanel-এ চলছে (Cloudflare ছাড়া), তাই `bootstrap/app.php`-এ কোনো `trustProxies` বসাবেন না। সরাসরি cPanel-এ `$middleware->trustProxies(at: '*')` বিপজ্জনক (যে কেউ `X-Forwarded-For` নকল করে rate limit এড়াতে পারে)। ভবিষ্যতে Cloudflare নিলে শুধু অফিসিয়াল Cloudflare IP রেঞ্জ env/config থেকে ট্রাস্ট করতে হবে।

## ধাপ ৪: কোড ডিপ্লয়, মেইনটেন্যান্স মোড, প্রি-মাইগ্রেট ব্যাকআপ ও বিল্ড
> প্রতিটি ডিপ্লয়ের শুরুতে `artisan down` দিন এবং `migrate --force`-এর ঠিক আগে নতুন `mysqldump` নিন।

```bash
cd /home/scalenow/skaleupbd   # প্রোডাকশন ডিরেক্টরি নিশ্চিত করে নিন

# ১. ডিপ্লয়ের আগে সাইট মেইনটেন্যান্স মোডে নেওয়া
[ -f artisan ] && /usr/local/bin/ea-php84 artisan down --retry=60 || true

# ২. কোড চেকআউট
git fetch origin --tags
git checkout v2.0.0-pilot-20261226

# ৩. PHP ও Node ডিপেন্ডেন্সি + প্রোডাকশন বিল্ড
composer install --no-dev --optimize-autoloader
export PATH="/home/scalenow/local/node22/bin:$PATH"
npm ci
npm run build

# ৪. ফাইল পারমিশন নিশ্চিত করা
chmod -R 775 storage bootstrap/cache
chmod 600 .env

# ৫. migrate-এর ঠিক আগে নতুন mysqldump (পরবর্তী প্রতিটি ডিপ্লয়ে বাধ্যতামূলক)
mkdir -p /home/scalenow/backups
mysqldump --single-transaction --defaults-extra-file=/home/scalenow/.my.cnf PROD_DB_NAME | gzip > /home/scalenow/backups/prod_pre_deploy_$(date +%Y%m%d_%H%M%S).sql.gz
chmod 600 /home/scalenow/backups/prod_pre_deploy_*.sql.gz

# ৬. ডেটাবেস মাইগ্রেশন ও প্রথম লঞ্চে শুধু মূল সিডার (ডেমো সিডার নয়!)
/usr/local/bin/ea-php84 artisan migrate --force
/usr/local/bin/ea-php84 artisan db:seed --class=SettingsSeeder --force

# ৭. নিরাপদে Platform Super Admin তৈরি (শুধু প্রথম লঞ্চে — shell history-তে পাসওয়ার্ড থাকবে না!)
read -rs -p "Enter Platform Admin password: " ADMIN_SEED_PASSWORD; echo
export ADMIN_SEED_PASSWORD
/usr/local/bin/ea-php84 artisan platform:create-admin --email="admin@scalenowbd.com" --name="Platform Owner" --no-interaction
unset ADMIN_SEED_PASSWORD

# ৮. স্টোরেজ লিংক, প্রোডাকশন ক্যাশ, AI Eval যাচাই, প্রিফ্লাইট ও সাইট চালু
/usr/local/bin/ea-php84 artisan storage:link
/usr/local/bin/ea-php84 artisan optimize:clear
/usr/local/bin/ea-php84 artisan config:cache
/usr/local/bin/ea-php84 artisan route:cache
/usr/local/bin/ea-php84 artisan view:cache
/usr/local/bin/ea-php84 artisan ai:eval --validate
/usr/local/bin/ea-php84 artisan app:preflight
/usr/local/bin/ea-php84 artisan up
```

## ধাপ ৫: ক্রন, কিউ ওয়ার্কার (AI ও চ্যানেল জবসহ) ও অফ-সার্ভার ব্যাকআপ
`routes/console.php:9` যাচাইকৃত: **`schedule:run` নিজেই প্রতি মিনিটে `queue:work --stop-when-empty --max-time=50 --tries=2` (`withoutOverlapping`), `ai:process-pending`, `ai:handoff-sla`, `ai:silence-audit`, `ai:purge-retention`, `whatsapp:health`, `ai-scheduler-heartbeat` ও WooCommerce/Courier/Ads সিঙ্ক চালায়**।
- **সুপারিশ:** cPanel-এ শিডিউলার ও কিউয়ের জন্য **শুধু একটিই ক্রন (`schedule:run`)** বসান — আলাদা ২য় `queue:work` ক্রন বসাবেন না (একই কিউতে দুই প্রসেস থাকলে বিরল ক্ষেত্রে ডাবল-রিপ্লাই বা ডাবল-SMS হতে পারে)।

```cron
# ১. Laravel Scheduler + Queue Worker + AI/Messaging Pipelines (একটাই ক্রন)
* * * * * cd /home/scalenow/skaleupbd && /usr/local/bin/ea-php84 artisan schedule:run >> /dev/null 2>&1

# ২. দৈনিক রাত ৩টায় ডেটাবেস + storage/app আপলোড ব্যাকআপ (১৪ দিনের পুরোনো অটো-ক্লিন)
0 3 * * * mkdir -p /home/scalenow/backups && mysqldump --single-transaction --defaults-extra-file=/home/scalenow/.my.cnf PROD_DB_NAME | gzip > /home/scalenow/backups/prod_db_$(date +\%Y\%m\%d_\%H\%M).sql.gz && tar -czf /home/scalenow/backups/prod_storage_$(date +\%Y\%m\%d).tar.gz -C /home/scalenow/skaleupbd storage/app && chmod 600 /home/scalenow/backups/prod_* && find /home/scalenow/backups -name "prod_db_*.sql.gz" -mtime +14 -delete && find /home/scalenow/backups -name "prod_storage_*.tar.gz" -mtime +14 -delete
```

- **প্রথম রাতের আগেই হাতে ব্যাকআপ যাচাই:**
  ```bash
  mysqldump --single-transaction --defaults-extra-file=/home/scalenow/.my.cnf PROD_DB_NAME | gzip > /home/scalenow/backups/manual_verify_$(date +%Y%m%d_%H%M).sql.gz
  chmod 600 /home/scalenow/backups/manual_verify_*.sql.gz
  ls -lh /home/scalenow/backups/manual_verify_*.sql.gz
  gunzip -t /home/scalenow/backups/manual_verify_*.sql.gz && echo "BACKUP GZIP OK"
  ```
- **সাপ্তাহিক অফ-সার্ভার ব্যাকআপ:** প্রতি সপ্তাহে অন্তত ১ বার সর্বশেষ `prod_db_*.sql.gz` ও `prod_storage_*.tar.gz` আলাদা পিসি/ক্লাউডে কপি করে রাখুন এবং মাসে ১ বার টেস্ট DB-তে রিস্টোর করে যাচাই করুন।

## ধাপ ৬: অ্যাডমিন প্রাথমিক সেটআপ — AI, মেসেজিং ও সব মডিউল লাইভ চালু করা (প্রথম ১৫ মিনিট)
1. **অ্যাকাউন্ট নিরাপত্তা:** `https://scalenowbd.com/admin/login`-এ লগইন করে প্রথমবার পাসওয়ার্ড বদলান ও 2FA (TOTP) চালু করুন।
2. **প্যাকেজ ও ম্যানুয়াল পেমেন্ট নম্বর:**
   - `Settings -> Platform Payment Gateway`: আসল প্ল্যাটফর্ম bKash ও Nagad ম্যানুয়াল পেমেন্ট নম্বর সেভ করুন।
   - `Settings -> Seller Packages & Pricing`: পাইলট প্যাকেজগুলোর দাম, পয়েন্ট, মেয়াদ ও ফিচার সেট করুন।
3. **AI Engine লাইভ কনফিগার (`Settings -> AI Integration`):**
   - আসল Gemini / Anthropic API কী ও মডেল সেভ করুন; `AI Enabled = ON`, `Force Legacy All = OFF` রাখুন।
   - `Test Connection` এবং `Test Message` (বাংলা/বাংলিশ প্রম্পট দিয়ে) চালিয়ে লাইভ উত্তর নিশ্চিত করুন।
   - পাইলট সেলারদের জন্য AI pipeline mode (`ai_first` বা `shadow`, এবং সেলারের ইনবক্সে `draft` বা `auto` মোড) ও দৈনিক LLM টোকেন/বাজেট লিমিট সেট করুন।
4. **মেসেজিং চ্যানেল ও ওয়েবহুক লাইভ কনফিগার (`Settings -> Meta App Webhook & Channels`):**
   - Meta App ID, App Secret (`meta.app_secret_enc`) ও Verify Token সেভ করুন এবং Meta Developer Console-এ প্রোডাকশন ওয়েবহুক URL-গুলো বসান:
     - Meta Webhook: `https://scalenowbd.com/api/webhooks/meta`
     - Meta Data Deletion: `https://scalenowbd.com/api/meta/data-deletion`
     - Meta Deauthorize: `https://scalenowbd.com/api/meta/deauthorize`
     - WhatsApp Direct (প্রতি সেলারের কানেকশনে অটো-জেনারেটেড): `https://scalenowbd.com/api/webhooks/whatsapp/{webhookKey}`
     - Zernio (TikTok / ট্রান্সপোর্ট চালু করলে): `https://scalenowbd.com/api/webhooks/zernio`
   - পাইলট সেলারদের জন্য `Settings -> Seller Menu Access`-এ `Messages`-সহ সব মডিউল **Visible (চালু)** রাখুন।
5. **SMS ও OTP (`Settings -> Platform Control Studio -> SMS & OTP`):** আসল `amarsms` বা `nishchit` ক্রেডেনশিয়াল ও `rate_paisa` সেট করুন (চাইলে `registration.verify_enabled` চালু করুন)।
6. এরপর [PRODUCTION_SMOKE_SCRIPT.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/docs/e2e/PRODUCTION_SMOKE_SCRIPT.md) চালিয়ে AI, মেসেজিং ও কোর ফ্লো সবকিছু যাচাই করুন।

## ধাপ ৭: জরুরি রোলব্যাক প্ল্যান (কোড + ডেটাবেস)
ডিপ্লয়ে কোনো অপ্রত্যাশিত সমস্যা হলে:
```bash
cd /home/scalenow/skaleupbd
/usr/local/bin/ea-php84 artisan down --retry=60
git checkout <PREVIOUS_TAG_OR_COMMIT>
composer install --no-dev --optimize-autoloader
export PATH="/home/scalenow/local/node22/bin:$PATH"
npm ci && npm run build

# মাইগ্রেশন রোলব্যাক বা ডেটা ফেরানো দরকার হলে ধাপ ৪-এর প্রি-ডিপ্লয় ব্যাকআপ থেকে রিস্টোর করুন:
# gunzip -c /home/scalenow/backups/prod_pre_deploy_YYYYMMDD_HHMMSS.sql.gz | mysql --defaults-extra-file=/home/scalenow/.my.cnf PROD_DB_NAME

/usr/local/bin/ea-php84 artisan optimize:clear
/usr/local/bin/ea-php84 artisan config:cache
/usr/local/bin/ea-php84 artisan route:cache
/usr/local/bin/ea-php84 artisan view:cache
/usr/local/bin/ea-php84 artisan up
```
