# Scalenow Bd — প্রোডাকশন ডিপ্লয় প্ল্যান (`PRODUCTION_DEPLOY_PLAN.md`)

**হালনাগাদ:** ২০২৬-১২-২৬ (প্রি-প্রোডাকশন হটফিক্স ব্যাচ ও মালিকের ৮টি সংশোধনসহ চূড়ান্ত সংস্করণ)  
**লক্ষ্য ডোমেইন:** `https://scalenowbd.com` (মালিক নিজে চালাবেন — এজেন্ট প্রোডাকশনে কোনো কমান্ড চালায়নি)  
**রিলিজ ব্রাঞ্চ ও ট্যাগ:** সিমুলেশনে পুনঃপরীক্ষিত চূড়ান্ত কমিটে মালিকের অনুমোদনের পর `v2.0.0-pilot-20261226`

> **জরুরি নীতি:** সিমুলেশন ডেটাবেস (`scalenow_scalenow_sim`) কখনোই প্রোডাকশনে কপি করবেন না। প্রোডাকশনে শুধু যাচাইকৃত কোড যাবে এবং নতুন খালি ডেটাবেসে `migrate` ও মূল `SettingsSeeder` বসবে।

---

## ধাপ ১: রিলিজ ট্যাগ তৈরি (মালিকের অনুমোদনের পর লোকাল পিসিতে)
```bash
git checkout ui-redesign
git pull origin ui-redesign
git tag -a v2.0.0-pilot-20261226 -m "Scalenow Bd Pilot Production Release (E2E + Pre-Prod hotfix verified)"
git push origin v2.0.0-pilot-20261226
```

## ধাপ ২: প্রোডাকশন ব্যাকআপ প্রস্তুতি, `~/.my.cnf` ও নতুন খালি ডেটাবেস
1. পুরোনো ভার্সন ১-এর ডেটাবেস যদি সংরক্ষণ করতে চান, তবে ওয়েব রুটের বাইরে ব্যাকআপ নিন:
   ```bash
   mkdir -p /home/scalenow/backups
   mysqldump --single-transaction -u PROD_OLD_USER -p PROD_OLD_DB | gzip > /home/scalenow/backups/prod_v1_archive_$(date +%Y%m%d_%H%M%S).sql.gz
   chmod 600 /home/scalenow/backups/prod_v1_archive_*.sql.gz
   ```
2. cPanel -> **MySQL Databases**-এ প্রোডাকশনের জন্য নতুন খালি ডেটাবেস ও ইউজার তৈরি করুন এবং `ALL PRIVILEGES` দিন।
3. **ব্যাকআপ ক্রনের জন্য `~/.my.cnf` তৈরি (অবশ্যই `chmod 600`, না থাকলে রাতের ক্রন নীরবে ব্যর্থ হবে):**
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

