# Scalenow Bd: মডিউল-ভিত্তিক ইমপ্লিমেন্টেশন প্ল্যান (অডিট ফিক্স ও প্রোডাকশন প্রস্তুতি)

**অনুমোদিত তারিখ:** 2026-12-24
**ব্রাঞ্চ:** `ui-redesign`
**বেসলাইন ট্যাগ:** `qa-baseline` (`7e5789d`), Step 0 ট্যাগ: `qa-step-0-done` (`708946b`)

## ১. মালিকের অনুমোদিত সিদ্ধান্ত (Step 0.1)
- **(a) ইনভয়েস নম্বর (`Q3-001`):** প্রতি শপের জন্য আলাদা ও atomic সিকোয়েন্স (`business.{business_id}.invoice_seq`), বর্তমান শপগুলোর ধারাবাহিকতা অক্ষুণ্ণ রেখে। `orders` টেবিলে কোনো স্কিমা পরিবর্তন নয়।
- **(b) Placeholder মেনু (`Q1-006`):** `task` ও `support` placeholder মেনু সেলার থেকে লুকানো হবে (রাউট থাকবে)।
- **(c) কল সেন্টার প্যাক ছাড়া সেলার (Step 6.3):** কাঁচা 403-এর বদলে সহজ বাংলা "সক্রিয় নয়" পেজ দেখানো হবে।
- **(d) কুপন কোড (`Q1-005`):** `FEST10` ও `RETURN50` আপাতত অপরিবর্তিত থাকবে।
- **(e) ব্র্যান্ড রং ও বাটন স্টাইল:** মূল ব্র্যান্ড রং `#411550` ও বর্তমান shadcn-ধাঁচের বেগুনি স্ট্যান্ডার্ড বাটন।
- **(f) Composer আপডেট (`Q4-003`):** শুধু patch/minor আপডেট, মালিকের অনুমোদন ছাড়া কোনো major আপডেট নয়।
- **(g) সার্ভার, ড্রিফট ও নতুন ফাইন্ডিং:** সিমুলেশন (`simulation.scalenowbd.com` / `scalenow_scalenow_sim`), প্রোডাকশন গার্ড (`scalenowbd.com` / `scalenow_skaleup` — কখনোই ছোঁয়া যাবে না), `SERVER_DRIFT.md` সমন্বয় এবং `Q6-NEW-001` ফিক্স অনুমোদিত।
- **(h) Module 1 বিশেষ নির্দেশনা:** সেলার অর্ডার মডিউল থেকে `Orders Dashboard` (`/orders/dashboard`) পেজ ও মেনু রিমুভ করা হবে। অর্ডার লিস্ট টেবিল ও অর্ডার পেজের সব প্রকৃত সমস্যা ফিক্স করা হবে, কিন্তু বিদ্যমান ডিজাইন ভাঙা বা বদলানো যাবে না।

## ২. কাজের ক্রম (প্রতিটি সাইডবার ড্রপডাউন মেনু = ১টি মডিউল)

- **Step 0 (সম্পন্ন):** `qa-step-0-done` (`Q9-001`, `Q9-002`, `Q9-003`, `Q0-001`, Wave 0 characterization tests, `BASELINE.md`, `SERVER_DRIFT.md`, `GATE_STEP_0.md`)
- **Module 1: Orders** (`Q3-001`, `Q3-005` design note, `Orders Dashboard` অপসারণ, অর্ডার লিস্ট টেবিল ফিক্স ও পলিশ, `Q3-004`/`Q4-006`/`Q2-005` অর্ডার স্কোপ)
- **Track A: Global Security & Foundation** (`Q4-001`/`Q8-004` SSRF, `Q4-003`/`Q4-004` advisories, `Q4-005` security headers, Step 1.4 dev backdoors fail-closed, `Q4-010`, `Q0-003` Hind Siliguri font, `Q0-002`, `Q2-007`, `#411550` UI primitives)
- **Module 2: Platform Sellers, Admin & Billing** (`Q7-003` View-as-Seller & `StoreSetupGate`, admin/seller/billing hardening)
- **Module 3: Call Center** (`Q7-002` + `SERVER_DRIFT.md`, `Q8-003`, `Q8-001` PhoneHost lazy-load, friendly Bangla Inactive page)
- **Module 4: POS** (counter billing, due, return/exchange, stock & UX verification)
- **Module 5: Delivery** (`Q4-002` 6 courier webhooks, `Q8-005` `/delivery/*` titles, `Q2-006` courier jobs)
- **Module 6: Inventory** (`Q4-001`/`Q8-004` re-verify, `Q4-009`, `Q8-005` `/inventory/*` titles)
- **Module 7: Messages & AI Auto Reply** (`Q8-002` Inbox polling, `Q8-005` `/messages/*` titles, `Q6-001` Bangla wording, `Q6-NEW-001` Ziggy/lang zernio leak, `Q2-006`)
- **Module 8: Settings & Templates** (`Q2-004`, `Q1-003`, `Q6-003`, `Q2-008`, `Q6-001`)
- **Module 9: Storefront & WooCommerce** (`Q5-003`, `Q8-002` Woo polling, `Q1-002`, `Q4-008`, `Q4-002` 9 webhooks, `Q2-006`)
- **Module 10: Customers** (tenancy, fraud/success rate UX, bulk upload)
- **Module 11: Finance** (`Q3-002`, `Q3-003`)
- **Module 12: Marketing** (`Q4-007`, `Q4-002` `sms/nishchit`, `Q1-005`, `Q2-006`)
- **Module 13: Ads & Pixel** (Ads/Pixel throttles & UX)
- **Module 14: Purchase** (PO, receive, suppliers, voucher UX)
- **Module 15: Dashboard, Reports & Public Pages** (`Q5-004`, `Q8-005` `/` & `/pricing` asset requests, Reports accuracy)
- **Module 16: Work Inbox, HRM, Task & Follow-up, Support** (`Q1-006`, Work Inbox & HRM checks)
- **Track Z: Final Cleanup, Full Regression & Production Readiness** (`Q1-004`, `Q6-002`, `NEXT_PROGRAM.md`, 4-role crawl, Lighthouse, axe, `PRODUCTION_STEPS_FOR_OWNER.md`)
