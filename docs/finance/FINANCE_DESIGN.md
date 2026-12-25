# Step 0.4 & 0.5: Finance Module Architecture & Accounting Design Specification (`docs/finance/FINANCE_DESIGN.md`)

**Status:** Awaiting Owner Approval before Step 1 begins.  
**Scope:** Accounting-grade Ledger Engine, Money-Flow Integration, Permissions, Precision Display, and `finance:reset-demo`.

---

## Part I — Complete Money-Flow Inventory (Step 0.4: Current State vs Gaps)

| # | Event | Trigger Code Today | Current Finance Posting (Account, Amount, Date, Category, Source, Idempotency) | Missing / Broken Today |
|---|---|---|---|---|
| 1 | **Order advance received** | `OrderService::create()` (`:348`), `OrderController::update()` | `FinanceService::syncOrderAdvance()` -> `advance_account_id` or first `mobile` account; `type=advance`, `source=order`, `ref_type=order`, `key=advance-order-{id}`, `txn_date=Dhaka today` | Swallows exceptions (`P0-9`); `restoreDeletion()` misses it (`P0-10`). |
| 2 | **Order delivered with hand COD** | `OrderService::transition()` -> `syncOrderDeliveryMoney()` | `defaultCashAccount()`, `amount=max(0, grand_total - advance)`, `type=cod_received`, `source=order`, `key=cod-order-{id}` | Skipped on direct `create(status=Delivered)` and Admin `update()` on Delivered (`P0-10`); P&L wrongly deducts `delivery_charge` as courier expense (`P0-6`). |
| 3 | **COD received from courier (manual)** | `FinanceController::storeTransaction(kind=courier_payout)` | Posts `type=courier_payout, source=manual` directly to chosen account | Does NOT update `CourierSettlement`/`CourierLedger` -> later upload/API pull double-counts cash (`P0-6`). |
| 4 | **Courier statement upload** | `SettlementService::matchUpload()` (`:310-370`) | Creates `CourierPayment` -> `syncCourierPayment()` (`type=courier_payout, source=courier, key=courier-payment-{id}`) | Posts raw `$paidTotal` even when `$allocatedTotal=0` (double-posts!); date uses UTC `now()->toDateString()` (`P0-6`). |
| 5 | **Courier API settlement pull** | `SettlementService::pullSettlements()` (`:382-455`) | Creates `CourierSettlement` + `CourierPayment` -> `syncCourierPayment()` | No tx/lock (race double-post); Steadfast `Unpaid` then `Paid` skipped forever (`P0-6`); UTC paid_at date. |
| 6 | **Courier charge & RTO loss** | Derived dynamically in `FinanceService::figures()` via `SettlementService::committedCharge()` | No DB snapshot; reads live `CourierMethod::chargeFor()` | Changing courier rate rewrites all historical P&L (`P0-6`); hand-delivery orders charged courier cost. |
| 7 | **POS cash / split / due sale** | `PosService::createSale()` (`:147-205`) | Calls `syncOrderAdvance()` only (1 entry for total `advance` into 1 `mobile` account!) | Cash & Split payments land in wrong account (`P0-5`); POS credit sales leak into Courier Ledger (`P0-6`). |
| 8 | **POS due collection** | `PosService::collectDue()` (`:207-235`) | Calls `syncOrderAdvance()` -> voids original day's advance & reposts combined total dated TODAY | Corrupts original day's cash flow & daily closing (`P0-5`). |
| 9 | **POS return (restock & non-restock)** | `PosService::returnOrExchange()` (`:262-336`) | Mutates `orders` & `order_items.qty` in place; re-syncs advance | Retroactively alters closed-month P&L; non-restocked defective return sets `qty=0` -> COGS=0, profit overstated (`P0-5`). |
| 10 | **Order cancel / refund advance / reopen / delete / restore** | `OrderService::transition()`, `OrderController::destroy()`, `SettingsController::restoreDeletion()` | Cancel calls `refundOrderAdvance()` (`type=advance_refund`); Delete voids advance | Refund leaves `orders.advance > 0` so Reopen double-deducts advance; Restore never re-posts advance (`P0-10`). |
| 11 | **Purchase bill, supplier payment, supplier credit** | `PurchaseController::store()`, `PurchaseService::payPurchase()`, `paySupplier()` | Posts `type=expense, source=purchase, key=purpay-{biz}-{uniqid()}` | `store()` double-pays over credit; separate tx; silent skip if no account; race overpayment (`uniqid`); allows inactive account; voucher prints `"Cash"`; I&E mixes with OpEx (`P0-7`). |
| 12 | **Quick stock** | `PurchaseService::createQuickStock()` | Updates stock & WAC only; **NO Finance/Supplier entry** | Stock value rises with zero money trail (`P0-7`). |
| 13 | **Goods received damaged** | `PurchaseService::receive()` (`qty_damaged`) | Logs `qty_damaged` & withholds stock; **NO payable reduction or loss entry** | Supplier payable remains 100% including damaged units (`P0-7`). |
| 14 | **Inventory damage & wastage** | `StockService::damage()` (`:356-393`) | Writes `stock_ledgers` (`value_impact`) only; **NO Finance entry** | Damage loss never appears in P&L (`P1-3`). |
| 15 | **Warranty claim refund** | `InventoryOpsController::updateClaim()` -> `FinanceService::refundWarrantyClaim()` | Posts `type=expense, source=warranty, key=warranty-refund:claim:{id}` | Uses undiscounted unit price, ignores qty/variant, wrong account fallback, never voids on reopen (`P1-3`). |
| 16 | **Marketing SMS spend** | `SmsWalletService::capture()` / `refund()` (`sms_wallet_ledger`, integer paisa) | **NO Finance posting or P&L inclusion** | SMS spend missing from P&L despite label mentioning SMS (`P1-3`). |
| 17 | **Meta / Ad spend (manual & synced)** | `MetaAdsService::recordSpend()`, `voidSpend()`, `syncedSpendBetween()` | Manual: `source=ads, ref_type=ad_spend:{platform}`; Synced: derived in P&L | Manual Finance `"Ad"` entry double-counts with synced Meta; current USD rate rewrites history; >90d lost; `voidSpend` skips month lock (`P1-2`). |
| 18 | **Payroll** | `PayrollService::markPaid()` | Posts `type=expense, source=payroll, key=payroll-run-{id}`, category by name `'বেতন'` | Category breaks if `'বেতন'` renamed; no void/correction path; Dhaka Carbon on `paid_at` (`P1-7`). |
| 19 | **Platform points & Call Center bills** | `TokenService::purchase()`, `PaymentClaimService::approve()`, `CallPaymentService` | **NO Finance link** | Seller cannot opt-in to track Scalenow fees in P&L (`P1-3`). |
| 20 | **Internal transfer / Bank deposit / withdrawal** | `FinanceController::storeTransaction()` | Creates paired `out` + `in` rows (`transfer_pair_id`) | Same-account deposit/withdrawal creates/destroys money (`P0-3`); Cash Flow 7d sums include transfers (`P1-4`). |
| 21 | **Owner deposit (`owner_in`) & withdrawal (`owner_out`)** | `FinanceController::storeTransaction()` | Posts `in`/`out`, `source=manual` (excluded from P&L) | Needs strict positive amount, active account, month-lock, idempotency, Dhaka date. |
| 22 | **Manual income & expense** | `FinanceController::storeTransaction()`, `updateTransaction()` | Posts `in`/`out`, `source=manual` | `updateTransaction` lacks tx/lock/rounding; I&E edit binds `x.date` instead of `date_full` (`UI-3`). |
| 23 | **Void & Reversal** | `FinanceService::void()` | Sets `voided_at` + inserts opposite row with `reversal_of` | No `lockForUpdate()`, no `monthLocked()`, unscoped pair, breaks `balance()` & Cash Flow running balance (`P0-1, P0-2, P0-4`). |
| 24 | **Month close & Daily closing** | `FinanceController::closeMonth()`, `dailyClose()` | Saves `finance.{biz}.closed_through` / `daily_closings` row | Lacks `canSeeBalances()` guard (`P1-1`), leaks exact cash balance via error flash to entry-only staff. |

