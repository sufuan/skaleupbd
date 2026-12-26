# Scalenow Bd — প্রোডাকশন ডিপ্লয় প্ল্যান (`PRODUCTION_DEPLOY_PLAN.md`)

**লক্ষ্য ডোমেইন:** `https://scalenowbd.com` (মালিক নিজে চালাবেন — এজেন্ট প্রোডাকশনে কোনো কমান্ড চালায়নি)  
**রিলিজ ব্রাঞ্চ ও ট্যাগ:** `ui-redesign` থেকে রিলিজ ট্যাগ `v2.0.0-pilot-20261226`

> **জরুরি নীতি:** সিমুলেশন ডেটাবেস (`scalenow_scalenow_sim`) কখনোই প্রোডাকশনে কপি করবেন না। প্রোডাকশনে শুধু যাচাইকৃত কোড যাবে এবং নতুন ডেটাবেসে `migrate` ও মূল সিডার বসবে।

---

## ধাপ ১: রিলিজ ট্যাগ তৈরি (লোকাল পিসিতে)
```bash
git checkout ui-redesign
git pull origin ui-redesign
git tag -a v2.0.0-pilot-20261226 -m "Scalenow Bd Pilot Production Release (E2E verified)"
git push origin v2.0.0-pilot-20261226
```

## ধাপ ২: প্রোডাকশন ব্যাকআপ (পুরোনো ভার্সন ১ নিরাপদে সরানো)
1. cPanel -> phpMyAdmin / SSH থেকে পুরোনো ডেটাবেস (যদি রাখার দরকার থাকে) ওয়েব রুটের বাইরে `/home/scalenow/backups/`-এ ব্যাকআপ নিন (`chmod 600`)।
2. cPanel -> MySQL Databases-এ প্রোডাকশনের জন্য নতুন খালি ডেটাবেস ও ইউজার তৈরি করুন (অথবা পুরোনো খালি ডেটাবেস প্রস্তুত করুন)।

## ধাপ ৩: প্রোডাকশন `.env` যাচাই (অতি গুরুত্বপূর্ণ)
প্রোডাকশন `.env`-এ নিচের মানগুলো নিশ্চিত করুন (কখনোই সিমুলেশনের `.env` কপি করবেন না):
- `APP_NAME="Scalenow Bd"`
- `APP_ENV=production`
- `APP_DEBUG=false`
- `APP_URL=https://scalenowbd.com`
- `APP_TIMEZONE=Asia/Dhaka`
- `SIMULATION_MODE=false`
- `DEV_LOGIN_ENABLED=false`
- `SESSION_SECURE_COOKIE=true`
- `SESSION_HTTP_ONLY=true`
- `SESSION_SAME_SITE=lax`
- `QUEUE_CONNECTION=database`
- `MAIL_MAILER=smtp` (আসল SMTP হোস্ট/ইউজার/পাসওয়ার্ড)
- `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` (নতুন প্রোডাকশন ডেটাবেস)

## ধাপ ৪: কোড ডিপ্লয়, বিল্ড ও মাইগ্রেশন (প্রোডাকশন সার্ভারে)
```bash
cd /home/scalenow/skaleupbd   # প্রোডাকশন ডিরেক্টরি নিশ্চিত করে নিন
git fetch origin --tags
git checkout v2.0.0-pilot-20261226

# PHP ও Node ডিপেন্ডেন্সি + প্রোডাকশন বিল্ড
composer install --no-dev --optimize-autoloader
export PATH="/home/scalenow/local/node22/bin:$PATH"
npm ci
npm run build

# ডেটাবেস মাইগ্রেশন ও শুধু মূল সিডার (ডেমো সিডার নয়!)
/usr/local/bin/ea-php84 artisan migrate --force
/usr/local/bin/ea-php84 artisan db:seed --class=SettingsSeeder --force

# নিরাপদে Platform Super Admin তৈরি (পাসওয়ার্ড env থেকে, প্রিন্ট হবে না)
ADMIN_SEED_PASSWORD='STRONG_UNIQUE_PASSWORD_HERE' /usr/local/bin/ea-php84 artisan platform:create-admin --email="admin@scalenowbd.com" --name="Platform Owner" --no-interaction

# স্টোরেজ লিংক ও ক্যাশ অপ্টিমাইজ
/usr/local/bin/ea-php84 artisan storage:link
/usr/local/bin/ea-php84 artisan optimize
/usr/local/bin/ea-php84 artisan app:preflight
```

## ধাপ ৫: ক্রন ও কিউ ওয়ার্কার নিশ্চিত করা (cPanel Cron Jobs)
নিচের দুটি ক্রন জব প্রোডাকশন ডিরেক্টরির দিকে পয়েন্ট করছে কি না যাচাই করুন:
1. `* * * * * cd /home/scalenow/skaleupbd && /usr/local/bin/ea-php84 artisan schedule:run >> /dev/null 2>&1`
2. `* * * * * flock -n /tmp/scalenow_prod_queue.lock /usr/local/bin/ea-php84 /home/scalenow/skaleupbd/artisan queue:work --stop-when-empty --max-time=55 --tries=3 >> /dev/null 2>&1`

## ধাপ ৬: অ্যাডমিন প্রাথমিক সেটআপ (লঞ্চের প্রথম ১০ মিনিট)
1. `https://scalenowbd.com/admin/login`-এ লগইন করে প্রথমবার পাসওয়ার্ড বদলে নিন এবং 2FA (TOTP) চালু করুন।
2. `Settings -> Platform Payment Gateway`: আসল প্ল্যাটফর্ম bKash ও Nagad ম্যানুয়াল পেমেন্ট নম্বর ও নির্দেশনা সেভ করুন।
3. `Settings -> Seller Packages & Pricing`: আসল পাইলট প্যাকেজগুলোর দাম, পয়েন্ট, মেয়াদ ও ফিচার সেট করুন।
4. `Settings -> Meta App Webhook & Channels` (মেসেজিং চালু করতে চাইলে): আসল Meta App ID ও App Secret সেট করুন যাতে `/api/meta/data-deletion` ও মেসেজিং ওয়েবহুক সক্রিয় হয়।
5. প্রথম ৩০ মিনিটের স্মোক টেস্ট ([PRODUCTION_SMOKE_SCRIPT.md](file:///c:/laragon/www/scalenowbd_latest/scalenowbd/docs/e2e/PRODUCTION_SMOKE_SCRIPT.md)) চালান।

## রোলব্যাক প্ল্যান
- ডিপ্লয়ে কোনো অপ্রত্যাশিত সমস্যা হলে: `php artisan down` -> আগের git ট্যাগ/ডিরেক্টরি ব্যাকআপে ফেরা -> `php artisan optimize:clear` -> `php artisan up`।
