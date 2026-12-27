# Scalenow Bd — প্রথম সপ্তাহের অটোমেটেড ও দৈনিক মনিটরিং গাইড (`FIRST_WEEK_MONITORING.md`)

**হালনাগাদ:** ২০২৬-১২-২৬ (অটোমেটেড `monitor:health` কমান্ড + ১৫ মিনিট শিডিউল + JSON লগ ও অ্যালার্টসহ)

## ০. সম্পূর্ণ অটোমেটেড মনিটরিং (`php artisan monitor:health` — প্রতি ১৫ মিনিটে স্বয়ংক্রিয়)
`routes/console.php`-এ `monitor:health --alert` প্রতি ১৫ মিনিটে স্বয়ংক্রিয়ভাবে চলে এবং একসাথে সব মডিউল (ফাইন্যান্স ডাবল-পোস্টিং/সিঙ্ক/ব্যালেন্স, ওয়ালেট-লেজার, ডুপ্লিকেট ইনভয়েস, ঋণাত্মক/ওভার-রিজার্ভ স্টক, WooCommerce, কুরিয়ার, AI/মেসেজিং, ইমেইল SMTP এরর, SMS, কল সেন্টার, `failed_jobs`, `laravel.log` এরর, ডিস্ক ও ব্যাকআপ) পরীক্ষা করে:

- **সর্বশেষ পূর্ণ স্ট্যাটাস (মিউজ AI বা যেকোনো এজেন্টের পড়ার জন্য):** `storage/logs/health-latest.json`
- **শুধু ধরা পড়া সমস্যার হিস্ট্রি লগ:** `storage/logs/health-alerts.jsonl`
- **তাৎক্ষণিক রান (যেকোনো সময় JSON দেখতে):**
  ```bash
  cd /home/scalenow/skaleupbd
  /usr/local/bin/ea-php84 artisan monitor:health --json
  ```
- **তাৎক্ষণিক ইমেইল বা ওয়েবহুক অ্যালার্ট চালু করতে (`.env`-এ ঐচ্ছিক কী):**
  - `MONITOR_ALERT_EMAIL=your-real-email@gmail.com` (কোনো `WARN`/`CRITICAL` পেলেই ইমেইলে অ্যালার্ট যাবে, স্প্যাম ঠেকাতে ১ ঘণ্টা কুলডাউনসহ)
  - `MONITOR_WEBHOOK_URL=https://...` (মিউজ AI বা Telegram বটের ওয়েবহুক URL দিলে সাথে সাথে JSON পুশ হবে)
  - `MONITOR_WEBHOOK_SECRET=...` (ঐচ্ছিক HMAC-SHA256 `X-Monitor-Signature` হেডার)

---

পাইলট লঞ্চের প্রথম ৭ দিন হাতে যাচাই করতে চাইলে নিচের চেকগুলো ব্যবহার করুন (মোট ৫ মিনিট):

---

## ১. অ্যাপ্লিকেশন লগ, ডিস্ক স্পেস ও ব্যাকআপের বয়স/আকার চেক
```bash
cd /home/scalenow/skaleupbd   # প্রোডাকশন ডিরেক্টরি

# সর্বশেষ লগ এরর (কখনো সিক্রেট শেয়ার করবেন না)
tail -n 50 storage/logs/laravel.log

# ডিস্কের জায়গা (৮৫%-এর উপরে গেলে পুরোনো ব্যাকআপ/লগ রোটেট করুন)
df -h /home/scalenow

# সর্বশেষ ডেটাবেস ও storage/app ব্যাকআপের বয়স (< ২৪ ঘণ্টা) ও আকার (> 0 বাইট)
ls -lht /home/scalenow/backups/prod_* | head -n 6
```

---

## ২. কোর, স্টক, ওয়ালেট ও ফাইন্যান্স ইন্টিগ্রিটি চেক (সিমুলেশনে যাচাইকৃত)
```bash
cd /home/scalenow/skaleupbd
/usr/local/bin/ea-php84 artisan tinker --execute='
use Illuminate\Support\Facades\DB;

echo "1. Unresolved Finance Sync Failures: " . DB::table("finance_sync_failures")->whereNull("resolved_at")->count() . "\n";
echo "2. Wallet vs Token Ledger Mismatches: " . DB::select("SELECT COUNT(*) c FROM business_wallets bw LEFT JOIN (SELECT business_id, SUM(amount) s FROM token_ledger GROUP BY business_id) tl ON bw.business_id = tl.business_id WHERE bw.balance != COALESCE(tl.s, 0)")[0]->c . "\n";
echo "3. Negative Product Stock Rows: " . DB::table("products")->where("stock_qty", "<", 0)->count() . "\n";
echo "4. Negative Variant Stock Rows: " . DB::table("product_variants")->where("stock_qty", "<", 0)->count() . "\n";
echo "5. Over-reserved Products (reserved > stock): " . DB::table("products")->whereColumn("reserved_qty", ">", "stock_qty")->count() . "\n";
echo "6. Over-reserved Variants (reserved > stock): " . DB::table("product_variants")->whereColumn("reserved_qty", ">", "stock_qty")->count() . "\n";
echo "7. Duplicate Invoice Numbers (per shop): " . count(DB::select("SELECT business_id, invoice_no, COUNT(*) c FROM orders GROUP BY business_id, invoice_no HAVING c > 1")) . "\n";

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
echo "8. All Active Accounts Balance Sum (BDT): " . $accSum . "\n";
'
```
- **প্রত্যাশিত ফল:** আইটেম ১–৭ প্রতিদিন **`0`** থাকতে হবে। যেকোনো একটি `> 0` হলে সাথে সাথে রুট কজ তদন্ত করুন।