---

## Part II — Detailed Accounting & Architecture Design (Step 0.5)

### (a) Canonical Posting Matrix

Every event uses exact `decimal(14,2)` amounts, `Asia/Dhaka` `txn_date` via `DhakaTime::today()` (or event date converted to Dhaka), and strict `business_id` scoping.

| Event | Account Effect | Amount Source | Posting Date (`Asia/Dhaka`) | Category Key / System | `source` / `type` | Idempotency Key | Edit / Void Rule | Month-Lock Behavior |
|---|---|---|---|---|---|---|---|---|
| Order advance | `+in` on configured `advance_account_id` (fallback Cash) | `orders.advance` | Date advance recorded (Dhaka) | System `sales` (excluded from OpEx) | `order` / `advance` | `advance-order-{order_id}-v{rev}` | System-locked (origin: Order) | Write `finance_sync_failures` (`month_locked`) |
| Order advance refund (Cancel) | `-out` on original advance account | Refunded advance amount (and set `orders.advance_refunded`) | Cancellation date (Dhaka) | System `sales` | `order` / `advance_refund` | `advance-refund-order-{order_id}-v{rev}` | System-locked (origin: Order) | Write `finance_sync_failures` (`month_locked`) |
| Order hand-delivered COD | `+in` on default Cash account | `max(0, grand_total - effective_advance)` | `delivered_at` in Dhaka | System `sales` | `order` / `cod_received` | `cod-order-{order_id}-v{rev}` | System-locked (origin: Order) | Write `finance_sync_failures` (`month_locked`) |
| Courier payout (Upload / API / Record) | `+in` on payout deposit account | Allocated newly-settled net amount | Settlement date (Dhaka) | System `courier_payout` | `courier` / `courier_payout` | `courier-payment-{payment_id}` | System-locked (origin: Courier Ledger) | Write `finance_sync_failures` (`month_locked`) |
| POS Sale (per payment leg) | `+in` on per-method default account (Cash / Mobile / Bank; fallback default Cash + notice) | `pos_payments.amount` per leg | Sale date (Dhaka) | System `sales` | `pos` / `pos_sale` | `pos-pay-{pos_payment_id}` | System-locked (origin: POS) | Write `finance_sync_failures` (`month_locked`) |
| POS Due Collection (per payment leg) | `+in` on per-method default account | `pos_payments.amount` (NEW leg only; never voids sale-day entries) | Collection date (Dhaka) | System `sales` | `pos` / `pos_due` | `pos-pay-{pos_payment_id}` | System-locked (origin: POS) | Write `finance_sync_failures` (`month_locked`) |
| POS Return Refund | `-out` on refund method's account | `pos_returns.refund_amount` | Return date (Dhaka); NEVER mutates closed-month order totals | System `sales_return` | `pos` / `pos_refund` | `pos-return-refund-{pos_return_id}` | System-locked (origin: POS) | Open period adjustment row (never alters closed month) |
| POS Non-Restocked Return Loss | Non-cash P&L line (no bank movement) | `returned_qty * unit_cost` on `pos_returns` (`restock=false`) | Return date (Dhaka) | Derived P&L line `Damaged Returns` | `pos_returns` table | Unique `pos_return_id` | System-locked (origin: POS) | Posted in open period |
| Purchase / Supplier Payment | `-out` on selected active account | `purchase_payments.amount` (after applying supplier credit first) | Payment date (Dhaka) | System `supplier_payment` (excluded from P&L OpEx; COGS handles cost) | `purchase` / `expense` | `purpay-{payment_id}` | System-locked (origin: Purchase) | Rejected on closed month (`422` Bangla message) |
| Goods Received Damaged | Either (1) Debit note reduces supplier payable OR (2) Damage loss if seller bears loss | `qty_damaged * unit_cost` | Receive date (Dhaka) | `Inventory Damage` (if seller loss) | `damage` / `loss` (non-cash P&L) | `purchase-dmg-{purchase_item_id}-{recv_seq}` | System-locked (origin: Purchase) | Posted in open period |
| Quick Stock | Requires either supplier bill OR explicit `stock_adjustment` reason | `qty * unit_cost` | Date recorded (Dhaka) | Audited in `stock_ledgers` (`opening_or_adjustment`) | N/A (not silent cash) | `quickstock-{ledger_id}` | Audited | N/A |
| Inventory Damage / Wastage | Non-cash P&L expense line (effective from activation date only) | `stock_ledgers.value_impact` (`type=damage`) | Ledger date (Dhaka) | Derived P&L line `Inventory Damage` | `damage` | `stock-dmg-{stock_ledger_id}` | System-locked (origin: Inventory) | Respects activation date & month lock |
| Warranty Refund | `-out` on chosen/default account | Pro-rata discounted line value (`unit_net * qty`) | Refund date (Dhaka); voids if claim reopened | System `warranty` | `warranty` / `expense` | `warranty-refund-claim-{claim_id}-v{rev}` | System-locked (origin: Warranty) | Write `finance_sync_failures` (`month_locked`) |
| Marketing SMS Cost | Non-cash P&L expense line (effective from activation date only) | Net consumed `SUM(capture) - SUM(refund)` in `sms_wallet_ledger` (paisa / 100) | Ledger `created_at` in Dhaka | Derived P&L line `SMS Marketing` | `sms` | Derived from append-only `sms_wallet_ledger` | System-locked | Effective from activation date only |
| Meta / Ad Spend (Manual) | `-out` on selected active account | Entered BDT amount | Spend date (Dhaka) | System key `ads` | `ads` / `expense` | `ad-spend-{biz}-{platform}-{date}-{hash}` | System-locked / voidable via Ads | Blocked if month locked |
| Meta Ads (Synced) | Non-cash P&L line (`max(0, synced_bdt - manual_meta_bdt)`) | Daily USD × stored per-day `fx_rate` | Insight day (Dhaka) | Derived P&L line `Ad Spend` | `ads_sync` | Stored daily/monthly aggregate rows | Auto-synced | Past days keep stored daily FX rate |
| Payroll Paid | `-out` on selected active account | `payroll_runs.total_net` | Payment date (Dhaka) | System key `salary` | `payroll` / `expense` | `payroll-run-{run_id}` | Voidable via Payroll reversal flow | Blocked if month locked |
| Platform Points / Call Center Bills (Opt-in) | Derived P&L line (default OFF; when ON effective from opt-in activation date) | Approved `seller_payments` + call billing spend | Approval/consumption date (Dhaka) | Derived P&L line `Platform & Call Fees` | `platform` | Source row IDs | System-locked | Opt-in + activation date only |
| Internal Transfer / Deposit / Withdrawal | `-out` From Account + `+in` To Account (paired) | Entered amount (`> 0`) | Selected date (Dhaka) | None (excluded from P&L & Cash In/Out) | `manual` / `transfer`\|`deposit`\|`withdrawal` | Client `idempotency_key` | Manual void (voids BOTH legs atomically) | Blocked if month locked |
| Owner In / Owner Out | `+in` or `-out` on active account | Entered amount (`> 0`) | Selected date (Dhaka) | None (Financing, excluded from P&L) | `manual` / `owner_in`\|`owner_out` | Client `idempotency_key` | Manual void only | Blocked if month locked |
| Manual Income / Expense | `+in` or `-out` on active account | Entered amount (`> 0`) | Selected date (Dhaka) | Active category of matching kind | `manual` / `income`\|`expense` | Client `idempotency_key` | Manual edit & void | Blocked if month locked |

