# Finance Posting Keys & Idempotency Audit (Step 2.10)

Every money-posting path into `finance_transactions` is audited below. Uniqueness is enforced at the database level via `UNIQUE (business_id, idempotency_key)` (NULL permitted only for unkeyed ad-hoc manual entries) and checked inside a database transaction (`FinanceService::post()`).

## Complete Posting Key Matrix

| # | Event / Origin | Code Path | `source` | `type` | `direction` | `idempotency_key` Pattern | Retry / Re-post Semantics |
|---|---|---|---|---|---|---|---|
| 1 | Order advance received (non-POS) | `FinanceService::syncOrderAdvance()` | `order` | `advance` | `in` | `advance-order-{orderId}` (repost after void: `advance-order-{orderId}-v{n}`) | Unchanged amount no-ops; changed amount voids previous row and posts `-v{n}`. Skips `source = 'POS'`. |
| 2 | Order advance refunded | `FinanceService::refundOrderAdvance()` | `order` | `advance_refund` | `out` | `advance-refund:order:{orderId}` | Returns existing row on repeat call; never double-refunds. |
| 3 | Hand-delivered order COD | `FinanceService::syncOrderDeliveryMoney()` | `order` | `cod_received` | `in` | `cod-order-{orderId}` (repost after void: `cod-order-{orderId}-v{n}`) | Non-POS, non-courier, non-history Delivered orders only. Voids if order leaves Delivered or amount changes. |
| 4 | Courier settlement / payout | `FinanceService::syncCourierPayment()` | `courier` | `courier_payout` | `in` | `courier-payment-{courierPaymentId}` | Triggered by API pull (`pullSettlements`), statement upload (`matchUpload`), manual Courier Ledger (`recordPayment`), or linked Finance `courier_payout`. Exists-check prevents duplicate posting. |
| 5 | POS payment leg (cash / bKash / Nagad / Card / Bank) | `FinanceService::postPosPayment()` via `PosService::recordPayments()` | `pos` | `pos_sale` | `in` | `pos-pay-{posPaymentId}` | 1 posting per `pos_payments` leg to its per-method account (`resolvePosAccount`). Idempotent per leg ID. |
| 6 | POS due collection leg | `FinanceService::postPosPayment(isDue: true)` via `PosService::collectDue()` | `pos` | `pos_due` | `in` | `pos-pay-{posPaymentId}` | Appends a new entry dated the collection day (`Asia/Dhaka`). Never voids or moves earlier sale legs. |
| 7 | POS return refund leg | `FinanceService::postPosPayment()` via `PosService::returnOrExchange()` | `pos` | `pos_refund` | `out` | `pos-refund-{posPaymentId}` | Dated today (`Asia/Dhaka`) in the open period. If original order is in a closed month, marks `pos_returns.closed_month_adjustment = true` without mutating the closed order. |
| 8 | Purchase bill supplier payment (FIFO) | `PurchaseService::paySupplier()` | `purchase` | `expense` | `out` | Caller-supplied `idempotency_key`, or `sup-pay-{supplierId}-{uuid}` (stored inside locked tx) | Row-locks unpaid bills (`lockForUpdate`); rejects inactive accounts; existing key returns prior rows without reposting. |
| 9 | Purchase bill direct payment | `PurchaseService::payPurchase()` | `purchase` | `expense` | `out` | Caller-supplied `idempotency_key`, or `pur-pay-{purchaseId}-{uuid}` (stored inside locked tx) | Row-locks bill (`lockForUpdate`); enforces `amount <= due`; rejects inactive accounts; persists `purchase_payments.account_id` and `note`. |
| 10 | Quick Stock (when paid from account) | `PurchaseService::createQuickStock()` | `purchase` | `expense` | `out` | `purchase-quick-{purchaseId}` | Optional `account_id` posts cash outflow; without `account_id`, tags `[Stock Adjustment · No Cash Outflow]` on purchase and stock ledger for explicit audit trail. |
| 11 | Warranty claim refund | `FinanceService::refundWarrantyClaim()` | `warranty` | `expense` | `out` | `warranty-refund:claim:{claimId}` (repost after void: `warranty-refund:claim:{claimId}-v{n}`) | Computes net paid after pro-rata order discount, qty, and variant. Reopening a claim calls `voidWarrantyRefund()`. |
| 12 | Payroll run payment | `PayrollService::markPaid()` | `payroll` | `expense` | `out` | `payroll-run-{runId}` (repost after void: `payroll-run-{runId}-v{n}`) | Resolves category by stable `system_key = 'salary'`. `voidPaidRun()` voids entry and returns run to `draft` so corrected run can repost with `-v{n}`. |
| 13 | Manual Ad spend entry | `MetaAdsService::recordSpend()` | `ads` | `expense` | `out` | Optional caller `idempotency_key` (NULL if ad-hoc) | Rejects inactive accounts; uses `DhakaTime::date()`. Offset automatically against synced Meta spend in `FinanceService::figures()` to prevent double counting. |
| 14 | Internal transfer / deposit / withdrawal | `FinanceService::transfer()` | `manual` | `transfer` / `deposit` / `withdrawal` | `out` + `in` | When provided: `{key}:out` and `{key}:in` (linked via `transfer_pair_id`) | Strictly two different active accounts of the same shop. Voiding either leg atomically voids both legs inside one transaction. |
| 15 | Manual Finance entry (income, expense, owner_in, owner_out, unlinked courier_payout when no active courier) | `FinanceController::storeTransaction()` -> `FinanceService::post()` | `manual` | matches `kind` | `in` / `out` | Optional caller `idempotency_key` (NULL if ad-hoc) | Rejects inactive accounts, closed months, and unlinked `courier_payout` when active courier methods exist. |
| 16 | Entry void / reversal | `FinanceService::void()` | inherits original | inherits original | opposite of original | `reversal:txn:{originalTxnId}` | Row-locks original + transfer pair (`lockForUpdate`). Concurrent void calls collapse to exactly 1 reversal row. |

