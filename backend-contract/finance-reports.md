# Finance, Reports & Billing Module — Backend Contract

- **Scope:** Shop Finance (dashboard, cash/bank/mobile accounts, ledger transactions, income & expense categories, cashflow, daily/month close, CSV export), Analytics Reports (P&L, Order, Courier, Product, Employee, Call, Customer, Limits + CSV export), and Seller Billing / Point Pack Top-Up (`BillingController`, owner-only `billing` key).
- **Total routes:** 31 (16 finance + 10 reports + 5 billing; all `web`, `auth`, `verified`, `totp`).
- **Inertia pages (14):**
  - Finance (4): `Finance/Dashboard`, `Finance/Accounts`, `Finance/IncomeExpense`, `Finance/CashFlow`.
  - Reports (8): `Reports/Pl`, `Reports/Order`, `Reports/Courier`, `Reports/Product`, `Reports/Employee`, `Reports/Call`, `Reports/Customer`, `Reports/Limits`.
  - Billing (2): `Billing/Index`, `Billing/PaySimulation`.
- **Controllers:** `FinanceController`, `ReportsController`, `BillingController`.

---

## 1. Routes & Permissions

### Finance (16 routes)
| Method | URI | Route Name | Registry (`context · key · tick`) | Response |
|---|---|---|---|---|
| GET | `/finance` | `finance.dashboard` | `shop · finance · view` | Inertia `Finance/Dashboard` |
| GET | `/finance/accounts` | `finance.accounts` | `shop · finance · view` | Inertia `Finance/Accounts` |
| POST | `/finance/accounts` | `finance.accounts.store` | `shop · finance · edit` | Redirect |
| PATCH | `/finance/accounts/{account}` | `finance.accounts.update` | `shop · finance · edit` | Redirect |
| POST | `/finance/transactions` | `finance.transactions.store` | `shop · finance · edit` | Redirect |
| PATCH | `/finance/transactions/{transaction}` | `finance.transactions.update` | `shop · finance · edit` | Redirect |
| POST | `/finance/transactions/{transaction}/void` | `finance.transactions.void` | `shop · finance · edit` | Redirect |
| GET | `/finance/income-expense` | `finance.ie` | `shop · finance · view` | Inertia `Finance/IncomeExpense` |
| GET | `/finance/income-expense/export` | `finance.ie.export` | `shop · finance · export` | CSV stream |
| POST | `/finance/categories` | `finance.categories.store` | `shop · finance · edit` | Redirect |
| PATCH | `/finance/categories/{category}` | `finance.categories.update` | `shop · finance · edit` | Redirect |
| DELETE | `/finance/categories/{category}` | `finance.categories.delete` | `shop · finance · delete` | Redirect |
| GET | `/finance/cash-flow` | `finance.cashflow` | `shop · finance · view` | Inertia `Finance/CashFlow` |
| POST | `/finance/close-month` | `finance.closeMonth` | `shop · finance · edit` | Redirect |
| POST | `/finance/daily-close` | `finance.dailyClose` | `shop · finance · edit` | Redirect |
| POST | `/finance/payout-task` | `finance.payoutTask` | `shop · finance · edit` | Redirect |

### Reports (10 routes)
| Method | URI | Route Name | Registry (`context · key · tick`) | Response |
|---|---|---|---|---|
| GET | `/reports` | `reports.pl` | `shop · reports · view` | Inertia `Reports/Pl` |
| POST | `/reports/pl/estimate` | `reports.pl.estimate` | `shop · reports · edit` | Redirect |
| GET | `/reports/order` | `reports.order` | `shop · reports · view` | Inertia `Reports/Order` |
| GET | `/reports/courier` | `reports.courier` | `shop · reports · view` | Inertia `Reports/Courier` |
| GET | `/reports/product` | `reports.product` | `shop · reports · view` | Inertia `Reports/Product` |
| GET | `/reports/employee` | `reports.employee` | `shop · reports · view` | Inertia `Reports/Employee` |
| GET | `/reports/call` | `reports.call` | `shop · reports · view` | Inertia `Reports/Call` |
| GET | `/reports/customer` | `reports.customer` | `shop · reports · view` | Inertia `Reports/Customer` |
| GET | `/reports/limits` | `reports.limits` | `shop · reports · view` | Inertia `Reports/Limits` |
| GET | `/reports/{key}/export` | `reports.export` | `shop · reports · export` | CSV stream |

### Billing (5 routes — owner-only `billing` key)
| Method | URI | Route Name | Registry (`context · key · tick`) | Response |
|---|---|---|---|---|
| GET | `/billing` | `billing` | `shop · billing · view` | Inertia `Billing/Index` |
| POST | `/billing/claims` | `billing.claims.store` | `shop · billing · edit` | Redirect |
| POST | `/billing/claims/{claim}/submit` | `billing.claims.submit` | `shop · billing · edit` | Redirect |
| GET | `/billing/pay/{claim}` | `billing.pay` | `shop · billing · view` | Inertia `Billing/PaySimulation` |
| POST | `/billing/pay/{claim}/complete` | `billing.pay.complete` | `shop · billing · edit` | Redirect |

---

## 2. Inertia Pages, Query Params & Props