---

### (b) The Single Rule for `balance()` and Cash Flow Running Balance

**Invariant:** Every transaction row in `finance_transactions` is append-only. When row `T` is voided:
1. `T.voided_at` is set to `now()`.
2. A reversal row `R` is inserted with `R.direction = opposite(T.direction)`, `R.amount = T.amount`, `R.reversal_of = T.id`, `R.voided_at = null`.

**Single Mathematical Rule (MUST be identical in `FinanceAccount::balance()`, `FinanceService::accountBalance()`, and `cashflow()` running balance):**
- Every row in `finance_transactions` for an account carries signed delta `d = (direction === 'in' ? +amount : -amount)`.
- **Total Balance = `opening_balance + SUM(d across ALL rows)`** (because for any voided pair, `d(T) + d(R) = +X + (-X) = 0`, which is exact and mathematically identical to `opening_balance + SUM(d where voided_at IS NULL AND reversal_of IS NULL)`).
- **Cash Flow Running Balance (after row `i` in chronological order `1..N`):**
  - Compute exact cumulative sum forward (or backward from final balance) applying **EVERY row's signed delta `d`** (both `T` and `R`), OR equivalently hiding `R` and skipping `T`!
  - Because our ledger displays both the struck-through original row `T` AND its reversal row `R` (for full audit trail), stepping over **BOTH** `T` (its original delta) and `R` (its opposite delta) guarantees:
    - **Worked Example:** Opening `৳10,000`.
      - Row 1 (`Jan 1`): `+৳5,000` (Manual income) -> Running = `৳15,000`.
      - Row 2 (`Jan 2`): `-৳2,000` (Expense, later voided) -> Running = `৳13,000`.
      - Row 3 (`Jan 3`): `+৳3,000` (Sales) -> Running = `৳16,000`.
      - Row 4 (`Jan 4`): `+৳2,000` (Reversal of Row 2) -> Running = `৳18,000`.
      - Verify: Final balance = `10,000 + 5,000 - 2,000 + 3,000 + 2,000 = ৳18,000`.
      - Walk backward from `৳18,000`:
        - Row 4 (`+2,000`): display `৳18,000`, next running `18,000 - 2,000 = ৳16,000`.
        - Row 3 (`+3,000`): display `৳16,000`, next running `16,000 - 3,000 = ৳13,000`.
        - Row 2 (`-2,000`, voided): display `৳13,000`, next running `13,000 - (-2,000) = ৳15,000`.
        - Row 1 (`+5,000`): display `৳15,000`, next running `15,000 - 5,000 = ৳10,000` (= Opening!).
      - **Result:** Voiding Row 2 NEVER corrupts Row 1's historical running balance (`৳15,000`)!
