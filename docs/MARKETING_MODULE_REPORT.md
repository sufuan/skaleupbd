# Scalenow Bd — Marketing Module পূর্ণাঙ্গ স্ক্যান ও ভবিষ্যৎ উন্নয়ন রিপোর্ট

তারিখ: ২৪ ডিসেম্বর ২০২৬  
প্ল্যাটফর্ম: **Scalenow Bd** (বাংলাদেশি F-commerce ও E-commerce মাল্টি-সেলার SaaS)  
স্কোপ: কোডবেস স্ক্যান রিপোর্ট (Settings রিফ্যাক্টরের পর আলাদা ধাপে এটি বাস্তবায়ন করা হবে)।

---

## ১. এখন Marketing মডিউলে কী কী আছে (কোডবেস স্ক্যানের বাস্তব চিত্র)

বর্তমানে `Marketing` মডিউলটি ৪টি পেজ এবং `app/Http/Controllers/MarketingController.php` + `SmsService` + `AutomationService` + `AttributionService` দিয়ে চলে:

| পেজ ও রাউট | ফাইল | এখন যা করে |
| :--- | :--- | :--- |
| **SMS Marketing** (`/marketing/sms`) | `resources/js/Pages/Marketing/Sms.jsx` | ৩ ধাপে বাল্ক SMS ক্যাম্পেইন পাঠানো (Audience নির্বাচন → মেসেজ লেখা, বাংলা/ইংরেজি ক্যারেক্টার মিটার ও ফোন প্রিভিউ → খরচ হিসাব ও Send) + `Previous Campaigns` সারাংশ তালিকা। |
| **Automation & Templates** (`/marketing/automation`) | `resources/js/Pages/Marketing/Automation.jsx` | ৯টি অটোমেটেড ফ্লো (`thankyou`, `reminder`, `advance`, `shipping`, `delivered`, `back_in_stock`, `winback`, `post_return`, `offer`) অন/অফ ও সময় (ঘণ্টা/দিন) সেট + `message_templates` টেবিলের CRUD টেমপ্লেট এডিটর। |
| **Growth** (`/marketing/growth`) | `resources/js/Pages/Marketing/Growth.jsx` | কনভারসেশন ফানেল (`Wrote → Interested → Ready → Ordered`) এবং অভিযোগ/রিমাইন্ডার/ফলো-আপ টাস্ক ড্রয়ার। |
| **SMS Report** (`/marketing/report`) | `resources/js/Pages/Marketing/Report.jsx` | তারিখ অনুযায়ী (`Today`, `7d`, `Month`, `Custom`) পাঠানো SMS সংখ্যা, খরচ, অ্যাট্রিবিউশন উইন্ডো (দিন) অনুযায়ী আসা অর্ডার, বিক্রি ও নিট লাভের রিপোর্ট। |

## ২. Settings বনাম Marketing: পরিষ্কার বিভাজন

- **Settings → Connect Accounts → `SMS and OTP` ট্যাবে যাবে:** SMS Gateway প্রোভাইডার কানেকশন (`API Key`, `Sender ID`, `Webhook Secret`, `Demo/Live`), SMS ব্যালেন্স, প্রতি-SMS রেট, ফ্রিকোয়েন্সি ক্যাপ, DND, Courier OTP এবং Test SMS।
- **Marketing মডিউলে থাকবে:** `SMS & OTP Settings` শর্টকাট বাটন, পাঠানো মেসেজের পূর্ণাঙ্গ তালিকা (Sent Messages Log), ক্যাম্পেইন বিল্ডার, অটোমেশন ফ্লো, কুপন ম্যানেজার, গ্রোথ ফানেল ও মার্কেটিং ROI রিপোর্ট (SMS ব্যালেন্স কার্ড এখানে থাকবে না)।

## ৩. বিদ্যমান সীমাবদ্ধতা

1. হার্ডকোডেড কুপন ড্রপডাউন (`FEST10`, `RETURN50` — `Sms.jsx:225–227`, `MarketingController.php:196`)।
2. পাঠানো মেসেজের বিস্তারিত লগ (Sent Message History) UI-তে নেই।
3. শুধু SMS-কেন্দ্রিক (WhatsApp Approved Template Broadcast যুক্ত নেই)।
4. ক্যাম্পেইন শিডিউলিং ও ড্রাফট নেই।
5. কাস্টম অডিয়েন্স সেগমেন্ট (VIP, জেলা, নির্দিষ্ট পণ্য ক্রেতা, ০% রিটার্ন) নেই।
6. `reminder` ও `advance` টেমপ্লেট দুজায়গায় ডুপ্লিকেট।

## ৪. ভবিষ্যৎ ডাইনামিক রোডম্যাপ (ই-কমার্স ও এফ-কমার্স প্ল্যাটফর্মের জন্য)

- **ধাপ ১:** Sent Messages Log (সার্চ, স্ট্যাটাস, ব্যর্থতার কারণ, Retry) + ডাইনামিক Coupon & Discount Manager (Storefront, POS, SMS/WhatsApp ও AI চ্যাটে সিঙ্ক)।
- **ধাপ ২:** স্মার্ট অডিয়েন্স সেগমেন্ট বিল্ডার (VIP, Win-back, জেলাভিত্তিক, পণ্যভিত্তিক, ০% রিটার্ন নিরাপদ ক্রেতা) + ক্যাম্পেইন শিডিউলিং ও ড্রাফট।
- **ধাপ ৩:** Abandoned Cart / Incomplete Order অটো-রিকভারি + Back-in-Stock Alert + WhatsApp Approved Template Broadcast।
- **ধাপ ৪:** Post-Delivery Review & Repeat-Order Loop + COD Pre-Delivery Confirmation + A/B মেসেজ টেস্টিং + ইউনিফাইড মাল্টি-চ্যানেল ROI ড্যাশবোর্ড।
