# Orders Module — Backend Contract

- **Scope:** Seller order management, order creation, detail & line items, bulk actions, auto-pick, auto-call (legacy order tool), block list, preorders, order dashboard, super edit, invoice, packing slip.
- **Total routes:** 35 (all `web`, `auth`, `verified`, `totp`, plus global shop gates).
- **Inertia pages (11):** `Orders/Index`, `Orders/Create`, `Orders/Show`, `Orders/Invoice`, `Orders/PackingSlip`, `Orders/Dashboard`, `Orders/AutoPick`, `Orders/AutoCall`, `Orders/BlockList`, `Orders/Preorders`, `Orders/SuperEdit`. *(Note: `Orders/PosIndex` is documented in `pos.md`.)*
- **Controllers:** `OrderController` (`app/Http/Controllers/OrderController.php`), `OrderToolsController` (`app/Http/Controllers/OrderToolsController.php`), `DeliveryController@packingSlip`.

---

## 1. Routes & Permissions

| Method | URI | Route Name | Registry (`context · key · tick · flags`) | Response | Controller |
|---|---|---|---|---|---|
| GET | `/orders` | `orders.index` | `shop · orders · view` | Inertia `Orders/Index` | `OrderController@index` |
| GET | `/orders/create` | `orders.create` | `shop · orders · edit` | Inertia `Orders/Create` | `OrderController@create` |
| POST | `/orders` | `orders.store` | `shop · orders · edit` | Redirect | `OrderController@store` |
| GET | `/orders/export` | `orders.export` | `shop · orders · export` | CSV stream | `OrderController@export` |
| GET | `/orders/next` | `orders.next` | `shop · orders · view` | Redirect | `OrderController@next` |
| POST | `/orders/bulk-status` | `orders.bulkStatus` | `shop · orders · edit` | Redirect | `OrderController@bulkStatus` |
| GET | `/orders/{order}` | `orders.show` | `shop · orders · view` | Inertia `Orders/Show` | `OrderController@show` |
| PATCH | `/orders/{order}` | `orders.update` | `shop · orders · edit` | Redirect | `OrderController@update` |
| DELETE | `/orders/{order}` | `orders.destroy` | `shop · orders · delete` | Redirect | `OrderController@destroy` |
| POST | `/orders/{order}/items` | `orders.items.add` | `shop · orders · edit` | Redirect | `OrderController@addItem` |
| PATCH | `/orders/{order}/items/{item}` | `orders.items.update` | `shop · orders · edit` | Redirect | `OrderController@updateItem` |
| DELETE | `/orders/{order}/items/{item}` | `orders.items.destroy` | `shop · orders · delete` | Redirect | `OrderController@destroyItem` |
| POST | `/orders/{order}/approve` | `orders.approve` | `shop · orders · edit` | Redirect | `OrderController@approve` |
| POST | `/orders/{order}/sms` | `orders.sms` | `shop · orders · edit` | Redirect | `OrderController@sendSms` |
| POST | `/orders/{order}/block` | `orders.block` | `shop · orders · edit` | Redirect | `OrderController@block` |
| POST | `/orders/{order}/refund-advance` | `orders.refundAdvance` | `shop · orders · edit` | Redirect | `OrderController@refundAdvance` |
| POST | `/orders/{order}/archive` | `orders.archive` | `shop · orders · edit` | Redirect | `OrderController@archive` |
| POST | `/orders/{order}/unarchive` | `orders.unarchive` | `shop · orders · edit` | Redirect | `OrderController@unarchive` |
| GET | `/orders/{order}/invoice` | `orders.invoice` | `shop · orders · view` | Inertia `Orders/Invoice` | `OrderController@invoice` |
| GET | `/orders/{order}/packing-slip` | `orders.packingSlip` | `shop · orders · view` | Inertia `Orders/PackingSlip` | `DeliveryController@packingSlip` |
| GET | `/orders/dashboard` | `orders.dashboard` | `shop · orders · view` | Inertia `Orders/Dashboard` | `OrderToolsController@dashboard` |
| GET | `/orders/dashboard/export` | `orders.dashboard.export` | `shop · orders · export` | CSV stream | `OrderToolsController@dashboardExport` |
| GET | `/orders/autopick` | `orders.autopick` | `shop · orders · view` | Inertia `Orders/AutoPick` | `OrderToolsController@autopick` |
| GET | `/orders/autopick/{status}/next` | `orders.autopick.next` | `shop · orders · view` | Redirect | `OrderToolsController@autopickNext` |
| POST | `/orders/autopick/toggle` | `orders.autopick.toggle` | `shop · orders · edit` | Redirect | `OrderToolsController@autopickToggle` |
| GET | `/orders/autocall` | `orders.autocall` | `shop · callcenter · view` | Inertia `Orders/AutoCall` | `OrderToolsController@autocall` |
| POST | `/orders/autocall/log` | `orders.autocall.log` | `shop · callcenter · edit` | Redirect | `OrderToolsController@autocallLog` |
| GET | `/orders/block-list` | `orders.blocklist` | `shop · orders · view` | Inertia `Orders/BlockList` | `OrderToolsController@blocklist` |
| POST | `/orders/block-list` | `orders.blocklist.store` | `shop · orders · edit` | Redirect | `OrderToolsController@blockStore` |
| POST | `/orders/block-list/cleanup` | `orders.blocklist.cleanup` | `shop · orders · edit` | Redirect | `OrderToolsController@blockCleanup` |
| DELETE | `/orders/block-list/{block}` | `orders.blocklist.destroy` | `shop · orders · delete` | Redirect | `OrderToolsController@blockDestroy` |
| GET | `/orders/preorders` | `orders.preorders` | `shop · orders · view` | Inertia `Orders/Preorders` | `OrderToolsController@preorders` |
| POST | `/orders/preorders/{order}/notify` | `orders.preorders.notify` | `shop · orders · edit` | Redirect | `OrderToolsController@preorderNotify` |
| GET | `/orders/super-edit` | `orders.superedit` | `shop · orders · edit · ownerOnly` | Inertia `Orders/SuperEdit` | `OrderToolsController@superEdit` |
| POST | `/orders/super-edit/{order}` | `orders.superedit.save` | `shop · orders · edit · ownerOnly` | Redirect | `OrderToolsController@superEditSave` |