- And `FinanceAccount::balance()` MUST use `opening_balance + SUM(CASE WHEN direction='in' THEN amount ELSE -amount END)` (no `whereNull('voided_at')` trap) — exact SQL `SUM` / `bcmath`.

---

### (c) Void Rules
1. Always executes inside `DB::transaction()`.
2. Locks the target row with `FinanceTransaction::where('business_id', $biz)->whereKey($txn->id)->lockForUpdate()->firstOrFail()`.
3. Rejects if already `$row->voided_at !== null` or `$row->reversal_of !== null` (idempotent/safe under concurrency: 2 simultaneous voids create exactly 1 reversal).
4. Enforces `monthLocked($biz, $row->txn_date->toDateString())` inside `FinanceService::void()` itself (not only in controller!) — throws domain `FinanceMonthLockedException` unless explicitly called via an approved open-period adjustment flow.
5. Rejects manual void if `$row->source !== 'manual'` (unless invoked with `$allowSystem = true` from the originating system service like Order/Warranty/Payroll).
6. For transfers (`transfer_pair_id !== null`), locks BOTH rows in deterministic `id ASC` order scoped strictly by `where('business_id', $biz)` and voids + reverses BOTH atomically.

---

### (d) Month-Lock Behavior for System Postings (`finance_sync_failures`)
- Manual user entries targeting a locked month (`txn_date <= closed_through`) are **rejected with a clear Bangla validation error**.
- System-triggered postings (Order advance, Order delivered COD, Courier settlement, POS sale/due, Warranty refund) **NEVER silently vanish** and **NEVER block the originating order/courier save**:
  1. Catch domain/DB error inside the Finance sync boundary.
  2. Log sanitized structured warning (no secrets, phone numbers masked).
  3. Upsert/insert a row in `finance_sync_failures` (`business_id`, `event_type`, `reference_type`, `reference_id`, `reason` e.g. `month_locked` / `account_inactive` / `db_error`, `error_excerpt`, `attempts`, `created_at`, `last_retried_at`, `resolved_at`).
  4. Expose unresolved count on the Finance Dashboard warning banner (seller + admin) with details.
  5. Provide `php artisan finance:retry-sync [--business=ID] [--dry-run]` to idempotently re-post once the cause is resolved (or post an open-period catch-up entry dated today if the original month remains locked, with audit note).

