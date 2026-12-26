# Scalenow Bd — প্রোডাকশন ডিপ্লয় প্ল্যান (`PRODUCTION_DEPLOY_PLAN.md`)

**হালনাগাদ:** ২০২৬-১২-২৬ (প্রি-প্রোডাকশন ১৫-দফা চূড়ান্ত যাচাই শেষে আপডেটকৃত)  
**লক্ষ্য ডোমেইন:** `https://scalenowbd.com` (মালিক নিজে চালাবেন — এজেন্ট প্রোডাকশনে কোনো কমান্ড চালায়নি)  
**রিলিজ ব্রাঞ্চ ও ট্যাগ:** মালিকের অনুমোদনকৃত চূড়ান্ত কমিট থেকে `v2.0.0-pilot-20261226`

> **জরুরি নীতি:** সিমুলেশন ডেটাবেস (`scalenow_scalenow_sim`) কখনোই প্রোডাকশনে কপি করবেন না। প্রোডাকশনে শুধু যাচাইকৃত কোড যাবে এবং নতুন খালি ডেটাবেসে `migrate` ও মূল `SettingsSeeder` বসবে।

---

## ধাপ ১: রিলিজ ট্যাগ তৈরি (মালিকের অনুমোদনের পর লোকাল পিসিতে)
```bash
git checkout ui-redesign
git pull origin ui-redesign
git tag -a v2.0.0-pilot-20261226 -m "Scalenow Bd Pilot Production Release (E2E + Pre-Prod verified)"
git push origin v2.0.0-pilot-20261226
```

## ধাপ ২: প্রোডাকশন ব্যাকআপ ও নতুন খালি ডেটাবেস প্রস্তুতি
1. পুরোনো ভার্সন ১-এর ডেটাবেস যদি রাখতে চান, তবে ওয়েব রুটের বাইরে ব্যাকআপ নিন:
   ```bash
   mkdir -p /home/scalenow/backups
   mysqldump --single-transaction -u PROD_OLD_USER -p PROD_OLD_DB | gzip > /home/scalenow/backups/prod_v1_archive_$(date +%Y%m%d_%H%M%S).sql.gz
   chmod 600 /home/scalenow/backups/prod_v1_archive_*.sql.gz
   ```