## ধাপ ৩: প্রোডাকশন `.env` সম্পূর্ণ কী তালিকা ও `APP_KEY` সংরক্ষণ
প্রোডাকশন `.env`-এ নিচের প্রতিটি কী সঠিকভাবে সেট করুন (`app/` ও `routes/`-এ `config/`-এর বাইরে `0`টি `env()` কল আছে — তাই `config:cache` ১০০% নিরাপদ):
- **Core:** `APP_NAME="Scalenow Bd"`, `APP_ENV=production`, `APP_KEY` (শক্তিশালী ইউনিক কী, কখনো বদলাবেন না), `APP_DEBUG=false`, `APP_URL=https://scalenowbd.com`, `APP_TIMEZONE=Asia/Dhaka`
- **Security & Flags:** `SIMULATION_MODE=false`, `DEV_LOGIN_ENABLED=false`, `SESSION_DRIVER=database`, `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database`
- **Database:** `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT=3306`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- **Mail (আসল ইমেইল পাসওয়ার্ড রিসেট ও OTP-এর জন্য):** `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME="Scalenow Bd"`
- **Storefront:** `STOREFRONT_DOMAIN=scalenowbd.com`, `STOREFRONT_SERVER_IP=151.158.44.86`, `STOREFRONT_CNAME_TARGET=scalenowbd.com`
- **AI (প্রথম সপ্তাহে বন্ধ রাখলে খালি রাখা যাবে):** `GEMINI_API_KEY` বা `ANTHROPIC_API_KEY` (Admin UI থেকেও সেট/বন্ধ করা যায়)
- **গোপন ব্যাকআপ (অবশ্যই করবেন):** `.env` এবং বিশেষ করে `APP_KEY` একটি আলাদা নিরাপদ জায়গায় (অফলাইন এনক্রিপ্টেড ভল্ট / পাসওয়ার্ড ম্যানেজার) সংরক্ষণ করুন। `APP_KEY` হারালে ডেটাবেসে সংরক্ষিত সব এনক্রিপ্টেড টোকেন, কুরিয়ার/WooCommerce ক্রেডেনশিয়াল ও 2FA সিক্রেট স্থায়ীভাবে অপাঠ্য হয়ে যাবে।
- **Trusted Proxy নোট (গুরুত্বপূর্ণ):** প্রোডাকশন সরাসরি cPanel-এ চলছে (Cloudflare-এর পেছনে নয়), তাই `bootstrap/app.php`-এ কোনো `trustProxies` বসানো হয়নি এবং বসাবেন না। সরাসরি cPanel-এ `$middleware->trustProxies(at: '*')` দেওয়া **বিপজ্জনক**, কারণ যে কেউ `X-Forwarded-For` হেডার নকল করে rate limit এড়াতে পারবে। ভবিষ্যতে Cloudflare চালু করলে শুধু অফিসিয়াল Cloudflare IP রেঞ্জ কনফিগ/env থেকে ট্রাস্ট করতে হবে (কখনো `'*'` নয়)।

## ধাপ ৪: কোড ডিপ্লয়, মেইনটেন্যান্স মোড, প্রি-মাইগ্রেট ব্যাকআপ ও বিল্ড
> **মেইনটেন্যান্স মোড ও ব্যাকআপ নিয়ম:** প্রতিটি ডিপ্লয়ের শুরুতে `artisan down` দিন এবং `migrate --force`-এর ঠিক আগে নতুন `mysqldump` নিন, যাতে বিল্ড/মাইগ্রেশন চলাকালে সাইট আধা-ভাঙা না থাকে এবং রোলব্যাকে ডেটা ফেরত আনা যায়।

```bash
cd /home/scalenow/skaleupbd   # প্রোডাকশন ডিরেক্টরি নিশ্চিত করে নিন

# ১. ডিপ্লয়ের আগে সাইট মেইনটেন্যান্স মোডে নেওয়া (প্রথম ইনস্টলের পর প্রতি ডিপ্লয়ে)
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

# ৮. স্টোরেজ লিংক, প্রোডাকশন ক্যাশ, প্রিফ্লাইট ও সাইট চালু
/usr/local/bin/ea-php84 artisan storage:link
/usr/local/bin/ea-php84 artisan optimize:clear
/usr/local/bin/ea-php84 artisan config:cache
/usr/local/bin/ea-php84 artisan route:cache
/usr/local/bin/ea-php84 artisan view:cache
/usr/local/bin/ea-php84 artisan app:preflight
/usr/local/bin/ea-php84 artisan up
```

## ধাপ ৫: ক্রন, কিউ ওয়ার্কার ও অফ-সার্ভার ব্যাকআপ (cPanel Cron Jobs)

### কিউ ওয়ার্কার যাচাই (`routes/console.php:9`)
`routes/console.php` যাচাই করে দেখা গেছে যে **`schedule:run` নিজেই প্রতি মিনিটে `queue:work --stop-when-empty --max-time=50 --tries=2` চালায় `->withoutOverlapping()` সহ**। তাই আলাদা করে দ্বিতীয় কোনো `queue:work` ক্রন বসালে একই `database` কিউতে দুই প্রসেস একসাথে চলে বিরল ক্ষেত্রে ডাবল-সেন্ড হতে পারে।
- **সুপারিশ:** cPanel-এ কিউ ও শিডিউলারের জন্য **শুধু একটিই ক্রন (`schedule:run`)** বসান — আলাদা `queue:work` ক্রন বসাবেন না।