---

### (e) Making Courier Double-Counting Impossible
1. **Primary Channel:** All courier payouts MUST be settled in **Delivery > Courier Ledger** (`SettlementService::recordPayment`, `matchUpload`, `pullSettlements`).
2. **Statement Upload (`matchUpload`):** Creates `CourierPayment` strictly for **`$allocatedTotal`** (sum of newly allocated unsettled parcels ONLY). If `$allocatedTotal <= 0`, NO `CourierPayment` and NO Finance transaction is created; returns a Bangla notice *"এই স্টেটমেন্টের সব পার্সেল আগেই সেটেল করা আছে"* (already settled).
3. **API Pull (`pullSettlements`):** Wrapped in `DB::transaction()` with lock on `CourierSettlement` keyed by `(business_id, courier_method_id, external_payment_id)`. If a previously `Unpaid` settlement later becomes `Paid`, updates status and creates `CourierPayment` ONCE using deterministic idempotency key `courier-api-pay-{settlement_id}`.
4. **Manual `courier_payout` in Finance (`EntrySheet`):**
   - Option chosen for 100% double-count immunity: In Finance `EntrySheet`, selecting *"কুরিয়ারের টাকা পেয়েছি"* shows a prominent warning banner with a direct button **"কুরিয়ার লেজারে যান (প্রস্তাবিত)"** linking to `/delivery/ledger` AND **blocks unlinked manual posting** when the shop has active connected couriers (requiring selection of a Courier Method + auto-routing through `SettlementService::recordPayment()` under the hood so the Courier Ledger is updated simultaneously!). That way, even if a seller enters it from Finance, it updates Courier Ledger AND Finance in one atomic step — **double-counting becomes mathematically impossible**.
5. **POS Exclusion:** `SettlementService::ledger()` excludes `source = 'POS'` from manual (no-courier) orders.

---

### (f) Courier Charge Snapshot (`order_finance_snapshots`)
- **Table `order_finance_snapshots`:**
  - `id`, `business_id` (indexed), `order_id` (unique FK -> `orders.id`), `courier_method_id` (nullable), `courier_name` (string 80, nullable), `committed_courier_charge` (`decimal(14,2)`), `committed_return_charge` (`decimal(14,2)`, nullable), `cod_fee` (`decimal(14,2)`, default `0`), `snapshot_at` (`timestamp`), `source` (`booking|delivery|return|settlement|backfill`), timestamps.
- **When written:** Whenever a courier order is booked (`Shipped`), delivered (`Delivered`), returned (`Returned`), or settled with actual courier charges (`Settlement`), upsert snapshot idempotently (settlement actual charge refines booking estimate; closed-month snapshots are frozen).
- **Hand-delivered orders (`courier_method_id IS NULL`):** Snapshot records `committed_courier_charge = 0.00` (zero courier cost in P&L!).
- **Legacy orders without a snapshot:** Fall back to `CourierMethod::chargeFor()` and expose `estimated_courier_orders_count > 0` so P&L shows a clear Bangla badge *"আনুমানিক কুরিয়ার চার্জ (:countটি পুরনো অর্ডার)"*.

---

### (g) Inventory Valuation & COGS (`InventoryValuationService` + `itemUnitCost`)
- **Simple product (no active variants, not combo):** `max(0, stock_qty) * cost`.
- **Variant product (has rows in `product_variants`):** `SUM(max(0, variant.stock_qty) * COALESCE(NULLIF(variant.cost, 0), product.cost, 0))` — ignores parent `products.stock_qty` so variant stock is NEVER ৳0 and NEVER double-counted!
- **Combo / Bundle product:** Excluded from physical valuation (its component simple/variant SKUs are already counted in physical stock).
- **Inactive products:** Excluded from active sellable valuation (optionally reported separately).
- **`cost = 0` Warning:** Returns `zero_cost_count` + list of stocked SKUs missing buying cost so seller sees an alert on Finance Dashboard & Reports.
- **`itemUnitCost(OrderItem $item)`:** Priority: (1) `$item->cost` snapshot if `> 0`, (2) `$item->variant?->cost` if `> 0`, (3) `$item->product?->cost` if `> 0`, (4) combo components sum if combo product, (5) `0` (flagged in cost completeness warning).
- **Damaged goods:** Non-restocked POS returns (`pos_returns.restock = false`) and `StockService::damage()` keep COGS/Loss accurate at exact unit cost.

---

### (h) SMS Cost Recognition
- **Verified in `app/Services/Sms/SmsWalletService.php:140-340`:** `sms_wallet_ledger` is an append-only integer-paisa ledger with types `credit` (top-up), `reserve` (pre-send hold), `capture` (confirmed send charge), `release` (unused reserve release), `refund` (post-send DLR failure refund).
- **Accounting Rule:** Wallet top-up (`credit`) is a prepaid asset, **NOT** an immediate P&L expense. SMS Expense in P&L is recognized **strictly on consumption**:
  - `SMS Expense (BDT) = (SUM(capture.amount_paisa) - SUM(refund.amount_paisa)) / 100` for rows with `created_at` inside the Dhaka period bounds **AND** `created_at >= sms_pnl_activation_date` (Decision 4).
  - Never rewrites past or closed months prior to `sms_pnl_activation_date`. Activation date is displayed in Seller UI.