## Derived / Non-Ledger P&L Cost Feeds (Never Double-Posted as Ledger Rows)

| Feed | Source Table | Guard Against Double Counting / Drift |
|---|---|---|
| Synced Meta Ads spend | `finance_ad_spend_snapshots` (fallback: `settings.meta_ads.{biz}.insights_daily`) | Unique `(business_id, platform, spend_date)`; past days lock `fx_rate_bdt`; `figures()` adds only `max(0, synced - manualMeta)`. |
| SMS consumption cost | `sms_wallet_ledger` (`type = 'capture'` minus `type = 'refund'`) | Counted only from `finance.{biz}.sms_pnl_from` activation date; top-ups are NOT expensed. |
| Stock damage & non-restocked POS returns | `stock_ledger` (`type = 'damage'`) + `pos_return_items` (`restocked = false`) | Stock damage counted from `finance.{biz}.damage_pnl_from`; POS non-restocked returns use snapshotted `unit_cost`. |
| Platform points & call-center bills | `seller_payments` | Opt-in only (`finance.{biz}.include_platform_bills = true`, default `false`) from `platform_bills_from`. |
| Committed courier charges & RTO | `order_finance_snapshots` (`UNIQUE (order_id)`) | Captured on Shipped/Delivered/Returned; historical orders without a snapshot fall back to rate card and increment `estimatedCourierOrders`. |

## Failure Recovery & Retry Guarantees

- System postings (`syncOrderAdvance`, `syncOrderDeliveryMoney`, `syncCourierPayment`, `postPosPayment`) catch exceptions (such as `month_locked` or transient DB errors), write a row into `finance_sync_failures` (no secrets), never block the originating order/POS/courier save, and can be replayed idempotently via `php artisan finance:retry-sync` (with `--dry-run` support).