```cron
# ১. Laravel Scheduler + Queue Worker (একটাই ক্রন; routes/console.php-তে withoutOverlapping() সহ queue:work যুক্ত আছে)
* * * * * cd /home/scalenow/skaleupbd && /usr/local/bin/ea-php84 artisan schedule:run >> /dev/null 2>&1

# ২. দৈনিক রাত ৩টায় ডেটাবেস + storage/app আপলোড ব্যাকআপ (১৪ দিনের পুরোনো অটো-ক্লিন)
0 3 * * * mkdir -p /home/scalenow/backups && mysqldump --single-transaction --defaults-extra-file=/home/scalenow/.my.cnf PROD_DB_NAME | gzip > /home/scalenow/backups/prod_db_$(date +\%Y\%m\%d_\%H\%M).sql.gz && tar -czf /home/scalenow/backups/prod_storage_$(date +\%Y\%m\%d).tar.gz -C /home/scalenow/skaleupbd storage/app && chmod 600 /home/scalenow/backups/prod_* && find /home/scalenow/backups -name "prod_db_*.sql.gz" -mtime +14 -delete && find /home/scalenow/backups -name "prod_storage_*.tar.gz" -mtime +14 -delete
```

- **প্রথম রাতের আগেই হাতে ব্যাকআপ যাচাই (বাধ্যতামূলক):** ক্রন সেট করার পরপরই একবার হাতে চালিয়ে দেখুন `~/.my.cnf` কাজ করছে ও নন-জিরো ব্যাকআপ তৈরি হচ্ছে:
  ```bash
  mysqldump --single-transaction --defaults-extra-file=/home/scalenow/.my.cnf PROD_DB_NAME | gzip > /home/scalenow/backups/manual_verify_$(date +%Y%m%d_%H%M).sql.gz
  chmod 600 /home/scalenow/backups/manual_verify_*.sql.gz
  ls -lh /home/scalenow/backups/manual_verify_*.sql.gz
  gunzip -t /home/scalenow/backups/manual_verify_*.sql.gz && echo "BACKUP GZIP OK"
  ```
- **সাপ্তাহিক অফ-সার্ভার ব্যাকআপ (সার্ভার নষ্ট হলেও সুরক্ষা):** একই সার্ভারে ব্যাকআপ থাকলে সার্ভার গেলে ব্যাকআপও যাবে। প্রতি সপ্তাহে অন্তত ১ বার সর্বশেষ `prod_db_*.sql.gz` ও `prod_storage_*.tar.gz` আপনার লোকাল কম্পিউটার বা আলাদা ক্লাউড স্টোরেজে (`scp`/`rsync`/Google Drive/S3) ডাউনলোড করে রাখুন। মাসে ১ বার একটি টেস্ট ডেটাবেসে রিস্টোর করে টেবিল সংখ্যা যাচাই করুন।

## ধাপ ৬: অ্যাডমিন প্রাথমিক সেটআপ ও প্রথম সপ্তাহের সিকিউরিটি (লঞ্চের প্রথম ১০ মিনিট)
1. `https://scalenowbd.com/admin/login`-এ লগইন করে প্রথমবার পাসওয়ার্ড বদলান ও 2FA (TOTP) চালু করুন।
2. `Settings -> Platform Payment Gateway`: আসল প্ল্যাটফর্ম bKash ও Nagad ম্যানুয়াল পেমেন্ট নম্বর সেভ করুন।
3. `Settings -> Seller Packages & Pricing`: আসল পাইলট প্যাকেজগুলোর দাম, পয়েন্ট, মেয়াদ ও ফিচার সেট করুন।
4. **প্রথম সপ্তাহে মেসেজিং/AI বন্ধ রাখতে চাইলে:** `Settings -> Seller Menu Access`-এ `Messages` মেনু হাইড করুন এবং `Settings -> AI Integration`-এ `AI Enabled = OFF` / `Force Legacy` রাখুন। (দ্রষ্টব্য: `Messages` হাইড করলে `/messages/*` `403` হয়; সেলার Settings-এর AI ট্যাবও বন্ধ রাখতে চাইলে ধাপ ৪-এর প্রস্তাবিত ছোট কোড গার্ড অনুমোদন করতে পারেন।)
5. [PRODUCTION_SMOKE_SCRIPT.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/docs/e2e/PRODUCTION_SMOKE_SCRIPT.md) চালিয়ে ৩০ মিনিটে সবকিছু যাচাই করুন।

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