---

### (i) Meta Ads Double-Counting & Stored Daily Exchange Rate
- **Source of Truth:** When `meta_ads.finance_sync` is ON, synced Meta spend is canonical.
- **Anti-Double-Count:** Any manual Finance expense in category key `ads` for platform `meta` within a synced period shows a warning and is deducted (`max(0, synced_bdt - manual_meta_bdt)`) matching both `ref_type = 'ad_spend:meta'` AND manual `"Ad"` category entries tagged to Meta.
- **Per-Day Stored FX Rate & >90d Retention:** Store daily synced ad spend records with their locked `usd_amount`, `fx_rate_bdt`, and `bdt_amount` in a dedicated additive table or persistent monthly/daily store (`meta_ad_daily_spends` or persistent keyed settings — recommended: small additive table `finance_ad_spend_snapshots` so >90d history is NEVER overwritten by `last_90d` sync and past months' BDT never shifts when today's USD rate changes!).

---

### (j) Account Deletion & Deactivation Rules
1. `finance_transactions.account_id` FK changed from `ON DELETE CASCADE` to **`ON DELETE RESTRICT`** (prevents catastrophic ledger wipe at DB level!).
2. **Account with ANY transaction** (including voided or reversal rows): **cannot be deleted** (`422` Bangla message: *"এই অ্যাকাউন্টে লেনদেনের ইতিহাস আছে, তাই মুছে ফেলা যাবে না। চাইলে নিষ্ক্রিয় করে রাখতে পারেন।"*); can only be **Deactivated (`active = false`)**.
3. **Inactive account:** Hidden from all transaction/POS/Purchase/Ads dropdowns; rejected on new writes with clear Bangla error; remains visible in Accounts list (filterable) and historical Cash Flow / Ledger.
4. **Unused account (0 transactions, 0 daily closings):** Allowed to delete via `DELETE /finance/accounts/{account}` with confirmation dialog (and scoped by `business_id`).
5. **Opening balance edit:** Allowed only when the shop has no closed month (`closed_through IS NULL`), or with a clear plain-Bangla warning explaining how it affects current balance (blocked if any month is closed so audited historical balances cannot silently shift!).

---

### (k) Canonical P&L and Dashboard Formulas (Exact Decimal / `bcmath`)

All figures return exact `string`/`decimal(14,2)` from `FinanceReportingService`; rounding to `whole` happens ONLY in presentation.

1. **Delivered Revenue** *(Delivery Date basis: `COALESCE(delivered_at, updated_at)` in Dhaka->UTC, `is_history = false`, `status = 'Delivered'`)*:  
   `Revenue = Σ grand_total − Σ open-period POS return adjustments`
2. **Cost of Goods Sold (COGS)** *(same Delivery Date basis)*:  
   `COGS = Σ (itemUnitCost(item) * item.qty)`
3. **Gross Profit:**  
   `Gross Profit = Revenue − COGS`
4. **Delivery & RTO Cost:**  
   `Courier Delivery Cost = Σ order_finance_snapshots.committed_courier_charge (for courier orders; 0 for hand-delivery; fallback to current rate marked estimated)`  
   `RTO Return Loss = Σ committed_return_charge on Returned courier orders (COALESCE(returned_at, updated_at))`
5. **Contribution Margin:**  
   `Contribution Margin = Gross Profit − Courier Delivery Cost − RTO Return Loss`
6. **Operating Expenses** *(Dhaka `txn_date` basis, `voided_at IS NULL AND reversal_of IS NULL`, EXCLUDING `source = 'purchase'`, `transfer`, `deposit`, `withdrawal`, `owner_in`, `owner_out`)*:  
   Broken out cleanly by stable category key: `Ads` + `Salary (Payroll)` + `Packaging` + `Rent` + `SMS (from activation date)` + `Inventory Damage & Non-restock Returns (from activation date)` + `Warranty Refunds` + `Platform/Call Bills (if opt-in ON)` + `Other Operating Expenses`.
7. **Other Income:**  
   `Other Income = Σ manual income rows (excluding system sales/transfers/owner_in)`
8. **Net Profit:**  
   `Net Profit = Contribution Margin + Other Income − Total Operating Expenses`
9. **Cash Position ("আমার হাতে এখন কত টাকা"):**  
   Per active account (`Cash`, `Mobile Wallet`, `Bank`) and Total = `Σ (opening_balance + Σ signed rows)`.
