# Scalenow Bd — সম্পূর্ণ প্রবাহ ও ডেটাবেস ম্যাপ (`FLOW_MAP.md`)

**তারিখ:** ২০২৬-১২-২৬ | **রিপো:** `sufuan/skaleupbd` (`ui-redesign`, HEAD `cea0e97`) | **ব্র্যান্ড:** Scalenow Bd

## মিডলওয়্যার স্ট্যাক ক্রম (`bootstrap/app.php`)
প্রতিটি ওয়েব রিকোয়েস্ট নিচের ক্রমে যায়:
`ForceHttps` -> `SecurityHeaders` -> `ResolveStorefrontHost` -> `SetLocale` -> `HandleInertiaRequests` -> `PlatformDynamicGate` -> `PermissionGate` -> `ViewAsReadOnly` -> `CheckInGate` -> `TokenGate` -> `SellerApprovalGate` -> `StoreSetupGate`

---

## ১. রেজিস্ট্রেশন ও সেলার ভেরিফিকেশন (OTP / ইমেইল)
- **প্রবেশপথ:** `GET/POST /register` (`?pack=N` সহ, `pack_id` বাধ্যতামূলক), `GET/POST /register/verify`, `POST /register/verify/resend`, `GET /account/status`
- **ছোঁয়া টেবিল:** `users`, `businesses` (`status='pending'`), `order_sources`, `message_templates`, `finance_categories`, `finance_accounts`, `courier_methods`, `settings`, `business_wallets` (`balance=0`), `seller_payment_claims` (`status='pending_payment'`), `registration_otps`, `app_notifications` (`business_id=null`), `sms_logs`
- **প্রত্যাশিত পার্শ্বপ্রভাব:**
  - `BusinessProvisioner::provision()` নতুন শপের সব মূল ডিফল্ট (Cash অ্যাকাউন্ট, ফিন্যান্স ক্যাটাগরি, অর্ডার সোর্স, SMS টেমপ্লেট, Manual কুরিয়ার, ৩৬টি Work Inbox রুল, ০-ব্যালেন্স ওয়ালেট ও প্রথম `pending_payment` ক্লেইম) স্বয়ংক্রিয়ভাবে তৈরি করে।
  - `registration.verify_enabled` চালু থাকলে `RegistrationVerificationService::begin()` ৬-সংখ্যার হ্যাশড OTP (১০ মিনিট মেয়াদ, সর্বোচ্চ ৫ চেষ্টা, ৬০ সেকেন্ড রিসেন্ড কুলডাউন) তৈরি করে এবং লগ/ইমেইল/SMS ডিসপ্যাচ করে।
  - `SellerApprovalGate` ভেরিফিকেশন শেষ না হওয়া পর্যন্ত `registration.verify*` ছাড়া সব রুট ব্লক করে, এবং `businesses.status='approved'` না হওয়া পর্যন্ত `account.status` ও `billing*` ছাড়া সব রুট ব্লক করে।

## ২. প্যাকেজ ও ম্যানুয়াল TrxID পেমেন্ট
- **প্রবেশপথ:**
  - সেলার: `GET /pricing`, `GET /billing`, `POST /billing/claims`, `POST /billing/claims/{claim}/submit` (অনলাইন পেমেন্ট গেটওয়ে UI সেলার প্যানেল থেকে হাইড করা আছে — কমিট `e8aa20b`)।
  - অ্যাডমিন: `GET /admin/claims`, `POST /admin/claims/{claim}/approve`, `POST /admin/claims/{claim}/reject`, `POST /admin/sellers/{business}/approve`, `POST /admin/sellers/{business}/reject`।
