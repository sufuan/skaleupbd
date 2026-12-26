# E2E Fix Log (`docs/e2e/FIX_LOG.md`)

নিয়ম ১.৬ অনুযায়ী প্রতিটি ফিক্স এখানে লিপিবদ্ধ হবে: বাগ আইডি, গুরুত্ব, ব্যর্থ টেস্ট, ন্যূনতম পরিবর্তন, কমিট হ্যাশ এবং ভেরিফিকেশন।

| বাগ আইডি | গুরুত্ব | ধাপ/ফেজ | সমস্যা | ফিক্স ও নতুন টেস্ট | কমিট | অবস্থা |
|---|---|---|---|---|---|---|
| `OPEN-01` | P1 (মালিক অনুমোদিত) | ধাপ ১ | প্রোডাকশনে (`SIMULATION_MODE=false`) Platform Admin-এর `View-as-Seller` ব্লক হয়ে যেত, কিন্তু মালিকের নির্দেশ অনুযায়ী প্রোডাকশনেও Admin View-as-Seller চালু থাকতে হবে (অন্য সব cross-panel রুট ৪0৩ রেখে) | `ShopContext`, `ViewAsController`, `ViewAsReadOnly`, `RouteRegistry`, `Sellers.jsx`, `SellerDetail.jsx`, `PlatformDynamicSettings.jsx` আপডেট + `Module18SettingsPlatformAdminLockdownTest` (৪/৪ পাস) | `8c96b9a` | DONE |
| `STEP1-ADMIN` | P1 (প্রয়োজনীয় টুল) | ধাপ ১ | ডেমো সিডার ছাড়া নিরাপদে Platform Super Admin তৈরির Artisan কমান্ড ছিল না | `app/Console/Commands/CreatePlatformAdminCommand.php` (`platform:create-admin`), `config/app.php` (`admin_seed_password`, `dev_login_enabled`), `tests/Feature/CreatePlatformAdminCommandTest.php` (২/২ পাস) | `88af878` | DONE |
| `STEP2-LOGIN` | P0 (নিরাপত্তা ও লগইন পরিষ্কার) | ধাপ ২ | লগইন পেজে `"Login as Admin"` ও `"Login as Seller"` ডেমো বাটন ছিল এবং `/dev-login/{role}` সিমুলেশন ও ফ্ল্যাগ ছাড়াই লোকালে চালু ছিল | `Login.jsx` থেকে ডেমো বাটন দুটি অপসারণ; `routes/web.php`-এ `/dev-login/{role}` শুধু `APP_ENV=local` + `DEV_LOGIN_ENABLED=true` + `localhost`/`127.0.0.1`-এ সীমাবদ্ধ (সিমুলেশন ও প্রোডাকশনে সর্বদা `404`); `DevLoginTest` (৪/৪ পাস) + আগে-পরে ৪ জোড়া স্ক্রিনশট | `3a0eab1` | DONE |