10. **Receivables & Payables ("কুরিয়ার, সাপ্লায়ার ও গ্রাহকের বাকি"):**  
    - `Courier Receivable` = Delivered courier COD − Settled − Committed Charges (SQL aggregated, `is_history = false`)  
    - `POS Customer Dues` = `Σ max(0, grand_total - advance)` on non-cancelled/non-returned POS orders  
    - `Supplier Payables` = `Σ purchase due` minus unapplied supplier credits  
    - `Customer Advances Held` = `Σ advance` on open (`Pending`/`Processing`/`Shipped`) non-POS orders  
    - `Inventory Valuation` = `InventoryValuationService::valuation($biz)` (simple + variant, excluding combos).

---

### (l) Permissions Matrix

| Role / Context | View Balances / P&L / Charts / Cash Totals | Add Manual Entry (`EntrySheet`) | Edit / Void Own Manual Entry | Manage Accounts / Categories | Close Month / Daily Close / Export CSV |
|---|---|---|---|---|---|
| **Platform Admin (Admin mode)** | All shops (platform tools) | N/A | N/A | N/A | N/A |
| **Platform Admin (View-as-Seller)** | Full seller view + banner | Full seller power (per Decision 11) | Full seller power | Full seller power | Full seller power |
| **Seller Owner / Full Finance Staff (`finance_access = full`)** | Yes (own shop only) | Yes | Yes (manual only) | Yes | Yes |
| **Entry-Only Staff (`finance_access = entry`)** | **NO — 0 balance/total/chart/P&L values in HTML or Inertia props** | Yes (active accounts only, balances hidden) | Own manual entries only | **NO (403)** | **NO (403)** |
| **Staff without `finance` module permission** | **NO (403)** | **NO (403)** | **NO (403)** | **NO (403)** | **NO (403)** |

---

### (m) Additive Migrations List (Step 1.5 — Guarded, Rollback-Ready)

1. `add_bank_details_to_finance_accounts_table`: Adds nullable `bank_name`, `account_number`, `branch_name`, `routing_number`, `note` to `finance_accounts` (guarded with `hasColumn`, zero lock risk on tiny table).
2. `create_order_finance_snapshots_table`: Creates `order_finance_snapshots` (`business_id`, `order_id` unique, `courier_method_id`, `courier_name`, `committed_courier_charge`, `committed_return_charge`, `cod_fee`, `snapshot_at`, `source`, timestamps) with `(business_id, snapshot_at)` index.
3. `add_account_id_and_note_to_purchase_payments_table`: Adds nullable `account_id` (indexed) & `note` to `purchase_payments` (guarded with `hasColumn`).
4. `create_finance_sync_failures_table`: Creates `finance_sync_failures` (`business_id`, `event_type`, `reference_type`, `reference_id`, `reason`, `error_excerpt`, `attempts`, `created_at`, `last_retried_at`, `resolved_at`) with `(business_id, resolved_at)` and `(business_id, reference_type, reference_id)` indexes.
5. `create_finance_ad_spend_snapshots_table`: Stores per-day Meta/Ad spend (`business_id`, `platform`, `spend_date`, `usd_amount`, `fx_rate_bdt`, `bdt_amount`, unique `(business_id, platform, spend_date)`) so >90d spend & historical FX rates never drift.
6. `change_finance_transactions_account_fk_to_restrict`: Drops `cascadeOnDelete` FK on `finance_transactions.account_id` and re-adds with `restrictOnDelete` (the single approved non-additive schema safety upgrade; rollback restores `cascadeOnDelete`; lock time <1s on simulation/low-row table, note for production maintenance window if >100k rows).
7. `add_stable_key_to_finance_categories_table`: Adds nullable `system_key` (`sales`, `other_income`, `ads`, `packaging`, `courier`, `rent`, `internet`, `salary`, `return_loss`, `warranty`, `supplier_payment`, `other`) to `finance_categories` so renaming `'বেতন'` or `'Ad'` never breaks Payroll/Ads/P&L reporting.

---

### (n) Money Display & Precision Rules (Decision 9)
- **Storage:** `decimal(14,2)`, all arithmetic via SQL `SUM` / `bcmath` (zero float sums).
- **Precision Preference Storage:** `users` table has no generic JSON `preferences` column today (only `locale` on `users`, `skaleup_theme` in `localStorage`). We will store `finance_money_precision` (`whole` | `exact`, default `whole`) per-user via existing `SettingsService` key `user.{user_id}.money_precision` synced to Inertia shared props (`auth.user.money_precision`) AND cached in `localStorage` for instant hydration (zero schema change on `users`!).
- **Formatting Rules (Shared PHP `App\Support\MoneyFormatter` + JS `resources/js/lib/moneyFormat.js`):**
  - Indian/Bangla lakh/crore grouping (`1,25,00,000`).
  - Localized Bangla digits (`০-৯`) when locale is `bn`, English (`0-9`) when `en`.
  - **`whole` mode (Default):** Round half up (`0.5 -> 1`, `1.5 -> 2`, `2.5 -> 3`, `-0.5 -> -1`, `99999.995 -> 1,00,000`). Totals ALWAYS computed from exact unrounded sums first, then rounded. Every rounded number carries exact 2-decimal value in tooltip/title. If `round(exactTotal) !== sum(round(visibleRows))`, show note: *"মোট আসল সংখ্যা থেকে হিসাব করা, সারির যোগফলে ১ টাকা তফাত হতে পারে। সঠিক পয়সা দেখতে 'পয়সাসহ' চালু করুন।"*
  - **Ledger rows in `whole` mode:** Show exact amounts, hiding `.00` for whole numbers (`৳১,২৫০` instead of `৳১,২৫০.০০`, `৳১,২৫০.৫০` stays `৳১,২৫০.৫০`).
  - **`exact` mode:** Always displays two decimals (`৳১,২৫০.০০`, `৳১,২৫০.৫০`).
  - **CSV / Excel Exports:** Follow selected mode (`whole` or `exact`) and append `_whole` or `_exact` to filename; exact option always available.

