# Scalenow Bd — হটফিক্সের পর সিমুলেশনে E2E পুনরায় চালানোর নির্দেশিকা (`docs/e2e/RERUN.md`)

**সব Playwright স্পেক গিট রিপোজিটরিতে কমিটেড আছে (`e2e/` ফোল্ডার):**
- `e2e/step4-admin-setup.mjs` — অ্যাডমিন সেটআপ, প্যাকেজ, প্রাইসিং ও ১০ অ্যাডমিন পেজ
- `e2e/phase1-seller-onboarding.mjs`, `e2e/phase1-part2-complete.mjs`, `e2e/phase1-part3-storefront.mjs` — সেলার সাইনআপ, OTP, TrxID, অ্যাডমিন অ্যাপ্রুভাল, স্টোরফ্রন্ট পাবলিশ
- `e2e/phase2-customer-storefront.mjs`, `e2e/phase2-part2-complete.mjs`, `e2e/phase2-part3-unpub-takedown.mjs` — পাবলিক স্টোরফ্রন্ট, দাম টেম্পারিং, XSS, টেকডাউন
- `e2e/phase3a-orders-pos.mjs`, `e2e/phase3a-verify-fixes.mjs` — ড্যাশবোর্ড অর্ডার, ৩০ র‍্যাপিড অর্ডার, POS, ২-ট্যাব রেস, CSV BOM
- `e2e/phase3b-inventory-purchase.mjs` — ইনভেন্টরি, ভ্যারিয়েন্ট, কম্বো, ব্রাঞ্চ, সাপ্লায়ার ও পারচেজ
- `e2e/phase3d-finance-reports.mjs`, `e2e/preprod-item6-finance.mjs` — ফাইন্যান্স অ্যাকাউন্ট, ভয়েড, ট্রান্সফার, ক্লোজিং, কুরিয়ার ইনভয়েস আপলোড ও রিপোর্ট Oracle
- `e2e/phase3c-delivery.mjs` — Ready to Ship, কুরিয়ার, স্ক্যান ও কুরিয়ার লেজার
- `e2e/phase4-admin-security.mjs` — ১৬টি ক্রস-টেন্যান্ট IDOR, সিকিউরিটি হেডার, কুকি, SVG ৪২২, অ্যাডমিন `View-as-Seller`
- `e2e/phase3e-remaining-modules.mjs` — HRM, Work Inbox, Task, Marketing, Customers, Billing, Settings
- `e2e/phase5-woocommerce.mjs` — WooCommerce (`https://woosim.scalenowbd.com`) কানেক্ট ও সিঙ্ক
- `e2e/phase5b-messages-ads.mjs` — মেসেজিং ইনবক্স ও অ্যাড মডিউল স্মোক
- `e2e/preprod-item4-races.mjs`, `e2e/preprod-item4-sf-race.mjs` — শেষ ১ ইউনিটের কনকারেন্ট রেস টেস্ট

---

## ১. হটফিক্সের পর লোকাল টেস্ট (ডিপ্লয়ের আগে বাধ্যতামূলক)
```powershell
# ১. PHPUnit টার্গেটেড রিগ্রেশন (২১ টেস্ট, ২২৭ অ্যাসারশন)
& "C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe" artisan test `
  tests/Feature/CreatePlatformAdminCommandTest.php `
  tests/Feature/DevLoginTest.php `
  tests/Feature/Auth/RegistrationTest.php `
  tests/Feature/StorefrontPublicPhoneValidationTest.php `
  tests/Feature/OrderExportCsvSafetyTest.php `
  tests/Feature/OrderStockLockConcurrencyTest.php `
  tests/Feature/InventoryExportCsvSafetyTest.php `
  tests/Feature/Module18SettingsPlatformAdminLockdownTest.php

# ২. সব ৭টি JS ইউনিট টেস্ট (৪২ টেস্ট)
$jsTests = Get-ChildItem -Path "resources/js" -Recurse -Include "*.test.mjs" | ForEach-Object { $_.FullName }
node --test $jsTests

# ৩. AI Eval ভ্যালিডেশন ও প্রোডাকশন বিল্ড
& "C:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe" artisan ai:eval --validate
npm run build
```

---

## ২. সিমুলেশনে ডিপ্লয় ও Playwright স্মোক পুনরায় চালানো
```powershell
# ১. সিমুলেশনে কোড পুল ও ক্যাশ ক্লিয়ার (কখনো প্রোডাকশনে নয়!)
ssh scalenow@simulation.scalenowbd.com "cd /home/scalenow/simulation && git pull origin ui-redesign && /usr/local/bin/ea-php84 artisan optimize:clear && /usr/local/bin/ea-php84 artisan app:preflight"

# ২. প্রথমবার হলে e2e ডিপেন্ডেন্সি ইনস্টল
cd e2e
npm ci
npx playwright install chromium

# ৩. হটফিক্স অনুযায়ী সংশ্লিষ্ট স্পেক চালানো (সব পাসওয়ার্ড রিপোর বাইরে C:/Users/Abu Sufian/e2e-secrets.json-এ থাকে)
$env:E2E_BASE_URL = "https://simulation.scalenowbd.com"
$env:E2E_SECRETS_PATH = "C:/Users/Abu Sufian/e2e-secrets.json"

node phase4-admin-security.mjs         # নিরাপত্তা ও IDOR (প্রতিটি হটফিক্সে বাধ্যতামূলক)
node preprod-item4-races.mjs           # শেষ ১ ইউনিটের কনকারেন্ট স্টক রেস
node preprod-item6-finance.mjs         # ফাইন্যান্স ও কুরিয়ার ডাবল-সেটেলমেন্ট গার্ড
node phase3e-remaining-modules.mjs     # সব মডিউল স্মোক
node phase5b-messages-ads.mjs          # মেসেজিং ও অ্যাড স্মোক
```

> **সতর্কতা:** টাকা ও স্টকের স্পেকগুলো একসাথে সমান্তরালে চালাবেন না (এক এক করে চালান)। কখনো `E2E_BASE_URL` হিসেবে প্রোডাকশন URL (`https://scalenowbd.com`) দেবেন না।
