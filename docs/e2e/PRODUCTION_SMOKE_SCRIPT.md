# Scalenow Bd — প্রোডাকশন লঞ্চের ৩০ মিনিটের স্মোক টেস্ট স্ক্রিপ্ট (`PRODUCTION_SMOKE_SCRIPT.md`)

**হালনাগাদ:** ২০২৬-১২-২৬ (AI, মেসেজিং ও সব মডিউল চালু অবস্থায় পূর্ণ লঞ্চ চেকলিস্ট)

প্রোডাকশনে (`https://scalenowbd.com`) ডিপ্লয় ও অ্যাডমিন সেটআপ শেষ করার পর পাইলট সেলারদের চালু করার আগে নিচের চেকলিস্টটি ৩০ মিনিটে যাচাই করুন:

## ১. নিরাপত্তা, HTTPS ও ডেমো লকডাউন (৪ মিনিট)
- [ ] `http://scalenowbd.com/` খুলুন: স্বয়ংক্রিয়ভাবে `301` হয়ে `https://scalenowbd.com/`-এ যেতে হবে।
- [ ] `https://scalenowbd.com/admin/login` খুলুন: `"Login as Admin"` ও `"Login as Seller"` বাটন নেই, কোনো পার্পল সিমুলেশন বার নেই।
- [ ] `https://scalenowbd.com/dev-login/admin` ও `/dev-login/seller` খুলুন: দুটিই **`404`** দেখাতে হবে।
- [ ] `https://scalenowbd.com/no-such-page-test` খুলুন: সুন্দর 404 পেজ দেখাবে, কোনো স্ট্যাক-ট্রেস বা `vendor/laravel` নেই।
- [ ] `curl -I https://scalenowbd.com/admin/login`: `Strict-Transport-Security`, `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`, `Referrer-Policy` হেডার উপস্থিত।

## ২. অ্যাডমিন লগইন, প্যাকেজ ও AI/চ্যানেল প্রি-চেক (৬ মিনিট)
- [ ] আসল অ্যাডমিন ইমেইল ও পাসওয়ার্ড দিয়ে লগইন করুন; `/admin`, `/admin/sellers`, `/admin/claims`, `/admin/storefronts`, `/settings` সব `200 OK` (কনসোল এরর `0`)।
- [ ] ম্যানুয়াল bKash/Nagad নম্বর ও পাইলট প্যাকেজ সেভ করে `/pricing`-এ দাম ও পয়েন্ট হুবহু মিলছে কি না দেখুন।
- [ ] **AI Integration লাইভ চেক (`Settings -> AI Integration`):**
  - `AI Enabled = ON`, `Force Legacy All = OFF` নিশ্চিত করুন।
  - `Test Connection` ক্লিক করুন -> `OK` আসছে কি না দেখুন।
  - `Test Message`-এ একটি বাংলা/বাংলিশ কাস্টমার প্রশ্ন (যেমন: `"ভাই এটার দাম কত? ঢাকায় ডেলিভারি চার্জ কত?"`) পাঠিয়ে আসল LLM উত্তর আসছে কি না দেখুন।
- [ ] **Meta / চ্যানেল ওয়েবহুক চেক (`Settings -> Meta App Webhook & Channels`):**
  - Meta App Secret সেভ করার পর `/usr/local/bin/ea-php84 artisan app:preflight` চালান -> `PREFLIGHT PASSED` এবং `meta.app_secret_enc` ওয়ার্নিং নেই।
  - Meta Webhook Verify (`GET https://scalenowbd.com/api/webhooks/meta?hub.mode=subscribe&hub.verify_token=<YOUR_TOKEN>&hub.challenge=12345`) -> `200 OK` ও বডিতে `12345` ফিরছে।

