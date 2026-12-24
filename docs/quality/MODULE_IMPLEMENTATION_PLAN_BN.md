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
- **(i) স্থায়ী ডিপ্লয় ও লাইভ টেস্ট নিয়ম (2026-12-24):** প্রতিটি মডিউলের লোকাল কাজ ও টেস্ট শেষ হওয়ার পর সাথে সাথে সিমুলেশন ওয়েবসাইটে (`https://simulation.scalenowbd.com`) ডিপ্লয় করে সেখানে পূর্ণ CRUD ও এন্ড-টু-এন্ড লাইভ টেস্ট চালানো হবে (প্রোডাকশন `scalenowbd.com` কখনোই ছোঁয়া যাবে না)।
- **(j) স্থায়ী ডামি ডেটা ও ভিজ্যুয়াল স্ক্রিনশট নিয়ম (2026-12-25):** প্রতিটি মডিউলে সিমুলেশন সার্ভারের CRUD টেস্টে তৈরি বাস্তবসম্মত ডামি ডেটা ডাটাবেজে সেভ করে রাখা হবে (যাতে মালিক সরাসরি UI-তে দেখতে পারেন), এবং কাজ শেষে বাধ্যতামূলকভাবে ব্রাউজারে লাইভ স্ক্রিনশট নিয়ে ডিজাইন ঠিক আছে কিনা যাচাই করা হবে।
- **(k) স্থায়ী shadcn/ui + `#411550` ডিজাইন মানদণ্ড (2026-12-25):** এখন থেকে প্রতিটি মডিউলের UI ১০০% প্রফেশনাল, ইউনিক ও ক্রিয়েটিভ **shadcn/ui** ধাঁচে সাজানো হবে এবং সব মডিউলে বাটন ও অ্যাকটিভ কনট্রোলের কালার ধারাবাহিকভাবে `#411550` থাকবে।

## ২. কাজের ক্রম (প্রতিটি সাইডবার ড্রপডাউন মেনু = ১টি মডিউল, কোনো আলাদা Track A নেই)

