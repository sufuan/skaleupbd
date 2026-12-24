# Scalenow Bd — Top 25 Quick Wins (সবচেয়ে কম ঝুঁকিতে সবচেয়ে বড় উন্নতি)

1. `InventoryController.php:943` — `storeRemoteImage()`-কে `SafeHttp` দিয়ে র‍্যাপ করা (`Q4-001`, **P0**)।
2. `routes/web.php:837-859` — বাকি ৯টি public webhook রাউটে `throttle:120,1` যোগ করা (`Q4-002`)।
3. `PhoneHost.jsx` / `phone.js:306` — Call Center প্যাক/সিট না থাকলে `startPendingPoll()` বন্ধ রাখা (`Q7-002`)।
4. `resources/views/app.blade.php:27` — `Hind Siliguri` বাংলা গুগল ফন্ট যোগ করা (`Q0-003`)।
5. `routes/console.php:7,10-12,14-16` — ৭টি কমান্ডে `->withoutOverlapping()` যোগ করা (`Q2-007`)।
6. `bootstrap/app.php` — Security Headers মিডলওয়্যার (`X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`, প্রোডাকশনে `HSTS`) (`Q4-005`)।
7. `resources/js/Pages/Orders/orderHelpers.test.mjs:100` — stale test assertion `null` অনুযায়ী আপডেট (`Q0-001`)।
8. `app/Http/Controllers/FinanceController.php:86` — `!$canSee` হলে `accountsPayload($biz)` একবারই কল করা (`Q3-002`)।
9. `app/Http/Controllers/FinanceController.php:121-125` — SQL subquery/aggregation দিয়ে stale payout হিসাব (`Q3-003`)।
10. `resources/js/Pages/Messages/Inbox.jsx:815` — পোলিং `3500ms` → `8000ms` (ট্যাব hidden থাকলে পজ)।
11. `resources/js/Pages/Settings/Index.jsx:199-231` — অব্যবহৃত ডুপ্লিকেট `SELLER_CATALOG` ও `PLATFORM_CATALOG` মুছে ফেলা (`Q1-003`)।
12. `resources/js/Pages/Storefront/partials/*` — ৫টি ফাইলের `xsrf()`/`call()` একটি `apiClient.js`-এ আনা (`Q1-002`)।
13. `resources/js/Components/` — ৭টি অব্যবহৃত Breeze কম্পোনেন্ট মুছে ফেলা (`Q1-004`)।
14. `resources/js/Components/PhoneHost.jsx` — `JsSIP` ও `PhoneHost` lazy-load (`AppLayout.js` 359 kB থেকে অনেক কমবে)।
15. `app/Services/PlatformDynamicSettings.php:254-255` — সরাসরি `env()` বাদ দিয়ে শুধু `config('services.gemini.key')` ব্যবহার (`Q2-008`)।
16. `PlatformDynamicSettings.jsx` — stored-only ফর্মগুলোর উপরে পরিষ্কার ব্যাজ: `"এখনো সক্রিয় নয় (শুধু সংরক্ষিত হয়)"` (`Q2-004`)।
17. `resources/js/Pages/Inventory/Products.jsx:722` — `dangerouslySetInnerHTML` বাদ দিয়ে সাধারণ React টেক্সট প্যাজিনেশন (`Q4-009`)।
18. `resources/js/lib/phone.js` — মিসিং `clearInterval` যোগ করে টাইমার লিক বন্ধ করা (`Q8-003`)।
19. `resources/js/Pages/Marketing/Sms.jsx:243` — হার্ডকোডেড `FEST10`/`RETURN50`-এর পাশে সতর্কতা বা ডাইনামিক ইনপুট (`Q1-005`)।
20. `app/Services/OrderService.php:38-43` — `business.{$businessId}.invoice_seq` + `Cache::lock` / DB lock (`Q3-001`)।
21. `package.json` — `axios` `>=1.22.0`-এ আপডেট (`Q4-004`)।
22. `lang/bn.json` বনাম `lang/en.json` — missing 409টি translation key মেলানো।
23. `resources/js/` — ১০টি সবচেয়ে কঠিন ইংরেজি jargon বাংলায় সহজ করা:
    - `Token` → **সিকিউরিটি কী / পাসকোড**
    - `Webhook` → **স্বয়ংক্রিয় সিগন্যাল লিংক**
    - `Handoff` → **মানুষের কাছে হস্তান্তর**
    - `Pipeline` → **AI উত্তর ব্যবস্থা**
    - `Legacy` → **পুরনো পদ্ধতি**
    - `Shadow mode` → **পরীক্ষামূলক মোড (কাস্টমারকে পাঠাবে না)**
    - `Transport` → **সংযোগ মাধ্যম**
    - `SLA` → **উত্তর দেওয়ার নির্ধারিত সময়**
    - `WABA` → **WhatsApp বিজনেস অ্যাকাউন্ট**
    - `SKU` → **পণ্যের কোড (SKU)**
24. `public/.htaccess` — ডিপ্লয় চেকলিস্টে Apache/LiteSpeed rewrite ও security rules নথিভুক্ত করা (`Q0-002`)।
25. `resources/views/storefront/home.blade.php:83, 134` — `{!! $d['text'] !!}` নিরাপদ HTML sanitizer দিয়ে পাস করা (`Q4-008`)।