2. cPanel -> **MySQL Databases**-এ প্রোডাকশনের জন্য নতুন খালি ডেটাবেস ও ইউজার তৈরি করুন এবং `ALL PRIVILEGES` দিন।
3. **DNS ও Wildcard SSL (স্টোরফ্রন্ট সাবডোমেইনের জন্য):**
   - DNS-এ `*.scalenowbd.com` -> A রেকর্ড (`151.158.44.86`) সেট করুন।
   - cPanel -> **Domains** -> `*.scalenowbd.com` ওয়াইল্ডকার্ড সাবডোমেইনের DocumentRoot প্রোডাকশনের `public/` ফোল্ডারে পয়েন্ট করুন।
   - Wildcard SSL (Cloudflare Full Strict বা cPanel AutoSSL/Let's Encrypt Wildcard) চালু করুন।

## ধাপ ৩: প্রোডাকশন `.env` সম্পূর্ণ কী তালিকা (মান কখনো গিটে নয়)
প্রোডাকশন `.env`-এ নিচের প্রতিটি কী সঠিকভাবে সেট করুন (`app/` ও `routes/`-এ কোনো সরাসরি `env()` কল নেই, সব `config/` থেকে আসে — তাই `config:cache` নিরাপদ):
- **Core:** `APP_NAME="Scalenow Bd"`, `APP_ENV=production`, `APP_KEY` (শক্তিশালী ইউনিক কী, কখনো বদলাবেন না), `APP_DEBUG=false`, `APP_URL=https://scalenowbd.com`, `APP_TIMEZONE=Asia/Dhaka`
- **Security & Flags:** `SIMULATION_MODE=false`, `DEV_LOGIN_ENABLED=false`, `SESSION_DRIVER=database`, `SESSION_SECURE_COOKIE=true`, `SESSION_HTTP_ONLY=true`, `SESSION_SAME_SITE=lax`, `CACHE_STORE=database`, `QUEUE_CONNECTION=database`
- **Database:** `DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT=3306`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- **Mail (আসল ইমেইল OTP ও পাসওয়ার্ড রিসেটের জন্য):** `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME="Scalenow Bd"`
- **Storefront:** `STOREFRONT_DOMAIN=scalenowbd.com`, `STOREFRONT_SERVER_IP=151.158.44.86`, `STOREFRONT_CNAME_TARGET=scalenowbd.com`
- **AI (প্রথম সপ্তাহে বন্ধ রাখলে খালি রাখা যাবে):** `GEMINI_API_KEY` বা `ANTHROPIC_API_KEY` (Admin UI থেকেও সেট/বন্ধ করা যায়)
- **দ্রষ্টব্য (Trusted Proxy / HTTPS):** Cloudflare বা রিভার্স প্রক্সির পেছনে চললে `ForceHttps` এবং `X-Forwarded-Proto` সঠিক থাকার জন্য `bootstrap/app.php`-এ `$middleware->trustProxies(at: '*')` বা Cloudflare IP তালিকা নিশ্চিত করতে হবে (সরাসরি cPanel Apache/LiteSpeed HTTPS-এ অতিরিক্ত প্রক্সি ছাড়াই চলে)।

## ধাপ ৪: কোড ডিপ্লয়, বিল্ড, ক্যাশ ও মাইগ্রেশন (প্রোডাকশন সার্ভারে)
```bash
cd /home/scalenow/skaleupbd   # প্রোডাকশন ডিরেক্টরি নিশ্চিত করে নিন
git fetch origin --tags
git checkout v2.0.0-pilot-20261226

# PHP ও Node ডিপেন্ডেন্সি + প্রোডাকশন বিল্ড
composer install --no-dev --optimize-autoloader
export PATH="/home/scalenow/local/node22/bin:$PATH"
npm ci
npm run build

# ফাইল পারমিশন নিশ্চিত করা
chmod -R 775 storage bootstrap/cache
chmod 600 .env

# ডেটাবেস মাইগ্রেশন ও শুধু মূল সিডার (ডেমো সিডার নয়!)
/usr/local/bin/ea-php84 artisan migrate --force
/usr/local/bin/ea-php84 artisan db:seed --class=SettingsSeeder --force

# নিরাপদে Platform Super Admin তৈরি (পাসওয়ার্ড env থেকে, প্রিন্ট হবে না)
ADMIN_SEED_PASSWORD='STRONG_UNIQUE_PASSWORD_HERE' /usr/local/bin/ea-php84 artisan platform:create-admin --email="admin@scalenowbd.com" --name="Platform Owner" --no-interaction

# স্টোরেজ লিংক, প্রোডাকশন ক্যাশ ও প্রিফ্লাইট যাচাই
/usr/local/bin/ea-php84 artisan storage:link
/usr/local/bin/ea-php84 artisan config:cache
/usr/local/bin/ea-php84 artisan route:cache
/usr/local/bin/ea-php84 artisan view:cache
/usr/local/bin/ea-php84 artisan app:preflight
```

## ধাপ ৫: ক্রন, কিউ ওয়ার্কার ও দৈনিক ব্যাকআপ ক্রন (cPanel Cron Jobs)
নিচের ৩টি ক্রন জব সেট করুন:
```cron
# ১. Laravel Scheduler (প্রতি মিনিটে; এর ভেতর queue:work, WooCommerce sweep ও মেইনটেন্যান্স চলে)
* * * * * cd /home/scalenow/skaleupbd && /usr/local/bin/ea-php84 artisan schedule:run >> /dev/null 2>&1

# ২. ডেডিকেটেড Queue Worker (flock দিয়ে ডাবল প্রসেস রোধ)
* * * * * /usr/bin/flock -n /tmp/scalenow_prod_queue.lock /usr/local/bin/ea-php84 /home/scalenow/skaleupbd/artisan queue:work --stop-when-empty --max-time=55 --tries=3 >> /dev/null 2>&1

# ৩. দৈনিক রাত ৩টায় এনক্রিপ্টেড-পারমিশন ডেটাবেস ব্যাকআপ (১৪ দিনের পুরোনো অটো-ক্লিন)
0 3 * * * mkdir -p /home/scalenow/backups && mysqldump --single-transaction --defaults-extra-file=/home/scalenow/.my.cnf PROD_DB_NAME | gzip > /home/scalenow/backups/prod_$(date +\%Y\%m\%d_\%H\%M).sql.gz && chmod 600 /home/scalenow/backups/prod_*.sql.gz && find /home/scalenow/backups -name "prod_*.sql.gz" -mtime +14 -delete
```
- **সাপ্তাহিক ব্যাকআপ পুনরুদ্ধার পরীক্ষা:** সপ্তাহে ১ বার সর্বশেষ `.sql.gz` ফাইল `gunzip -t` দিয়ে যাচাই করুন এবং মাসে ১ বার একটি অস্থায়ী টেস্ট ডেটাবেসে রিস্টোর করে টেবিল সংখ্যা মিলিয়ে নিন।

## ধাপ ৬: অ্যাডমিন প্রাথমিক সেটআপ ও প্রথম সপ্তাহের সিকিউরিটি (লঞ্চের প্রথম ১০ মিনিট)
1. `https://scalenowbd.com/admin/login`-এ লগইন করে প্রথমবার পাসওয়ার্ড বদলান ও 2FA (TOTP) চালু করুন।
2. `Settings -> Platform Payment Gateway`: আসল প্ল্যাটফর্ম bKash ও Nagad ম্যানুয়াল পেমেন্ট নম্বর সেভ করুন।
3. `Settings -> Seller Packages & Pricing`: আসল পাইলট প্যাকেজগুলোর দাম, পয়েন্ট, মেয়াদ ও ফিচার সেট করুন।
4. **প্রথম সপ্তাহে মেসেজিং/AI বন্ধ রাখতে চাইলে:** `Settings -> Seller Menu Access`-এ `Messages` মেনু হাইড করুন এবং `Settings -> AI Integration`-এ `AI Enabled = OFF` / `Force Legacy` রাখুন।
5. [PRODUCTION_SMOKE_SCRIPT.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/docs/e2e/PRODUCTION_SMOKE_SCRIPT.md) চালিয়ে ৩০ মিনিটে সবকিছু যাচাই করুন।

## ধাপ ৭: জরুরি রোলব্যাক প্ল্যান
ডিপ্লয়ে কোনো অপ্রত্যাশিত সমস্যা হলে:
```bash
cd /home/scalenow/skaleupbd
/usr/local/bin/ea-php84 artisan down --retry=60
git checkout <PREVIOUS_TAG_OR_COMMIT>
composer install --no-dev --optimize-autoloader
/usr/local/bin/ea-php84 artisan optimize:clear
/usr/local/bin/ea-php84 artisan config:cache
/usr/local/bin/ea-php84 artisan route:cache
/usr/local/bin/ea-php84 artisan view:cache
/usr/local/bin/ea-php84 artisan up
```
- ডেটাবেস রোলব্যাক দরকার হলে `prod_v1_archive_*.sql.gz` (বা সর্বশেষ রাতের `prod_*.sql.gz`) থেকে `gunzip -c <backup>.sql.gz | mysql -u USER -p PROD_DB` দিয়ে পুনরুদ্ধার করুন।