## ৩. ১টি মালিকের নিজের পাইলট সেলার সাইকেল — কোর + AI + মেসেজিং (১৫ মিনিট)
- [ ] ইনকগনিটো ব্রাউজারে `/register` থেকে নিজের আসল ইমেইল ও আসল মোবাইল নম্বর (`013-019`) দিয়ে রেজিস্ট্রেশন করুন।
- [ ] **পাসওয়ার্ড রিসেট দিয়ে আসল SMTP ইমেইল পরীক্ষা (বাধ্যতামূলক):** লগআউট করে `/forgot-password`-এ টেস্ট সেলারের ইমেইল দিয়ে রিসেট লিংক পাঠান এবং আসল ইনবক্সে (স্প্যাম ফোল্ডারসহ) `Scalenow Bd` ব্র্যান্ডের ইমেইল পৌঁছেছে কি না ও লিংক কাজ করছে কি না নিশ্চিত করুন।
- [ ] ম্যানুয়াল TrxID সাবমিট -> অ্যাডমিন প্যানেল থেকে ১-ক্লিক অ্যাপ্রুভ -> পয়েন্ট ঠিক একবার যোগ হয়েছে কি না দেখুন।
- [ ] সেলার হিসেবে `Settings` ও `Points & Billing` দেখুন: পেজ সোর্সে `"zernio"` নেই; নেটওয়ার্ক ট্যাবে কোনো `403` লুপ নেই।
- [ ] স্টোরফ্রন্ট উইজার্ড শেষ করে পাবলিশ করুন; সাবডোমেইন `https://<slug>.scalenowbd.com` HTTPS লক আইকনসহ `200 OK` খোলে কি না দেখুন।
- [ ] ১টি প্রোডাক্ট যোগ করুন -> পাবলিক স্টোরফ্রন্ট থেকে ১টি অর্ডার, ড্যাশবোর্ড থেকে ১টি অর্ডার ও POS থেকে ১টি নগদ বিক্রি করে ইনভয়েস প্রিন্ট, স্টক কমা, পয়েন্ট কাটা ও Finance Dashboard-এ টাকা ঠিক যোগ হওয়া দেখুন।
- [ ] **AI ও মেসেজিং ইনবক্স লাইভ টেস্ট (সেলার অ্যাকাউন্ট থেকে):**
  - `/messages/inbox`, `/messages/handoffs`, `/messages/comments`, `/messages/activity`, `/settings?tab=ai`, `/settings?tab=connections` প্রতিটি `200 OK` ও কনসোল এরর `0`।
  - পাইলট সেলারের জন্য অ্যাডমিন থেকে AI pipeline (`ai_first`) চালু করুন ও একটি টেস্ট চ্যানেল (Facebook Page / WhatsApp Direct) কানেক্ট করুন।
  - নিজের আলাদা ফোন/অ্যাকাউন্ট থেকে ১টি টেস্ট মেসেজ পাঠান -> ইনবক্সে মেসেজ এসেছে, AI রিপ্লাই/ড্রাফট তৈরি হয়েছে (`ai_runs`-এ রেকর্ড হয়েছে), এবং হ্যান্ডঅফ/ম্যানুয়াল রিপ্লাই ঠিক কাজ করছে।
  - ইনবক্স থেকে AI Pause/Resume বাটন একবার টেস্ট করে আবার `ON` রাখুন।
- [ ] অ্যাডমিন হিসেবে ওই সেলারের ওপর `View shop` (`View-as-Seller`) ক্লিক করে ঢুকে আবার `Exit` করে বের হন; এবং সেলার অ্যাকাউন্ট থেকে `/admin` খুললে `403` দেখায় কি না নিশ্চিত করুন।

## ৪. ক্রন, AI হার্টবিট, কিউ, `~/.my.cnf` ব্যাকআপ ও লগ (৫ মিনিট)
- [ ] সার্ভারে `/usr/local/bin/ea-php84 artisan ai:eval --validate` (`320/320` বৈধ) এবং `/usr/local/bin/ea-php84 artisan app:preflight` -> **`PREFLIGHT PASSED`**।
- [ ] `Cache::get('ai:heartbeat:scheduler')` শেষ ২ মিনিটের ভেতরের টাইমস্ট্যাম্প দেখাচ্ছে (অর্থাৎ `schedule:run` ক্রন সচল)।
- [ ] cPanel-এ কিউ ও শিডিউলারের জন্য **শুধু একটিই `schedule:run` ক্রন** আছে (আলাদা ২য় `queue:work` ক্রন নেই)।
- [ ] `storage/logs/laravel.log`-এ কোনো `500` বা আনহ্যান্ডেলড এরর নেই; `queue:failed` খালি।
- [ ] `~/.my.cnf` (`chmod 600`) ব্যবহার করে হাতে ব্যাকআপ চালিয়ে `/home/scalenow/backups/`-এ নন-জিরো `.sql.gz` ও `storage/app` `.tar.gz` তৈরি ও `gunzip -t` পাস হয়েছে; `.env` ও `APP_KEY` অফ-সার্ভার ভল্টে সংরক্ষিত।
- [ ] সবুজ হলে পাইলট সেলারদের আমন্ত্রণ জানান। (চাইলে এরপর চ্যাটে হুবহু **`PRODUCTION READ-ONLY CHECK APPROVED`** লিখে read-only প্রিফ্লাইট যাচাই করাতে পারবেন।)