---

### (o) Seller-Facing Plain Bangla Wording (Preview — Full `GLOSSARY.md` in Step 3.10)
- `Void` -> **"বাতিল করুন"** (confirmation: *"এটি বাতিল করলে [অ্যাকাউন্ট]-এর ব্যালেন্স [±৳X] বদলাবে। আসল রেকর্ডটি ইতিহাসে কাটা দাগসহ থাকবে।"*)
- `Reversal` -> **"সংশোধনী এন্ট্রি (বাতিলের বিপরীত)"**
- `Ledger` -> **"লেনদেনের খাতা"**
- `Reconciliation` -> **"হিসাব মিলানো"**
- `Payout` -> **"কুরিয়ারের টাকা জমা"**
- `Opening Balance` -> **"শুরুর ব্যালেন্স"** (*"এটা কী? সফটওয়্যার শুরু করার দিন আপনার এই অ্যাকাউন্টে আগে থেকে যত টাকা ছিল।"*)
- `Month Close` -> **"মাসের হিসাব বন্ধ করুন"** (*"এটা কী? হিসাব মিলানোর পর মাস লক করে দিন যাতে ভুল করে পুরনো তারিখ বদলানো না যায়।"*)
- `System Locked` -> **"অটো এন্ট্রি (মূল পেজ থেকে বদলান)"**
- `Month Locked Warning` -> **"এই মাসের হিসাব বন্ধ করা আছে। নতুন লেনদেন যোগ বা বদলানো যাবে না।"**
- `Sync Failure Banner` -> **":countটি লেনদেন ফাইন্যান্সে যুক্ত হতে পারেনি — বিস্তারিত দেখুন"**

---

### (p) `php artisan finance:reset-demo --business=<id>` Specification
- **Purpose:** Cleanly resets and reseeds realistic Finance accounts, categories, and demo entries for **Demo Shop ONLY** on local/simulation environments.
- **Hard Safety Guards (proven by PHPUnit refusal tests):**
  1. **Refuses (exit code 1, zero writes)** if `app()->environment('production')` OR `config('app.env') === 'production'`.
  2. **Refuses (exit code 1, zero writes)** if `--business=<id>` is missing, invalid, OR does not belong to the Demo Shop (`public_id !== 'demo-shop'`). Never touches any other shop.
- **Behavior when allowed:** Inside a transaction scoped strictly to `business_id = $demoBiz->id`, deletes `finance_sync_failures`, `daily_closings`, `finance_transactions`, `finance_accounts`, clears `finance.{$id}.closed_through`, re-seeds the 3 standard accounts (Shop Cash Drawer, bKash Merchant, Business Bank) and canonical categories, and prints summary counts.

---

## Part III — Open Questions for Owner Before Starting Step 1

1. **`UI_KIT.md` Option A:** Approve staying on **Tailwind v3** and adding scoped JSX shadcn/ui primitives (`resources/js/Components/shadcn/` + `.fin-ui` wrapper) in Step 3 so non-Finance pages have zero risk? *(Recommended: Yes)*
2. **Goods Received Damaged (`qty_damaged` on Purchase):** When items arrive damaged from a supplier, should the default be **(A) Reduce Supplier Payable (Debit Note — supplier bears transit damage)**, or **(B) Book as Inventory Damage Loss (seller bears loss)**, or a **checkbox on the Receive form** defaulting to Reduce Payable? *(Recommended: Checkbox defaulting to Reduce Supplier Payable)*
3. **Opening Balance Edit After Month Close:** Approve blocking `opening_balance` edits once any month has been closed (`closed_through` set), while allowing edits before first month close (and suggesting an `"Owner Deposit / Adjustment"` entry afterward)? *(Recommended: Yes — standard accounting audit rule)*
4. **Manual `courier_payout` in Finance EntrySheet:** Approve routing Finance's *"Courier payout received"* choice cleanly through `SettlementService::recordPayment()` (requiring a courier selection + warning linking to Courier Ledger) so double-counting is mathematically impossible? *(Recommended: Yes)*
5. **Server Details Needed (ONE time, before any future deploy step — never send passwords in chat):**
   - Simulation SSH alias, server path, and URL (confirming `scalenow@simulation.scalenowbd.com`, `/home/scalenow/simulation`, `https://simulation.scalenowbd.com`)
   - Production URL and database name (ONLY for our hard refuse-guard so we stop immediately if ever matched)
   - Test accounts via env vars (seller, second seller, admin, entry-only staff)
   - Confirm whether `mysqldump` is allowed on simulation before migrations.