---

## ৩. AI, মেসেজিং ইনবক্স ও সোশ্যাল চ্যানেল দৈনিক স্বাস্থ্য চেক (সিমুলেশন স্কিমা-যাচাইকৃত)
```bash
cd /home/scalenow/skaleupbd
/usr/local/bin/ea-php84 artisan tinker --execute='
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

$since = now()->subDay();
echo "1. Scheduler Heartbeat (must be within ~2 min): " . (Cache::get("ai:heartbeat:scheduler") ?? "MISSING!") . "\n";
echo "2. Global AI Force-Legacy Switch: " . (app(\App\Services\Ai\SellerAiSettingsService::class)->isForceLegacyAll() ? "ON (EMERGENCY)" : "OFF (Normal)") . "\n";

$runs = DB::table("ai_runs")->where("created_at", ">=", $since);
echo "3. AI Runs (last 24h): total=" . (clone $runs)->count()
    . ", avg_latency_ms=" . round((float) ((clone $runs)->avg("latency_ms") ?? 0))
    . ", cost_bdt=" . round((float) ((clone $runs)->sum("cost_bdt") ?? 0), 2) . "\n";

$usageErr = DB::table("ai_usage_logs")->where("created_at", ">=", $since)->where("status", "!=", "ok")->count();
$usageTot = DB::table("ai_usage_logs")->where("created_at", ">=", $since)->count();
$usageBdt = round((float) DB::table("ai_usage_logs")->where("created_at", ">=", $since)->sum("cost_bdt"), 2);
echo "4. LLM Usage (last 24h): calls={$usageTot}, errors={$usageErr}, cost_bdt={$usageBdt}\n";

$openHandoffs = DB::table("handoffs")->whereNull("resolved_at")->count();
$slaBreach = DB::table("handoffs")->whereNull("resolved_at")->whereNotNull("sla_due_at")->where("sla_due_at", "<", now())->count();
echo "5. Handoffs: open={$openHandoffs}, sla_breached={$slaBreach}\n";

$chErr = DB::table("channel_connections")->whereNull("disconnected_at")->whereNotNull("last_error")->where("last_error", "!=", "")->count();
$waBad = DB::table("whatsapp_accounts")->whereNull("disconnected_at")->where("token_status", "!=", "valid")->whereNotNull("token_status")->count();
echo "6. Channels Health: channel_errors={$chErr}, whatsapp_token_issues={$waBad}\n";
'
```
- **অ্যাকশন ট্রিগার (পাইলট AI ও মেসেজিং):**
  - `Scheduler Heartbeat` ৫ মিনিটের বেশি পুরোনো হলে cPanel-এ `schedule:run` ক্রন চেক করুন।
  - `LLM errors` বা `cost_bdt` হঠাৎ অস্বাভাবিক বাড়লে অ্যাডমিন `Settings -> AI Integration` থেকে সংশ্লিষ্ট শপের দৈনিক ক্যাপ বা প্রয়োজনে জরুরি `Force Legacy` সাময়িকভাবে ব্যবহার করে রুট কজ দেখুন।
  - `channel_errors > 0` বা `whatsapp_token_issues > 0` হলে সংশ্লিষ্ট সেলারের টোকেন রিকানেক্ট করান।

---

## ৪. ফেল্ড জব পরীক্ষা ও নিরাপদ রিট্রাই নীতি (**কখনো অন্ধভাবে `queue:retry all` চালাবেন না**)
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
  - **পার্শ্বপ্রভাবযুক্ত জব (AI কাস্টমার রিপ্লাই ডিসপ্যাচ, SMS ক্যাম্পেইন, অর্ডার SMS, কাস্টমার নোটিফিকেশন, ইমেইল OTP):** আগে ত্রুটি পড়ে নিশ্চিত হোন কাস্টমার ইতিমধ্যে মেসেজ পায়নি তো! সন্দেহ থাকলে ডাবল-মেসেজ এড়াতে `queue:forget <id>` দিয়ে বাতিল করুন এবং হাতে সিদ্ধান্ত নিন।
  - **শুধু আইডেমপোটেন্ট জব (যেমন `PushWooStockJob`, `RefreshFraudCheckJob`, `ImportWooProductsJob`):** ত্রুটি সমাধানের পর নির্দিষ্ট আইডি দিয়ে `php artisan queue:retry <uuid>` চালান।

---

## ৫. WooCommerce, কুরিয়ার ও সাপ্তাহিক অফ-সার্ভার ব্যাকআপ
- `/admin/sellers` থেকে সক্রিয় WooCommerce সেলারদের কানেকশন স্ট্যাটাস `active` ও `failure_count = 0` আছে কি না দেখুন।
- কুরিয়ার লেজারে ৭ দিনের বেশি বকেয়া থাকলে Work Inbox-এ অ্যালার্ট তৈরি হয়েছে কি না দেখুন।
- **সাপ্তাহিক কাজ:** প্রতি সপ্তাহে ১ বার সর্বশেষ `prod_db_*.sql.gz` ও `prod_storage_*.tar.gz` অফ-সার্ভার স্টোরেজে কপি করুন এবং `gunzip -t` চালান।