---

## 2. Inertia Pages, Query Params & Props

### `Orders/Index` (`GET /orders`, `orders.index`)
- **Query params (with defaults):**
  - `status`: string, default `'All'` (accepts `All`, `Archived`, any `Order::STATUSES` or `Order::EXTRA_STATUSES`)
  - `search`: string, default `''` (matches invoice_no, customer_name, customer_phone, courier_cn)
  - `per_page`: int, default `20` (clamped to allowed page sizes)
  - `call`: string, default `''` (`uncalled` | `called` | `''`)
  - `from`: date string `Y-m-d`, default `''`
  - `to`: date string `Y-m-d`, default `''`
  - `source`: string, default `''`
  - `processed_by`: string, default `''`
  - `product_code`: string, default `''`
  - `tag`: string, default `''`
  - `page`: int, default `1`
- **Props:**
  - `orders`: Laravel paginator (`data[]`, `current_page`, `last_page`, `per_page`, `total`, `links[]`, `prev_page_url`, `next_page_url`). Each row has:
    - `id: int`, `invoice: string`, `created: string`, `created_time: string`, `name: string`, `phone: string`, `address: string`, `items: array<{id, name, variant_name: ?string, sku: ?string, qty: int, price: float, image: ?string, stock: bool}>`, `items_text: string`, `total: float`, `advance: float`, `due: float`, `status: string`, `processing_status: ?string`, `source: string`, `source_label: string`, `courier: ?string`, `cn: ?string`, `delivery_method: ?string`, `tags: string[]`, `note: ?string`, `processed_by: ?string`, `is_preorder: bool`, `archived: bool`, `repeat_count: int`, `fraud: {rate: int|float, verdict: string, delivered: int, cancelled: int, total: int}`
  - `counts`: `Record<string, int>` (status tab badge counts)
  - `filters`: `{status, search, per_page, call, from, to, source, processed_by, product_code, tag}`
  - `sources`: `Array<{code: string, label: string}>`
  - `staff`: `string[]` (distinct `processed_by` names)
  - `tags`: `string[]`
  - `statuses`: `string[]`
  - `callCenter`: `{enabled: bool, can_call: bool}` (nullable/optional depending on pack)

### `Orders/Create` (`GET /orders/create`, `orders.create`)
- **Query params:** `product_id: ?int`, `customer_name: string=''`, `customer_phone: string=''`, `customer_address: string=''`
- **Props:**
  - `products`: `Array<{id, name, sku, price, stock, image, variants: Array<{id, name, sku, price, stock}>}>`
  - `sources`: `Array<{code, label}>`
  - `deliveryMethods`: `Array<{id, name, provider, charge_inside, charge_outside}>`
  - `paymentMethods`: `string[]`
  - `tags`: `string[]`
  - `settings`: `{mandatory_source: bool, mandatory_note: bool, txn_required: bool, default_inside_charge: float, default_outside_charge: float, invoice_prefix: string}`
  - `prefill`: `{product_id: ?int, customer_name: string, customer_phone: string, customer_address: string}`

