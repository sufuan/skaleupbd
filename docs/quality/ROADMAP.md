# Scalenow Bd — Safe Phased Remediation Roadmap

> **নীতিমালা:** সব পরিবর্তন আলাদা branch-এ, ছোট ছোট PR-এ করতে হবে। **Order/Points/WooCommerce** পরিবর্তন করার আগে অবশ্যই **Wave 0** ক্যারেক্টারাইজেশন টেস্ট থাকতে হবে।

## Wave 0 — Safety Net (সবার আগে টেস্ট)
- `OrderService::create()` + `nextInvoice()` + `TokenService` zero-points/deduct-once টেস্ট।
- Cross-tenant isolation টেস্ট (Shop A যেন Shop B-এর অর্ডার/কাস্টমার/ইনবক্স/স্টোরফ্রন্ট দেখতে না পায়)।
- WooCommerce one-click connect ও HMAC webhook টেস্ট।
- `orderHelpers.test.mjs:100` ঠিক করা (`Q0-001`)।

## Wave 1 — Production Blockers (P0 ও P1 — টাকা, নিরাপত্তা, সার্ভার লোড)
| কাজ | Finding ID | সময় | ঝুঁকি |
|---|---|---|---|
| `storeRemoteImage()`-কে `SafeHttp` দিয়ে গার্ড করা | `Q4-001` (P0) | S | LOW |
| ১৬টি webhook/API রাউটে `throttle:` যোগ করা | `Q4-002` | S | LOW |
| Call Center `phone.js` পোলিং শুধু সক্রিয় সিট/প্যাক থাকা দোকানে সীমাবদ্ধ করা | `Q7-002` | S | LOW |
| গ্লোবাল HTTP Security Headers মিডলওয়্যার যোগ করা | `Q4-005` | S | LOW |
| ৭টি scheduled কমান্ডে `withoutOverlapping()` যোগ করা | `Q2-007` | S | LOW |
| `OrderService::nextInvoice()` পার-বিজনেস ও atomic করা | `Q3-001` | S | HIGH |
| Stored-only সেটিংস ফর্মে "Not active yet" লেবেল দেওয়া বা লাইভ ইঞ্জিনে যুক্ত করা | `Q2-004` | M | MEDIUM |
| `composer update` (সতর্ক টেস্টসহ HIGH advisories নামাতে) + `axios` আপডেট | `Q4-003`, `Q4-004` | M | HIGH |
| `Jobs`-এ `$tries`, `$backoff`, `failed()` যোগ করা | `Q2-006` | M | MEDIUM |
| বাংলা ওয়েবফন্ট (`Hind Siliguri`) `app.blade.php`-এ লোড করা | `Q0-003` | S | LOW |

## Wave 2 — Quick Wins (UX, UI ও কনসিস্টেন্সি)
- `Inbox.jsx` পোলিং 3.5s → 8s–12s (visibility-aware)।
- `FinanceController.php:86` ডাবল `accountsPayload` কোয়েরি বন্ধ করা (`Q3-002`)।
- `Settings/Index.jsx:199-231` ডুপ্লিকেট `SELLER_CATALOG`/`PLATFORM_CATALOG` মুছে ফেলা (`Q1-003`)।
- ৫টি Storefront partial-এ `xsrf()`/`call()` একটি shared helper-এ আনা (`Q1-002`)।
- ৭টি অব্যবহৃত Breeze Component সরানো (`Q1-004`)।
- `phone.js` `setInterval`/`clearInterval` ভারসাম্য ঠিক করা (`Q8-003`)।
- `public/.htaccess` রিপো/ডিপ্লয় ডকে নিশ্চিত করা (`Q0-002`)।
- `PlatformDynamicSettings.php:254-255` থেকে সরাসরি `env()` সরানো (`Q2-008`)।

## Wave 3 — Consolidation (ডিজাইন সিস্টেম ও ডুপ্লিকেট কমানো)
- [DESIGN_SYSTEM_PROPOSAL.md](DESIGN_SYSTEM_PROPOSAL.md) অনুযায়ী ১টি `<Button>` ও ১২টি কোর কম্পোনেন্ট তৈরি।
- `AppLayout.js` (359 kB) থেকে `JsSIP`/`PhoneHost` lazy-load (`React.lazy`) করা যাতে শুধু Call Center প্যাক থাকলে লোড হয়।
- কাঁচা `$e->getMessage()` (46টি) এর বদলে নিরাপদ বাংলা মেসেজ দেখানো (`Q3-004`)।
- ৫৮টি swallowed catch block-এ উপযুক্ত `Log::warning` যোগ করা (`Q2-005`)।
- ডাইনামিক কুপন ম্যানেজার তৈরি করে `FEST10`/`RETURN50` সরানো (`Q1-005`)।

## Wave 4 — Deep Refactors (এখন নয় — পরে!)
- লিগ্যাসি `RuleBrainService.php` (6,379 লাইন) অপসারণ (সব শপ AI-first-এ গিয়ে ২ সপ্তাহ স্থিতিশীল চলার পর)।
- Global Tenant Scope (`BelongsToBusiness`) ও `app/Policies/` চালু করা (সম্পূর্ণ regression suite ছাড়া **এখন করা যাবে না**)।
- `Settings/Index.jsx` (3,834 লাইন) ও `SettingsController.php` (2,440 লাইন) ভাগ করা।
- ১২২টি মডেলের `$guarded = []` ধীরে ধীরে `$fillable`-এ রূপান্তর।

**যে রিফ্যাক্টরগুলো এখন করা উচিত নয়:** WooCommerce one-click connect রিফ্যাক্টর, Order টেবিল স্কিমা পুনর্গঠন, Points ইঞ্জিন রি-রাইট — প্রোডাকশনের আগে এগুলো উচ্চ ঝুঁকিপূর্ণ।