- **ছোঁয়া টেবিল:** `point_packs`, `seller_payment_claims`, `seller_payments`, `business_wallets`, `token_ledger`, `businesses`, `seller_decision_logs`, `app_notifications`
- **প্রত্যাশিত পার্শ্বপ্রভাব:**
  - `PaymentClaimService::submitPayment()` TrxID নরমালাইজ করে, `lockForUpdate` ট্রানজ্যাকশনে `seller_payment_claims` ও `call_payments` জুড়ে `(method, trx_id)` ইউনিক চেক করে, স্ট্যাটাস `pending_review` করে এবং অ্যাডমিনকে নোটিফিকেশন দেয়।
  - `PaymentClaimService::approve()` ক্লেইমে ফ্রোজেন স্ন্যাপশট (দাম, পয়েন্ট, মেয়াদ, অনবোর্ডিং ফি) ব্যবহার করে `TokenService::purchase()` চালায় (ফলে পরে প্যাকেজ এডিট করলেও আগের ক্লেইম প্রভাবিত হয় না), `seller_payments` ও `token_ledger` লেখে, ওয়ালেট আপডেট করে, ক্লেইম `approved` করে এবং `pending` শপকে স্বয়ংক্রিয়ভাবে `approved` করে।
  - অ্যাডমিন প্রথমবার `/admin/sellers` থেকে ১-ক্লিক **Approve Seller** চাপলে `settleFirstClaimOnApproval()` একই ক্লিকে রেজিস্ট্রেশন প্যাকের পয়েন্টস যোগ করে দেয় (পরবর্তীতে রিজেক্ট/সাসপেন্ড করে রিস্টোর করলে ফ্রি ক্রেডিট হয় না)।

## ৩. পয়েন্টের নিয়ম (`App\Services\TokenService`)
- **প্রবেশপথ:** `OrderService::create()` এর ভেতর `deductForOrder($order)` (`idempotency_key = "deduct:order:{$order->id}"`)।
- **ছোঁয়া টেবিল:** `business_wallets` (`lockForUpdate`), `token_ledger`
- **নিয়ম ও পার্শ্বপ্রভাব:**
  - প্রতি ইউনিক অর্ডার তৈরিতে ডিফল্ট `1` পয়েন্ট (`pricing.points_per_order`) কাটে। ডাবল ক্লিক বা retry-তে দ্বিতীয়বার কাটে না।
  - অর্ডার ক্যানসেল, রিটার্ন বা ডিলিট হলে পয়েন্ট ফেরত দেওয়া হয় না।
  - ব্যালেন্স ০ হলে বা মেয়াদ শেষ হলে `InsufficientTokensException` হয়; `TokenGate` সেলারকে ভিউ-অনলি করে (নতুন অর্ডার/মিউটেশন `402`/রিডাইরেক্ট), তবে আগের অর্ডারের লাইফসাইকেল (`orders.approve`, `orders.bulkStatus`, `orders.update`, `delivery.*`, `billing.*`) চালু থাকে।
  - `pricing:expire-cycles` দৈনিক ক্রন মেয়াদোত্তীর্ণ মাসিক (৩০ দিন) ও বার্ষিক (১২ মাস) ওয়ালেট `reset` এন্ট্রি দিয়ে শূন্য করে।
  - **উল্লেখ্য (অমিল নোট):** `StorefrontPublicController::order()` শূন্য পয়েন্টে `storefront.unable` ভিউ দেখায়; বাইরের WooCommerce/API ওয়েবহুক অর্ডার শূন্য পয়েন্টেও ব্লক হয় না (`ExternalOrderController` / `WooOrderIntake`) — ফেজ ৩ক-এ যাচাই হবে।

## ৪. স্টোর সেটআপ গেট (`App\Http\Middleware\StoreSetupGate`)
- **প্রবেশপথ:** `GET /storefront/setup`, `GET /storefront/wizard`, `POST /storefront/onboarding`, `POST /storefront/wizard/publish`
- **ছোঁয়া টেবিল:** `storefronts`, `storefront_onboarding`, `storefront_pages`, `storefront_page_versions`
- **পার্শ্বপ্রভাব:** নতুন অ্যাপ্রুভড সেলারের স্টোর সেটআপ সম্পূর্ণ না হওয়া পর্যন্ত সাইডবার লক থাকে এবং `storefront.*`, `integrations.*`, `billing*`, `account.status`, `logout` ছাড়া অন্য রুটে `/storefront/setup`-এ রিডাইরেক্ট হয়। হোস্টেড স্টোর তৈরি, Woo/API কানেকশন, অথবা অর্ডার/প্রোডাক্ট/চ্যানেল অ্যাক্টিভিটি হলে গেট আনলক হয়।