- **Step 0 (সম্পন্ন):** `qa-step-0-done` (`Q9-001`, `Q9-002`, `Q9-003`, `Q0-001`, Wave 0 characterization tests, `BASELINE.md`, `SERVER_DRIFT.md`, `GATE_STEP_0.md`)
- **Module 1: Orders (সম্পন্ন):** `qa-module-1-done` (`Q3-001`, `Q3-005` design note, `Orders Dashboard` অপসারণ, অর্ডার লিস্ট টেবিল ফিক্স, `UserError` হেল্পার, পূর্ণ Orders CRUD ও ব্যাজ যাচাই)
- **Module 2: Dashboard, Platform Admin/Sellers, Notifications & Shell (সম্পন্ন):** `qa-module-2-done` (`Q7-003` View-as-Seller ফিক্স, `Q5-004` মোবাইল চার্ট তারিখ ফিক্স, সব মডিউলের নোটিফিকেশন ব্যাজ ফিক্স, Translation/Search/Login-Logout ও Admin Sellers CRUD)
- **Module 3: Call Center:** `Q7-002` + `SERVER_DRIFT.md`, `Q8-003` (`phone.js` টাইমার লিক), `Q8-001` (`PhoneHost`/`JsSIP` lazy-load), সহজ বাংলা Inactive পেজ, `Q0-003` (`Hind Siliguri` বাংলা ফন্ট), কল সেন্টার CRUD ও ব্যাজ যাচাই
- **Module 4: POS (সম্পন্ন):** `qa-module-4-done` (কাউন্টার ৩ পেমেন্ট মোড Full Paid / Partially Paid / Unpaid, বাকি হিসাব ও কালেকশন, Settings -> Templates-এ সম্পাদনাযোগ্য `pos_due_reminder` ডিফল্ট বাংলা SMS টেমপ্লেট, সিঙ্গেল ও বাল্ক Due Reminder SMS + ২৪ ঘণ্টা ডুপ্লিকেট গার্ড, রিটার্ন/রিস্টক, পূর্ণ POS CRUD যাচাই)
- **Module 5: Delivery (সম্পন্ন):** `qa-module-5-done` (ডেলিভারি সাইডবার ৩ মেনুতে সংকোচন, Courier Management-এ Scan to Update ও Courier Invoice Upload, সব পেজে `<Head>` টাইটেল `Q8-005`, ৬টি কুরিয়ার ওয়েবহুক throttle `Q4-002`, `RefreshFraudCheckJob` হার্ডেনিং `Q2-006`, `courier:sync-statuses` লক `Q2-007`, পূর্ণ Order-to-Ledger ডেলিভারি CRUD ও ব্যাজ যাচাই)
- **Module 6: Inventory (সম্পন্ন):** `qa-module-6-done` (`Q4-001`/`Q8-004` P0 SSRF ফিক্স, `Q4-009` `dangerouslySetInnerHTML` অপসারণ, `Q8-005` সব Inventory পেজে `<Head>` টাইটেল, ১-ক্লিক Buy from Supplier শর্টকাট, পূর্ণ Inventory CRUD + Purchase WAC + Order + POS টাকা ও স্টক রিকনসিলিয়েশন যাচাই)
- **Module 7: Messages & AI Auto Reply:** `Q8-002` (Inbox পোলিং), `Q8-005` (`/messages/*` টাইটেল), `Q6-001` (সহজ বাংলা), `Q6-NEW-001` (Ziggy/lang zernio লিক), `Q2-006`/`Q2-007` (AI জব ও `ai:process-pending`), মেসেজ CRUD ও ব্যাজ যাচাই
- **Module 8: Settings, Security & Templates:** `Q2-004`, `Q1-003`, `Q6-003`, `Q2-008`, `Q6-001`, `Q4-005` (HTTP Security Headers), Step 1.4 (`dev-login`/`dev-autofill.js` fail-closed), `Q4-010` (Session/Env চেকলিস্ট), `Q4-003`/`Q4-004` (Composer ও `axios` সিকিউরিটি আপডেট), সেটিংস CRUD যাচাই
- **Module 9: Storefront & WooCommerce:** `Q5-003` (390px উইজার্ড ওভারল্যাপ), `Q8-002` (Woo পোলিং), `Q1-002`, `Q4-008`, `Q4-002` (২ Woo + ৭ স্টোরফ্রন্ট ওয়েবহুক), `Q2-006`, স্টোরফ্রন্ট CRUD যাচাই
- **Module 10: Customers:** টেন্যান্সি, ফ্রড/সাকসেস রেট UX, বাল্ক আপলোড, কাস্টমার CRUD যাচাই
- **Module 11: Finance:** `Q3-002`, `Q3-003`, ফাইন্যান্স CRUD যাচাই
- **Module 12: Marketing:** `Q4-007`, `Q4-002` (`sms/nishchit`), `Q1-005`, `Q2-006`, মার্কেটিং CRUD যাচাই
- **Module 13: Ads & Pixel:** Ads/Pixel throttle, `Q2-007` (`ads:sync-meta`), অ্যাডস CRUD যাচাই
- **Module 14: Purchase:** PO, রিসিভ, সাপ্লায়ার, ভাউচার, পারচেজ CRUD ও ব্যাজ যাচাই
- **Module 15: Reports & Public Pages:** `Q0-002` (`public/.htaccess` ও `favicon.ico` 404), `Q8-005` (`/` ও `/pricing` অ্যাসেট রিকোয়েস্ট), সব রিপোর্ট ও এক্সপোর্ট যাচাই
- **Module 16: Work Inbox, HRM, Task & Follow-up, Support:** `Q1-006`, `Q2-007` (`workinbox:run`), Work Inbox ও HRM CRUD ও ব্যাজ যাচাই
- **চূড়ান্ত ধাপ (Final Readiness):** `Q1-004` (অব্যবহৃত Breeze ফাইল), `Q6-002`, `NEXT_PROGRAM.md`, পূর্ণ ৪-রোল ক্রল, Lighthouse, `PRODUCTION_STEPS_FOR_OWNER.md`
