# Scalenow Bd — স্বাধীন Decimal Oracle নকশা (`ORACLE_DESIGN.md`)

**লক্ষ্য (নিয়ম ১.৮):** অ্যাপের দেখানো কোনো মোট সংখ্যা থেকে প্রত্যাশা তৈরি করা যাবে না। আমাদের করা প্রতিটি ব্রাউজার অ্যাকশন (ইভেন্ট তালিকা) থেকে `e2e/oracle.mjs` (`decimal.js`, 2-decimal half-up rounding) স্বাধীনভাবে প্রত্যাশিত **টাকা (ব্যালেন্স, ক্যাশ ফ্লো, P&L, Financial Position, পাওনা/দেনা)**, **স্টক**, ও **পয়েন্ট** হিসাব করবে। সিস্টেমের আউটপুটের সাথে `0.00` এর বেশি যেকোনো পার্থক্য সরাসরি **FAIL**।

---

## ১. ফর্মুলার উৎস ও অনুমান
উৎস: `e8aa20b:docs/finance/FINANCE_DESIGN.md` এবং বর্তমান সার্ভিস (`FinanceService`, `FinanceReportingService`, `InventoryValuationService`, `TokenService`, `OrderService`, `PosService`, `PurchaseService`, `SettlementService`)।

### নির্ধারিত অনুমান (Assumptions)
1. **মুদ্রা ও প্রিসিশন:** BDT (`৳`), সব গণনা `decimal.js` দিয়ে ২ দশমিক স্থানে `ROUND_HALF_UP`।
2. **টাইমজোন:** সব তারিখ ও দিন-সীমানা `Asia/Dhaka` (`UTC+6`)। `23:55` আজকের দিন, `00:05` পরের দিন।
3. **আয়ের ভিত্তি (P&L):** ডেলিভারি তারিখ (`delivered_at`)। শুধু `status = 'Delivered'` ও `is_history = false` অর্ডার।
4. **COGS (পণ্যের খরচ):** `itemUnitCost(item) * qty`, ক্রয়মূল্যের অগ্রাধিকার: `order_items.cost > 0` -> `variant.cost > 0` -> `product.cost > 0` -> কম্বো কম্পোনেন্টের যোগফল -> `0`।
5. **কুরিয়ার চার্জ ও RTO:** শুধু কুরিয়ার-বুকড অর্ডার (`courier_method_id IS NOT NULL`)। হ্যান্ড-ডেলিভারি ও POS-এর কুরিয়ার চার্জ `0.00`।
6. **অভ্যন্তরীণ ট্রান্সফার / ডিপোজিট / উইথড্রয়াল:** অ্যাকাউন্ট ব্যালেন্সে যোগ/বিয়োগ হয়, কিন্তু ক্যাশ ফ্লো External In/Out এবং P&L আয়/ব্যয়ে গণনা হয় না।
7. **ক্রয়-বিল (Purchase):** `source='purchase'` পেমেন্ট ক্যাশ আউটফ্লো হিসেবে অ্যাকাউন্ট ব্যালেন্স কমায়, কিন্তু P&L OpEx-এ যায় না (কারণ পণ্যের খরচ বিক্রি হলে COGS হিসেবে P&L-এ আসে)।
8. **Void / Reversal:** অ্যাপেন্ড-অনলি; মূল সারি `T` এবং বিপরীত সারি `R` দুটোই অ্যাকাউন্ট ব্যালেন্স ও রানিং ব্যালেন্সে থাকে এবং যোগফল `0.00` করে।
9. **পয়েন্ট:** প্রতি ইউনিক অর্ডার তৈরিতে `-1` (`points_per_order`)। ক্যানসেল/রিটার্ন/ডিলিটে পয়েন্ট ফেরত হয় না। মাসিক/কাস্টম প্যাক কিনলে আগের ব্যালেন্স রিপ্লেস হয়; বার্ষিক ওয়ালেট বা ম্যানুয়াল ক্রেডিটে ব্যালেন্স যোগ হয়।

---

## ২. কোর হিসাব সমীকরণ
1. **অ্যাকাউন্ট ব্যালেন্স:**
   `Balance(acc) = opening(acc) + SUM(in_txns) - SUM(out_txns)` (সব সারি, void + reversal সহ)
2. **ক্যাশ ফ্লো সমীকরণ:**
   `Closing = Opening + External_In - External_Out + Internal_Net` (প্রতি অ্যাকাউন্টে `Internal_Net` ট্রান্সফারসহ; মোট সব অ্যাকাউন্টে `Internal_Net = 0.00`)
3. **P&L সমীকরণ:**
   - `Revenue = SUM(Delivered.grand_total) - SUM(closed_month_pos_returns)`
   - `Gross_Profit = Revenue - COGS`
   - `Contribution = Gross_Profit - Courier_Cost - RTO_Loss`
   - `Net_Profit = Contribution + Other_Income - (Manual_OpEx + Ads_Delta + SMS_Cost + Damage_Loss + Warranty_Refunds + Optional_Platform_Bills)`
4. **ইনভেন্টরি ভ্যালুয়েশন:**
   - সাধারণ পণ্য: `max(0, qty) * cost`
   - ভ্যারিয়েন্ট পণ্য: `SUM(max(0, v.qty) * (v.cost > 0 ? v.cost : product.cost))` (প্যারেন্ট স্টক উপেক্ষিত)
   - কম্বো ও নিষ্ক্রিয় পণ্য: বাদ
5. **পাওনা ও দেনা:**
   - `Courier_Receivable = SUM(Delivered_Courier.cod - committed_charge) - SUM(allocations)`
   - `Supplier_Payable = SUM(purchases.total) - SUM(purchase_payments.amount)`
   - `POS_Due = SUM(Delivered_POS.due)`
   - `Customer_Advances = SUM(Open_NonPOS.advance)`

---

## ৩. স্ক্রিপ্ট কাঠামো (`e2e/`)
- `e2e/package.json`: নিজস্ব `decimal.js` ও `@playwright/test` (রুট `package.json` কখনো ছোঁয়া হবে না)।
- `e2e/oracle.mjs`: `ScalenowOracle` ক্লাস — ইভেন্ট (`openingBalance`, `packApproved`, `orderCreated`, `orderApproved`, `orderShipped`, `orderDelivered`, `orderCancelled`, `orderReturned`, `posSale`, `posDueCollect`, `posReturn`, `purchaseCreated`, `purchaseReceived`, `purchasePaid`, `manualTxn`, `transfer`, `voidTxn`, `courierSettled`) রেকর্ড করে এবং `snapshot()`-এ প্রতিটি অ্যাকাউন্ট ব্যালেন্স, স্টক, পয়েন্ট, P&L ও পাওনা/দেনা রিটার্ন করে।
- `e2e/allowlist.json`: জানা নন-এরর কনসোল নয়েজের তালিকা।