## ৫. স্টোরফ্রন্ট উইজার্ড ও পাবলিক অর্ডার
- **প্রবেশপথ:**
  - সেলার: `/storefront`, `/storefront/wizard`, `/storefront/edit`, `/storefront/pages*`, `/storefront/settings`, `/storefront/connect`, `/storefront/domains*`
  - কাস্টমার (অতিথি): সাবডোমেইন `/` (বা সিমুলেশনে `/shop/{slug}`), `/p/{product}`, `POST /order` (`throttle:30,1`), `/order-success/{invoice}?t={success_token}`, `GET/POST /report`
- **ছোঁয়া টেবিল:** `storefronts`, `storefront_pages`, `storefront_domains`, `storefront_daily_stats`, `storefront_reports`, `orders`, `order_items`, `customers`, `token_ledger`, `app_notifications`
- **পার্শ্বপ্রভাব:** `POST /order` ব্রাউজারের পাঠানো দাম/মোট উপেক্ষা করে সার্ভার-সাইড প্রোডাক্ট দাম ও ডেলিভারি চার্জ দিয়ে `OrderService::create()` চালায়, `idempotency_key` ক্যাশ লক দিয়ে ডাবল সাবমিট আটকায়, `success_token` তৈরি করে, ১ পয়েন্ট কাটে এবং `storefront_daily_stats` বাড়ায়।

## ৬. অর্ডার ও POS
- **প্রবেশপথ:**
  - অর্ডার: `/orders`, `/orders/create`, `/orders/{order}`, `/orders/{order}/approve`, `/orders/bulk-status`, `/orders/pos`, `/orders/autopick`, `/orders/autocall`, `/orders/block-list`, `/orders/preorders`, `/orders/{order}/invoice`, `/orders/{order}/packing-slip`
  - POS: `GET/POST /pos`, `/pos/lookup`, `/pos/customer`, `POST /pos/orders/{order}/payments`, `POST /pos/orders/{order}/return`
- **ছোঁয়া টেবিল:** `orders`, `order_items`, `order_status_history`, `order_activities`, `order_sources`, `ip_phone_blocks`, `pos_payments`, `pos_returns`, `pos_return_items`, `stock_ledger`, `token_ledger`, `finance_transactions`, `order_finance_snapshots`
- **পার্শ্বপ্রভাব:**
  - অর্ডার তৈরি -> ইউনিক ধারাবাহিক `invoice_no`, কাস্টমার আপসার্ট, ১ পয়েন্ট কাটে, অগ্রিম থাকলে `advance-order-{id}` ফাইন্যান্সে পোস্ট হয়।
  - `approve()` -> স্টক রিজার্ভ (`reserved_qty` + `stock_ledger`); `Shipped` -> স্টক `ship_out`; `Delivered` (হ্যান্ড ডেলিভারি) -> `cod-order-{id}` ক্যাশে পোস্ট; `Returned`/`Cancelled` -> স্টক রিলিজ/রিস্টক।
  - POS বিক্রি -> `source='POS'`, `Delivered`, স্টক কাটে, ১ পয়েন্ট কাটে, প্রতি পেমেন্ট লেগ (`Cash`/`bKash`/`Nagad`/`Bank`, `Credit` বাদে) নিজস্ব অ্যাকাউন্টে `pos-pay-{id}` হিসেবে ফাইন্যান্সে পোস্ট হয়।

## ৭. ইনভেন্টরি ও পারচেজ
- **প্রবেশপথ:**
  - ইনভেন্টরি: `/inventory/dashboard`, `/inventory/products*`, `/inventory/ledger`, `/inventory/reconcile`, `/inventory/branches`, `/inventory/transfers`, `/inventory/warranty`
  - পারচেজ: `/purchase`, `/purchases*`, `/purchases/quick`, `/purchases/{purchase}/receive`, `/purchases/{purchase}/pay`, `/suppliers*`
- **ছোঁয়া টেবিল:** `products`, `product_variants`, `product_categories`, `product_brands`, `combo_components`, `branches`, `branch_stock`, `stock_ledger`, `stock_transfers`, `warranty_claims`, `suppliers`, `purchases`, `purchase_items`, `purchase_payments`, `purchase_attachments`, `finance_transactions`
- **পার্শ্বপ্রভাব:** রিসিভ করলে স্টক ও অ্যাভারেজ কস্ট আপডেট হয় (`stock_ledger`); নষ্ট পণ্য স্টকে ঢোকে না (`supplier` হলে পেয়েবল কমে, `seller` হলে ক্ষতি); পেমেন্টে সাপ্লায়ার ক্রেডিট FIFO আগে কাটে, বাকি টাকা `source='purchase'` হিসেবে ক্যাশ আউটফ্লো হয় (P&L OpEx-এ ডাবল-কাউন্ট হয় না)।