### `Orders/Show` (`GET /orders/{order}`, `orders.show`)
- **Props:**
  - `order`: full order row + `email: ?string`, `alt_phone: ?string`, `district: ?string`, `area: ?string`, `subtotal: float`, `discount: float`, `delivery_charge: float`, `advance: float`, `txn_id: ?string`, `payment_method: ?string`, `shipping_note: ?string`, `delivery_note: ?string`, `note: ?string`, `cancellation_reason: ?string`, `reference_link: ?string`, `cross_sale: bool`, `preorder_reason: ?string`, `notify_date: ?string`, `ip_address: ?string`, `device_hash: ?string`, `approved_at: ?string`, `shipped_at: ?string`, `delivered_at: ?string`, `returned_at: ?string`, `archived_at: ?string`, `booked_with: ?string`, `deliverable_by_hand: bool`, `courier_status: ?string`, `courier_method_id: ?int`, `history: Array<{id, type, message, user_name: ?string, created_at: string}>`, `customer_orders: Array<{id, invoice, status, total, created}>`
  - `products`: catalog list for adding items
  - `sources`: `Array<{code, label}>`
  - `deliveryMethods`: `string[]`
  - `statusOptions`: `string[]` (from `Order::changeStatusOptions()`)
  - `cancelReasons`: `string[]` (`Order::CANCEL_REASONS`)
  - `tags`: `string[]`
  - `canSuperEdit`: `bool`

### `Orders/Invoice` (`GET /orders/{order}/invoice`, `orders.invoice`)
- **Props:** `order` (invoice details, items, totals, customer, courier CN, barcode), `business` (`name`, `phone`, `address`, `logo`, `invoice_footer`, `invoice_header`).

### `Orders/PackingSlip` (`GET /orders/{order}/packing-slip`, `orders.packingSlip`)
- **Query params:** `doc`: `?string` (e.g., `'sticker'` | `'slip'`, default `null`)
- **Props:** `order`, `business`, `doc: ?string`, `barcode`.

### `Orders/Dashboard` (`GET /orders/dashboard`, `orders.dashboard`)
- **Props:** `stats` (today/month counts, revenue, status breakdown), `dailyChart[]`, `sourceBreakdown[]`, `staffPerformance[]`, `recentOrders[]`.

### `Orders/AutoPick` (`GET /orders/autopick`, `orders.autopick`)
- **Props:** `enabled: bool`, `queues: Array<{status: string, count: int}>`, `myPicked: Array<{id, invoice, customer_name, status, updated_at}>`.

### `Orders/AutoCall` (`GET /orders/autocall`, `orders.autocall`)
- **Props:** `queue[]` (pending orders awaiting confirmation call), `logs[]` (recent call logs), `outcomes: string[]` (`verified`, `no_answer`, `phone_off`, `wrong_number`, `failed`).

### `Orders/BlockList` (`GET /orders/block-list`, `orders.blocklist`)
- **Props:** `blocks[]` (`id`, `type`, `value`, `reason`, `expires_at`, `created_at`), `expiredCount: int`.

### `Orders/Preorders` (`GET /orders/preorders`, `orders.preorders`)
- **Query params:** `tab: string='all'`, `reason: string=''`, `code: string=''`
- **Props:** `orders[]`, `counts`, `filters: {tab, reason, code}`, `reasons: string[]`.

### `Orders/SuperEdit` (`GET /orders/super-edit`, `orders.superedit`) — Owner Only
- **Query params:** `invoice: ?string`
- **Props:** `invoice: ?string`, `order: ?object` (nullable when not searched/not found), `statuses: string[]` (`Order::STATUSES` + `Order::EXTRA_STATUSES`).

---

## 3. Mutations, Validation Rules, Flash Keys & Side Effects

> **Correction vs old `frontend-contract.md`:** In the old contract, `Orders/Show` and `Orders/Index` incorrectly mapped 9 endpoints (`/items`, `/approve`, `/sms`, `/block`, `/refund-advance`, `/archive`, `/unarchive`) to `orders.superedit.save`. The true route names are listed below.

