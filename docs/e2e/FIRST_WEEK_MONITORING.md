# Scalenow Bd — প্রথম সপ্তাহের দৈনিক মনিটরিং গাইড (`FIRST_WEEK_MONITORING.md`)

পাইলট লঞ্চের প্রথম ৭ দিন প্রতিদিন সকাল ১০টা ও রাত ১০টায় নিচের ৫টি কুইক চেক চালান (মোট ৫ মিনিট):

## ১. অ্যাপ্লিকেশন লগ ও ফেল্ড জব চেক (SSH read-only)
```bash
cd /home/scalenow/skaleupbd
tail -n 50 storage/logs/laravel.log
/usr/local/bin/ea-php84 artisan queue:failed
```
- কোনো `500` বা `failed_jobs` সারি থাকলে সাথে সাথে কারণ দেখে `queue:retry` করুন।

## ২. ফাইন্যান্স সিঙ্ক ও ওয়ালেট ইন্টিগ্রিটি চেক (দৈনিক ১ বার)
```bash
/usr/local/bin/ea-php84 artisan tinker --execute='
echo "Sync failures: " . DB::table("finance_sync_failures")->whereNull("resolved_at")->count() . "\n";
echo "Wallet vs Ledger mismatches: " . DB::select("SELECT COUNT(*) c FROM business_wallets bw LEFT JOIN (SELECT business_id, SUM(amount) s FROM token_ledger GROUP BY business_id) tl ON bw.business_id = tl.business_id WHERE bw.balance != COALESCE(tl.s, 0)")[0]->c . "\n";
echo "Negative stock rows: " . DB::table("products")->where("stock_qty", "<", 0)->count() . "\n";
'
```
- তিনটি সংখ্যাই প্রতিদিন **`0`** থাকতে হবে। কোনোটি `> 0` হলে সাথে সাথে তদন্ত করুন।

## ৩. দৈনিক ডেটাবেস ব্যাকআপ যাচাই
- `/home/scalenow/backups/`-এ প্রতিদিন স্বয়ংক্রিয় `mysqldump` ফাইল তৈরি হচ্ছে কি না এবং ফাইলের আকার `> 0` আছে কি না নিশ্চিত করুন।

## ৪. WooCommerce ও কুরিয়ার ওয়েবহুক স্বাস্থ্য
- `/admin/sellers` থেকে সক্রিয় WooCommerce সেলারদের কানেকশন স্ট্যাটাস `active` আছে কি না ও `failure_count = 0` আছে কি না দেখুন।
- কুরিয়ার লেজারে ৭ দিনের বেশি বকেয়া থাকলে Work Inbox-এ অ্যালার্ট তৈরি হয়েছে কি না দেখুন।

## ৫. সপ্তাহ ১ শেষে পরবর্তী উন্নয়ন তালিকা
1. Composer সিকিউরিটি অ্যাডভাইজরি (`OPEN-05`, ৩১টি আপস্ট্রিম প্যাকেজ) স্টেজিং-এ টেস্ট করে আপগ্রেড।
2. ছোট P3 UI পোলিশ: `/orders/pos` Card/Bank সাবটাইটেল, দশমিক ট্রেইলিং জিরো (`৳1,234.50`), বাংলা POS অনুবাদ, `public/favicon.ico`।
3. পাইলট সেলারদের ফিডব্যাক অনুযায়ী Call Center ও Payment Gateway পরবর্তী রিলিজে চালু করা।