## ৮. ডেলিভারি ও কুরিয়ার
- **প্রবেশপথ:** `/delivery/ready`, `/delivery/send*`, `/delivery/parcels`, `/delivery/scan`, `/delivery/ledger`, `/delivery/invoice`, `/delivery/payments`, `/settings/couriers*`
- **ছোঁয়া টেবিল:** `courier_methods`, `courier_pickup_stores`, `courier_assignment_rules`, `courier_booking_logs`, `courier_webhook_claims`, `scan_events`, `courier_settlements`, `courier_settlement_allocations`, `courier_payments`, `orders`, `order_finance_snapshots`, `finance_transactions`
- **পার্শ্বপ্রভাব:** ক্রেডেনশিয়াল ছাড়া বুকিংয়ে পরিষ্কার বাংলা এরর দেয় (অর্ডার স্ট্যাটাস নষ্ট হয় না); শিপড হলে `order_finance_snapshots`-এ কুরিয়ার চার্জ ফ্রিজ হয়; COD সেটেলমেন্টে `courier-payment-{id}` শুধু নতুন অ্যালোকেটেড টাকার জন্য পোস্ট হয়।

## ৯. ফাইন্যান্স ও রিপোর্ট
- **প্রবেশপথ:** `/finance`, `/finance/accounts`, `/finance/transactions*`, `/finance/income-expense`, `/finance/cash-flow`, `/finance/close-month`, `/finance/daily-close`, `/reports`, `/reports/{order|courier|product|employee|call|customer|financial-position|aging|valuation}`
- **ছোঁয়া টেবিল:** `finance_accounts`, `finance_categories`, `finance_transactions`, `daily_closings`, `order_finance_snapshots`, `finance_ad_spend_snapshots`, `finance_sync_failures`
- **পার্শ্বপ্রভাব:** অ্যাপেন্ড-অনলি লেজার (`void` করলে বিপরীত `reversal:txn:{id}` এন্ট্রি পড়ে); `close-month` দিয়ে মাস লক হয়; `daily-close`-এ `abs(diff) > 0.01` হলে Work Inbox-এ `finance_mismatch` ইভেন্ট তৈরি হয়।

## ১০. HRM, Work Inbox, Task & Follow-up, Marketing, Customers, Billing, Settings
- **HRM:** `/hrm`, `/hrm/attendance`, `/hrm/departments`, `/hrm/payroll`, `/hrm/settings` -> `attendance_records`, `leave_requests`, `departments`, `shifts`, `sops`, `payroll_runs`, `payroll_items`, `finance_transactions` (বেতন পেড হলে)।
- **Work Inbox:** `/work-inbox/control`, `/work-inbox/my`, `/work-inbox/settings` -> `work_tasks`, `work_events` (`workinbox:run` প্রতি ৫ মিনিটে ৩৬টি রুল চালায়)।
- **Task & Follow-up:** `/tasks/board`, `/tasks/cockpit`, `/tasks/follow-ups`, `/tasks/my-follow-ups`, `/tasks/performance` -> `team_tasks`, `follow_ups` (পূর্ণ প্রোডাকশন মডিউল — প্লেসহোল্ডার নয়)।
- **Marketing & Ads:** `/marketing/overview`, `/marketing`, `/marketing/sms`, `/marketing/coupons`, `/marketing/report`, `/ads/*` -> `coupons`, `sms_campaigns`, `sms_logs`, `sms_wallet_ledger`, `ad_campaigns`, `pixel_events`।
- **Customers:** `/customers*` -> `customers`, `customer_loyalty_ledgers`, `ip_phone_blocks`।
- **Settings:** `/settings` (`?group=&tab=`) -> `settings`, `settings_changes`, `platform_settings`, `roles`, `role_change_logs`, `user_devices`, `courier_methods`, `channel_connections`, `whatsapp_accounts`, `ai_rules`, `knowledge_entries`, `policies`।
- **Platform Admin:** `/dashboard`, `/admin`, `/admin/sellers*`, `/admin/claims*`, `/admin/storefronts*`, `/settings` (প্ল্যাটফর্ম স্টুডিও)।