### `POST /orders` (`orders.store`)
- **Validation:**
  - `customer_name`: `required|string|max:120`
  - `customer_phone`: `required|string|max:25`
  - `customer_email`: `nullable|string|max:120`
  - `alt_phone`: `nullable|string|max:25`
  - `customer_address`: `required|string|max:500`
  - `district`: `nullable|string|max:80`
  - `area`: `nullable|string|max:80`
  - `source`: `($mandatorySource ? required : nullable)|string|max:40`
  - `delivery_method`: `nullable|string|max:120`
  - `shipping_note`: `($mandatoryNote ? required : nullable)|string|max:350`
  - `delivery_note`: `nullable|string|max:500`
  - `mode`: `required|in:manual,approved,preorder`
  - `preorder_reason`: `nullable|string|max:80`
  - `notify_date`: `nullable|date`
  - `discount`, `delivery_charge`, `advance`: `nullable|numeric|min:0`
  - `txn_id`: `($txnRequired ? required : nullable)|string|max:80`
  - `tags`: `nullable|array`
  - `payment_method`: `nullable|string|max:60`
  - `reference_link`: `nullable|string|max:255`
  - `cross_sale`: `nullable|boolean`
  - `invoice_prefix`: `nullable|string|max:20`
  - `items`: `required|array|min:1`; `items.*.product_id`: `nullable|integer`; `items.*.name`: `required|string|max:160`; `items.*.sku`: `nullable|string|max:60`; `items.*.variant_id`: `nullable|integer`; `items.*.qty`: `required|integer|min:1`; `items.*.price`: `required|numeric|min:0`
- **Flash:** `success` | `error`
- **Side effects:** Creates `Order` + `OrderItem` rows via `OrderService`, deducts 1 point from business token balance, reserves stock if `manage_stock`, upserts `Customer`, posts advance to finance if `advance > 0`, logs order history.

### `PATCH /orders/{order}` (`orders.update`)
- **Validation:**
  - `source`: `nullable|string|max:40`
  - `processing_status`: `nullable|in:Processing,Good But No Response,No Response,Advance Payment,On Hold,Stock Out,Cancel`
  - `cancellation_reason`: `nullable|in:Customer Request,Wrong Number,Phone Off,No Answer,Out of Stock,Duplicate Order,Fraud,Price Issue,Advance Payment Issue,Other`
  - `delivery_method`: `nullable|string|max:120`
  - `delivery_note`: `nullable|string|max:500`
  - `shipping_note`: `nullable|string|max:350`
  - `tags`: `nullable|array`
  - `note`: `nullable|string|max:500`
  - `advance_payment`, `discount`, `delivery_charge`: `nullable|numeric|min:0`
  - `cross_sale`, `is_preorder`: `nullable|boolean`
- **Flash:** `success` | `error`
- **Side effects:** Updates order fields, recalculates `grand_total`, syncs advance in `FinanceService`, cancels order & releases stock if `processing_status === 'Cancel'`, syncs status back to WooCommerce if linked.

### `POST /orders/{order}/items` (`orders.items.add`)
- **Validation:** `product_id: required|integer`, `qty: required|integer|min:1|max:999`
- **Flash:** `success` | `error`
- **Side effects:** Appends `OrderItem` (or increments qty), adjusts reserved stock, recalculates `subtotal` & `grand_total`.

### `PATCH /orders/{order}/items/{item}` (`orders.items.update`)
- **Validation:** `qty: required|integer|min:1|max:999`, `price: required|numeric|min:0`
- **Flash:** `success`
- **Side effects:** Updates line item qty/price, adjusts stock reservation delta, recalculates order totals.

### `DELETE /orders/{order}/items/{item}` (`orders.items.destroy`)
- **Validation:** None (must leave at least 1 item or handled by controller)
- **Flash:** `success`
- **Side effects:** Deletes `OrderItem`, releases reserved stock, recalculates order totals.

### `POST /orders/{order}/approve` (`orders.approve`)
- **Query/Input:** `next: boolean` (optional; if true redirects to next pending order)
- **Flash:** `success` | `error`
- **Side effects:** Transitions order to `Processing` (`approved_at = now()`), pushes status to WooCommerce if linked, triggers outbound webhook if configured.

### `POST /orders/bulk-status` (`orders.bulkStatus`)
- **Validation:** `ids: required|array|min:1|max:100`, `ids.*: integer`, `status: required|in:Processing,Shipped,Delivered,Returned,Cancelled`
- **Flash:** `success` | `error`
- **Side effects:** Bulk transitions owned orders via `OrderService` with stock/finance/Woo sync per order.

