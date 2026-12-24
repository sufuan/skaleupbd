# Scalenow Bd — Executive Summary (সারাংশ)

**তারিখ:** ২৪ ডিসেম্বর ২০২৬  
**ব্রাঞ্চ / Commit:** `ui-redesign` (`2efcf50`)  
**স্কোপ:** সিমুলেশন/লোকাল কোডবেসের পূর্ণ Read-Only অডিট (Parts 0–10)। কোনো অ্যাপ ফাইল পরিবর্তন করা হয়নি।  
**প্রোডাকশন প্রস্তুতির রায়:** **READY WITH CONDITIONS (শর্তসাপেক্ষে প্রস্তুত — Wave 1 ফিক্স না করা পর্যন্ত প্রোডাকশনে নেওয়া যাবে না)**

## এক নজরে কী ভালো আছে
- **মজবুত কোর কমার্স লজিক:** `OrderService`, `TokenService`, ও `StockService`-এ `DB::transaction()` এবং `lockForUpdate()` ব্যবহার করে সার্ভার-সাইড প্রাইস, স্টক ও পয়েন্ট কাটার হিসাব নিরাপদভাবে তৈরি।
- **লিংক ও রাউট স্বাস্থ্য চমৎকার:** ৭৪৭টি JS URL ও ১০১টি মেনু লিংক স্ক্যান করে **০টি স্থায়ী 404, ০টি 405, ০টি `href="#"`** পাওয়া গেছে।
- **নিরাপদ বাহ্যিক কল (`SafeHttp.php`) ও ওয়েবহুক সিগনেচার:** WooCommerce, Meta, Zernio, WhatsApp, Nishchit ও PBX-এ HMAC/shared-secret fail-closed যাচাই আছে।
- **সিনট্যাক্স ও বিল্ড পরিষ্কার:** ৪৭৩টি PHP ফাইলে **০টি syntax error**, `composer validate` পাস, `npm run build` পাস (11.83s), এবং স্টোরফ্রন্ট পাবলিক অর্ডার ফর্মে rate limit + honeypot + BD ফোন চেক চালু আছে।
- **সিমুলেশন/ডামি ডেটা বিবেচনা:** এটি সিমুলেশন সাইট হওয়ায় কিছু ফিচার বন্ধ থাকা (যেমন Payroll, Task/Support placeholder, WhatsApp direct templates লুকানো থাকা) বা ডামি ডেটা থাকা স্বাভাবিক — এগুলোকে প্রোডাকশন বাগ হিসেবে ধরা হয়নি।

## সবচেয়ে গুরুত্বপূর্ণ ১০টি সমস্যা (যা প্রোডাকশনের আগে ঠিক করা জরুরি)
1. **P0 — SSRF নিরাপত্তা ঝুঁকি (`Q4-001`):** `InventoryController::storeRemoteImage()` (`:940-946`) `SafeHttp`/`IpGuard` ছাড়াই যেকোনো URL ডাউনলোড করে।
2. **P1 — প্রোডাকশনে ১৬টি API/Webhook রাউটে `throttle:` নেই (`Q4-002`):** ৬টি কুরিয়ার ওয়েবহুক, ২টি WooCommerce ওয়েবহুক, `sms/nishchit` ও ৭টি স্টোরফ্রন্ট ওয়েবহুক রাউট।
3. **P1 — Call Center Polling সব পেজে (`Q7-002`):** `PhoneHost.jsx` / `phone.js:282,309` প্রতি ২ সেকেন্ডে `/call-center/incoming/pending` কল করে (প্যাক না থাকা দোকানেও)। ১০০ সেলার = মিনিটে ৩,০০০ রিকোয়েস্ট!
4. **P1 — `composer audit`-এ ৮৫টি advisory (`Q4-003`):** ১৭টি HIGH, ৫৬টি MEDIUM, ১২টি LOW (`laravel/framework` 13.42.0, `guzzle`, `symfony`, `pki-framework`)।
5. **P1 — গ্লোবাল `business.invoice_seq` (`Q3-001`):** `OrderService::nextInvoice()` (`:38-43`) সব দোকানের জন্য একটিই ইনভয়েস কাউন্টার ব্যবহার করে।
6. **P1 — HTTP Security Headers নেই (`Q4-005`):** CSP, HSTS, X-Frame-Options, Referrer-Policy মিডলওয়্যার নেই।
7. **P1 — Stored-only অ্যাডমিন সেটিংস (`Q2-004`):** `ai_limits`, `sms_otp`, `courier_platform`, `call_center_pricing` ফর্ম শুধু সেভ হয়, লাইভ ইঞ্জিন পড়ে না।
8. **P1 — ডিজাইন বিশৃঙ্খলা (`Q5-001`):** **৩৮১টি ভিন্ন `<button>` class স্ট্রিং**, JS-এ ১২৬টি ও CSS-এ ৪৬২টি hex color, ৮৪৬টি inline color style।
9. **P1 — বাংলা ওয়েবফন্ট নেই (`Q0-003`):** `app.blade.php:27`-এ শুধু Figtree লোড হয় (`Hind Siliguri` / `Noto Sans Bengali` নেই)।
10. **P1 — বড় JS বান্ডেল ও পোলিং (`Q8-001`, `Q8-002`):** `AppLayout.js` (359 kB) সব পেজে লোড হয়; `Inbox.jsx` প্রতি ৩.৫ সেকেন্ডে পোল করে।

বিস্তারিত সবকিছু একসাথে পড়তে দেখুন: **[FULL_AUDIT_REPORT_BN.md](FULL_AUDIT_REPORT_BN.md)**।