- **`Finance/Dashboard`**: Query `period: string='month'`. Props: `period`, `figures` (`revenue`, `expenses`, `profit`, `margin`), `bridge` (profit-to-cash bridge), `dues` (courier receivable, supplier payable), `totalCash: float`, `accounts[]`, `monthlyTrend[]`, `recentTransactions[]`. *(Note: Old `frontend-contract.md` misclassified conditional `$props` keys as JSX-only.)*
- **`Finance/Accounts`**: `accounts[]` (`id`, `name`, `type`, `balance`, `opening_balance`, `active`), `recent[]`.
- **`Finance/IncomeExpense`**: Query `tab: string='overview'`, `category: ?int`. Props: `tab`, `summary`, `categories[]` (`id`, `name`, `kind`, `is_system`, `total`), `transactions[]`, `accounts[]`, `filters`.
- **`Finance/CashFlow`**: Query `tab: string='ledger'`, `account: ?int`, `category: ?int`, `direction: ?string`, `source: ?string`. Props: `tab`, `transactions` (paginated), `accounts[]`, `categories[]`, `dailyCloses[]`, `monthClosures[]`, `filters`.
- **`Reports/Pl`**: `period`, `from`, `to`, `estimateEnabled: bool`, `pl` (`revenue`, `cogs`, `gross_profit`, `delivery_cost`, `ad_spend`, `expenses`, `net_profit`, `margin`), `breakdown[]`.
- **`Reports/Order` / `Courier` / `Product` / `Employee` / `Call` / `Customer` / `Limits`**: Each accepts date range query params (`preset`, `from`, `to`) and returns `filters`, `summary`, and `rows[]` (for `Limits`, returns pack quotas vs current usage). *(Note: Old `frontend-contract.md` erroneously hoisted `rows[]` item keys as top-level props on `Order`, `Courier`, and `Employee`.)*
- **`Billing/Index`**: Query `pack: ?int`. Props: `balance: int`, `currentPack: ?object`, `packs[]`, `claims[]` (`id`, `pack_name`, `amount`, `points`, `status`, `method`, `sender_number`, `trx_id`, `rejection_reason: ?string`, `created_at`), `paymentMode` (`manual` | `gateway`), `paymentAccounts`.
- **`Billing/PaySimulation`**: `claim` (`id`, `amount`, `points`, `pack_name`, `status`).

---

## 3. Validation Rules, Flash Keys & Side Effects

- **`finance.accounts.store`**: `name: required|string|max:80`, `type: required|in:cash,bank,mobile`, `opening_balance: nullable|numeric|min:0`. Flash: `success`. Creates account + opening ledger entry.
- **`finance.accounts.update`**: `name: required|string|max:80`, `type: required|in:cash,bank,mobile`, `active: sometimes|boolean`. Flash: `success`.
- **`finance.transactions.store`**: `kind: required|in:income,expense,deposit,withdrawal,transfer,owner_in,owner_out,courier_payout`, `amount: required|numeric|min:0.01`, `account_id: required|integer`, `to_account_id: nullable|integer`, `category_id: nullable|integer`, `note: nullable|string|max:300`, `txn_date: nullable|date`. Flash: `success` | `error`. Posts double/single entry and updates account balance(s).
- **`finance.transactions.update`**: `amount: required|numeric|min:0.01`, `txn_date: required|date`, `category_id: nullable|integer`, `note: nullable|string|max:300`. Flash: `success` | `error`.
- **`finance.transactions.void`**: Flash: `success` | `error`. Marks transaction voided & reverses balance delta (system/closed-month entries protected).
- **`finance.categories.store` / `update` / `delete`**: `name: required|string|max:60`, `kind: required|in:income,expense` (store). Flash: `success` | `error`.
- **`finance.closeMonth`**: Flash: `success`. Locks current/selected accounting month against edits.
- **`finance.dailyClose`**: `account_id: required|integer`, `counted: required|numeric|min:0`. Flash: `success` | `error`. Records cash reconciliation & variance.
- **`finance.payoutTask`**: Flash: `success`. Raises a Work Inbox task to chase overdue courier payouts.
- **`reports.pl.estimate`**: `enabled: required|boolean`. Flash: `success`. Toggles estimated delivery/COGS inclusion in P&L.
- **`billing.claims.store`**: `pack_id: required|exists:point_packs,id`. Flash: `success` | `error`. Creates draft/pending top-up claim (redirects to `billing.pay` if gateway mode).
- **`billing.claims.submit`**: `method: required|in:bKash,Nagad`, `sender_number: required|string|max:30`, `trx_id: required|string|max:60`. Flash: `success` | `error`. Submits manual payment proof for platform admin approval.
- **`billing.pay.complete`**: `wallet_number: required|regex:/^01[3-9]\d{8}$/`. Flash: `success` | `error`. Completes simulated/gateway payment & credits points immediately.

---

## 4. Database Tables & Enums

- **`finance_accounts`**: `type` (`cash`, `bank`, `mobile`), `balance`, `opening_balance`, `active`.
- **`finance_categories`**: `kind` (`income`, `expense`), `is_system`.
- **`finance_transactions`**: `kind` (`income`, `expense`, `deposit`, `withdrawal`, `transfer`, `owner_in`, `owner_out`, `courier_payout`), `direction` (`in`, `out`), `voided_at`, `source_type`, `source_id`.
- **`finance_daily_closes`**, **`finance_month_closures`**.
- **`point_packs`**, **`payment_claims`** (`status`: `draft`, `pending`, `approved`, `rejected`; `method`: `bKash`, `Nagad`, `gateway`), **`token_transactions`** (immutable point ledger).