### `POST /orders/{order}/sms` (`orders.sms`)
- **Validation:** `type: required|in:reminder,advance`
- **Flash:** `success` | `error`
- **Side effects:** Sends SMS via business SMS gateway and records in `sms_logs` + order history.

### `POST /orders/{order}/block` (`orders.block`)
- **Validation:** `type: required|in:ip,phone,device`
- **Flash:** `success`
- **Side effects:** Inserts matching identifier from the order into `block_lists`.

### `POST /orders/{order}/refund-advance` (`orders.refundAdvance`)
- **Flash:** `success` | `error`
- **Side effects:** Zeroes `advance` on order and posts reversing refund transaction in `FinanceService`.

### `POST /orders/{order}/archive` (`orders.archive`) & `POST /orders/{order}/unarchive` (`orders.unarchive`)
- **Flash:** `success` | `error`
- **Side effects:** Sets/clears `archived_at` timestamp (archived orders are hidden from default `All` view).

### `DELETE /orders/{order}` (`orders.destroy`)
- **Input:** `reason: string` (default `'Deleted by staff'`)
- **Flash:** `success` | `error`
- **Side effects:** Soft-deletes / archives to `deletion_logs` (restorable in Settings), releases stock if applicable. Points are NEVER refunded.

### `POST /orders/autopick/toggle` (`orders.autopick.toggle`) & `GET /orders/autopick/{status}/next` (`orders.autopick.next`)
- **Input:** `enabled: boolean`
- **Flash:** `success` (on `next` when queue empty)
- **Side effects:** Toggles staff auto-pick setting or claims next unassigned order in `{status}` and redirects to `orders.show`.

### `POST /orders/autocall/log` (`orders.autocall.log`)
- **Validation:** `order_id: nullable|integer`, `phone: required|string|max:25`, `outcome: required|in:verified,no_answer,phone_off,wrong_number,failed`, `minutes: nullable|integer|min:0|max:60`
- **Flash:** `success`
- **Side effects:** Logs manual/legacy auto-call attempt and updates order status/history.

### `POST /orders/block-list` (`orders.blocklist.store`), `POST /orders/block-list/cleanup` (`orders.blocklist.cleanup`), `DELETE /orders/block-list/{block}` (`orders.blocklist.destroy`)
- **Validation (store):** `type: required|in:ip,phone,device`, `value: required|string|max:120`, `reason: nullable|string|max:160`, `expires_days: nullable|integer|min:1|max:3650`
- **Flash:** `success`
- **Side effects:** Creates/deletes block rules or purges expired entries.

### `POST /orders/preorders/{order}/notify` (`orders.preorders.notify`)
- **Flash:** `success` | `error`
- **Side effects:** Sends stock-arrived SMS to preorder customer and marks `preorder_notified = true`.

### `POST /orders/super-edit/{order}` (`orders.superedit.save`) — Owner Only
- **Validation:** `status: required|string|in:Pending,Processing,Shipped,Delivered,Returned,Cancelled,Incomplete,Pending Return,Pending Cancel,Lost`
- **Flash:** `success`
- **Side effects:** Forces order status override directly (owner-only escape hatch), records audit entry in order history.

---

## 4. Downloads / Exports

- `GET /orders/export` (`orders.export`): Query `status='All'`, `search=''`. Streams CSV of filtered orders.
- `GET /orders/dashboard/export` (`orders.dashboard.export`): Streams CSV of dashboard summary metrics.

---

## 5. Database Tables & Enums

- **`orders`**: `status` (`Pending`, `Processing`, `Shipped`, `Delivered`, `Returned`, `Cancelled`; extra: `Incomplete`, `Pending Return`, `Pending Cancel`, `Lost`), `processing_status` (`Processing`, `Good But No Response`, `No Response`, `Advance Payment`, `On Hold`, `Stock Out`, `Cancel`), `cancellation_reason` (10 values in `Order::CANCEL_REASONS`), `source`, `invoice_no`, `grand_total`, `advance`, `discount`, `delivery_charge`, `courier_cn`, `courier_method_id`, `is_preorder`, `archived_at`.
- **`order_items`**: `order_id`, `product_id`, `variant_id`, `name`, `sku`, `qty`, `price`, `cost`.
- **`order_histories`**: append-only timeline per order.
- **`order_sources`**: per-business `code`, `label`, `is_active`.
- **`block_lists`**: `business_id`, `type` (`ip`, `phone`, `device`), `value`, `reason`, `expires_at`.
- **`deletion_logs`**: recoverable deleted orders/records.
