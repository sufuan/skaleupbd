# Scalenow Bd — Production Readiness Checklist (Go / No-Go)

| ক্ষেত্র | স্ট্যাটাস | সংশ্লিষ্ট Finding ID | মন্তব্য |
|---|---|---|---|
| **SSRF নিরাপত্তা (রিমোট ইমেজ ডাউনলোড)** | 🔴 RED | `Q4-001` | প্রোডাকশনের আগে `SafeHttp` দিয়ে ফিক্স করা বাধ্যতামূলক |
| **Webhook Rate Limiting** | 🔴 RED | `Q4-002` | ৯টি public webhook ও ৭টি storefront webhook-এ throttle নেই |
| **Dependency Vulnerabilities (`composer audit`)** | 🔴 RED | `Q4-003` | ১৭টি HIGH advisory (`laravel/framework`, `guzzle`, `symfony`, `pki-framework`) |
| **HTTP Security Headers (CSP/HSTS/X-Frame)** | 🔴 RED | `Q4-005` | মিডলওয়্যার যোগ করা জরুরি |
| **Invoice Sequence Isolation** | 🟡 YELLOW | `Q3-001` | গ্লোবাল `business.invoice_seq` পার-বিজনেস করা উচিত |
| **Call Center Polling লোড (cPanel)** | 🔴 RED | `Q7-002` | লাইভ প্রমাণিত: সব সেলার পেজে প্রতি ২s-এ **403** লুপ (৭ বার/১০s) + কনসোল এরর |
| **View-as-Seller ফ্লো** | 🔴 RED | `Q7-003` | লাইভ প্রমাণিত: `/admin/sellers`-এর `View shop` কাজ করে না + টুলবার ভিউতে `/dashboard` আটকে যায় |
| **মোবাইল UI (`390px`)** | 🟡 YELLOW | `Q5-003`, `Q5-004` | সব ৭ পেজে ০px ওভারফ্লো, কিন্তু `/storefront/wizard`-এ ওভারল্যাপ ও ড্যাশবোর্ড চার্টে তারিখ কাটে |
| **Inbox & Woo Polling লোড** | 🟡 YELLOW | `Q8-002` | `Inbox` 3.5s, `Woo` 8s — ৮–১৫ সেকেন্ডে বাড়ানো উচিত |
| **JS Bundle Size (`AppLayout.js` 359 kB)** | 🟡 YELLOW | `Q8-001` | `PhoneHost`/`JsSIP` lazy-load করলে অনেক দ্রুত হবে |
| **Stored-only Admin Forms** | 🟡 YELLOW | `Q2-004` | `ai_limits`, `sms_otp`, `courier_platform`, `call_center_pricing` |
| **Background Jobs Retry/Backoff/Failed** | 🟡 YELLOW | `Q2-006`, `Q2-007` | ৫টি জবে `$tries` নেই, ৭টি শিডিউল কমান্ডে `withoutOverlapping()` নেই |
| **Tenancy & Mass Assignment Hardening** | 🟡 YELLOW | `Q2-002`, `Q4-006` | ৩৮ মডেলে global scope নেই; ১২২ মডেলে `$guarded = []` |
| **Core Order/Stock/Points Transactions** | 🟢 GREEN | — | `DB::transaction()` + `lockForUpdate()` ঠিকভাবে ব্যবহৃত |
| **Link Integrity (404/405/`#`)** | 🟢 GREEN | `Q7-001` | ৭৪৭টি JS URL ও ১০১টি মেনু লিংকে ০টি স্থায়ী 404/405 |
| **PHP Syntax (`app/`) & Vite Build** | 🟢 GREEN | — | ৪৭৩ PHP ফাইল ০ এরর; Vite বিল্ড সফল (11.83s) |
| **বাংলা ওয়েবফন্ট ও মোবাইল রিডেবিলিটি** | 🟡 YELLOW | `Q0-003` | `Hind Siliguri` ফন্ট যোগ করতে হবে |
| **UI Button & Color Consistency** | 🟡 YELLOW | `Q5-001`, `Q5-002` | ৩৮১টি `<button>` class স্ট্রিং; Wave 3-এ একীভূত হবে |
| **Seller-Friendly Bangla Jargon** | 🟡 YELLOW | `Q6-001` | টেকনিক্যাল শব্দগুলো সহজ বাংলায় বদলানো দরকার |
| **JS & PHPUnit Tests** | 🟡 YELLOW | `Q0-001`, `Q9-001`, `Q9-002`, `Q9-003` | PHPUnit: 1,402/1,408 পাস (4 FAIL: AI lock + `/settings` 173 queries + 2 Ads স্টেল টেস্ট); JS: 1 FAIL |
| **Live Browser / Mobile 3G / Backups / SSL** | ⚪ NOT VERIFIED | — | সিমুলেশন/লাইভ সার্ভারে ম্যানুয়াল চেক বাকি |
