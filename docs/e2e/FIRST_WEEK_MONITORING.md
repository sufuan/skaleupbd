# Scalenow Bd — প্রথম সপ্তাহের দৈনিক মনিটরিং গাইড (`FIRST_WEEK_MONITORING.md`)

**হালনাগাদ:** ২০২৬-১২-২৬ (সিমুলেশন সার্ভারে প্রতিটি কোয়েরি চালিয়ে যাচাইকৃত)

পাইলট লঞ্চের প্রথম ৭ দিন প্রতিদিন সকাল ১০টা ও রাত ১০টায় নিচের চেকগুলো চালান (মোট ৫ মিনিট):

---

## ১. অ্যাপ্লিকেশন লগ, ডিস্ক স্পেস ও ব্যাকআপের বয়স/আকার চেক
```bash
cd /home/scalenow/skaleupbd   # প্রোডাকশন ডিরেক্টরি

# সর্বশেষ লগ এরর (কখনো সিক্রেট শেয়ার করবেন না)
tail -n 50 storage/logs/laravel.log

# ডিস্কের জায়গা (৮৫%-এর উপরে গেলে পুরোনো ব্যাকআপ/লগ রোটেট করুন)
df -h /home/scalenow

# সর্বশেষ ডেটাবেস ব্যাকআপ ফাইলের বয়স (২৪ ঘণ্টার কম) ও আকার (> 0 বাইট)
ls -lht /home/scalenow/backups/*.sql* | head -n 5
```

---

## ২. ডেটাবেস ইন্টিগ্রিটি চেক (সিমুলেশনে যাচাইকৃত কমান্ড)
`business_wallets`, `token_ledger`, `products`, `product_variants`, `orders`, `finance_accounts`, `finance_transactions` এবং `finance_sync_failures` একসাথে যাচাই:

```bash
cd /home/scalenow/skaleupbd
/usr/local/bin/ea-php84 artisan tinker --execute='
use Illuminate\Support\Facades\DB;

echo "1. Unresolved Finance Sync Failures: " . DB::table("finance_sync_failures")->whereNull("resolved_at")->count() . "\n";
echo "2. Wallet vs Token Ledger Mismatches: " . DB::select("SELECT COUNT(*) c FROM business_wallets bw LEFT JOIN (SELECT business_id, SUM(amount) s FROM token_ledger GROUP BY business_id) tl ON bw.business_id = tl.business_id WHERE bw.balance != COALESCE(tl.s, 0)")[0]->c . "\n";
echo "3. Negative Product Stock Rows: " . DB::table("products")->where("stock_qty", "<", 0)->count() . "\n";
echo "4. Negative Variant Stock Rows: " . DB::table("product_variants")->where("stock_qty", "<", 0)->count() . "\n";
echo "5. Duplicate Invoice Numbers (per shop): " . count(DB::select("SELECT business_id, invoice_no, COUNT(*) c FROM orders GROUP BY business_id, invoice_no HAVING c > 1")) . "\n";

$accSum = DB::select("
    SELECT ROUND(SUM(fa.opening_balance + COALESCE(t.net, 0)), 2) AS total_cash_bank
    FROM finance_accounts fa
    LEFT JOIN (
        SELECT account_id, SUM(CASE WHEN direction = '\''in'\'' THEN amount ELSE -amount END) AS net
        FROM finance_transactions
        WHERE voided_at IS NULL
        GROUP BY account_id
    ) t ON t.account_id = fa.id
    WHERE fa.active = 1
")[0]->total_cash_bank ?? 0;
echo "6. All Active Accounts Balance Sum (BDT): " . $accSum . "\n";
'
```
- **প্রত্যাশিত ফল:** আইটেম ১–৫ প্রতিদিন **`0`** থাকতে হবে। যেকোনো একটি `> 0` হলে সাথে সাথে রুট কজ তদন্ত করুন।

---

## ৩. ফেল্ড জব পরীক্ষা ও নিরাপদ রিট্রাই নীতি (**সব জবে অন্ধভাবে `queue:retry all` চালাবেন না**)
```bash
cd /home/scalenow/skaleupbd
/usr/local/bin/ea-php84 artisan queue:failed

# প্রতিটি ফেল্ড জবের ক্লাস ও ত্রুটির সারসংক্ষেপ দেখুন
/usr/local/bin/ea-php84 artisan tinker --execute='
foreach (Illuminate\Support\Facades\DB::table("failed_jobs")->orderByDesc("id")->limit(20)->get() as $f) {
    $p = json_decode($f->payload, true);
    $firstLine = strtok((string) $f->exception, "\n");
    echo "#{$f->id} [{$f->queue}] {$p[\"displayName\"]} @ {$f->failed_at} => {$firstLine}\n";
}
'
```
- **বাধ্যতামূলক সতর্কতা:**
  - কখনোই অন্ধভাবে `php artisan queue:retry all` চালাবেন না।
  - **পার্শ্বপ্রভাবযুক্ত জব (SMS ক্যাম্পেইন, অর্ডার SMS, কাস্টমার নোটিফিকেশন, ইমেইল OTP, পেমেন্ট ওয়েবহুক):** আগে ত্রুটি পড়ে নিশ্চিত হোন মেসেজ/অর্ডার ইতিমধ্যে যায়নি তো! সন্দেহ থাকলে ডুপ্লিকেট SMS বা ডাবল চার্জ এড়াতে `queue:forget <id>` দিয়ে বাতিল করুন এবং হাতে সিদ্ধান্ত নিন।
  - **শুধু আইডেমপোটেন্ট জব (যেমন `PushWooStockJob`, `RefreshFraudCheckJob`, `ImportWooProductsJob`):** ত্রুটি সমাধানের পর নির্দিষ্ট আইডি দিয়ে `php artisan queue:retry <uuid>` চালান।

---

## ৪. WooCommerce ও কুরিয়ার ওয়েবহুক স্বাস্থ্য
- `/admin/sellers` থেকে সক্রিয় WooCommerce সেলারদের কানেকশন স্ট্যাটাস `active` ও `failure_count = 0` আছে কি না দেখুন।
- কুরিয়ার লেজারে ৭ দিনের বেশি বকেয়া থাকলে Work Inbox-এ অ্যালার্ট তৈরি হয়েছে কি না দেখুন।
