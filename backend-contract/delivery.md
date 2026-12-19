# Delivery & Courier Ledger Module — Backend Contract

- **Scope:** Ready-to-ship booking queue, single & bulk courier dispatch, parcel tracking & follow-up, barcode scan (shipping/delivery/return/RTS), courier ledger, invoice upload & reconciliation, payment proposals & dispute marking, and 6 public courier webhook receivers.
- **Total routes:** 26 (20 authenticated shop routes + 6 public courier webhooks).
- **Inertia pages (5):** `Delivery/ReadyToShip`, `Delivery/Parcels`, `Delivery/Scan`, `Delivery/Ledger`, `Delivery/InvoiceUpload`.
- **JSON endpoints (9):** `delivery.scan.apply`, `delivery.invoice.preview`, `delivery.payments.propose`, plus 6 `/api/webhooks/{courier}/dm/{method}` endpoints.
- **Controllers:** `DeliveryController` (`app/Http/Controllers/DeliveryController.php`), `CourierLedgerController` (`app/Http/Controllers/CourierLedgerController.php`), `WebhookController` (`app/Http/Controllers/WebhookController.php`).

---

## 1. Routes & Permissions

| Method | URI | Route Name | Registry (`context · key · tick · flags`) | Response | Controller |
|---|---|---|---|---|---|
| GET | `/delivery/ready` | `delivery.ready` | `shop · delivery · view` | Inertia `Delivery/ReadyToShip` | `DeliveryController@ready` |
| POST | `/delivery/send` | `delivery.send` | `shop · delivery · edit` | Redirect | `DeliveryController@send` |
| POST | `/delivery/send-bulk` | `delivery.sendBulk` | `shop · delivery · edit` | Redirect | `DeliveryController@sendBulk` |
| POST | `/delivery/{order}/retry` | `delivery.retry` | `shop · delivery · edit` | Redirect | `DeliveryController@retry` |
| POST | `/delivery/{order}/change-courier` | `delivery.changeCourier` | `shop · delivery · edit` | Redirect | `DeliveryController@changeCourier` |
| POST | `/delivery/{order}/cancel-booking` | `delivery.cancelBooking` | `shop · delivery · edit` | Redirect | `DeliveryController@cancelBooking` |
| POST | `/delivery/{order}/force-check` | `delivery.forceCheck` | `shop · delivery · edit` | Redirect | `DeliveryController@forceCheck` |
| GET | `/delivery/parcels` | `delivery.parcels` | `shop · delivery · view` | Inertia `Delivery/Parcels` | `DeliveryController@parcels` |
| PATCH | `/delivery/parcels/{order}` | `delivery.parcel.update` | `shop · delivery · edit` | Redirect | `DeliveryController@updateParcel` |
| GET | `/delivery/entries/export` | `delivery.entries.export` | `shop · delivery · export` | CSV stream | `DeliveryController@entriesExport` |
| GET | `/delivery/scan` | `delivery.scan` | `shop · delivery · view` | Inertia `Delivery/Scan` | `DeliveryController@scanPage` |
| POST | `/delivery/scan` | `delivery.scan.apply` | `shop · delivery · edit` | JSON | `DeliveryController@scan` |
| GET | `/delivery/ledger` | `delivery.ledger` | `shop · delivery · view` | Inertia `Delivery/Ledger` | `CourierLedgerController@ledger` |
| GET | `/delivery/invoice` | `delivery.invoice` | `shop · delivery · view` | Inertia `Delivery/InvoiceUpload` | `CourierLedgerController@workbench` |
| POST | `/delivery/invoice/preview` | `delivery.invoice.preview` | `shop · delivery · edit` | JSON | `CourierLedgerController@uploadPreview` |
| POST | `/delivery/invoice/confirm` | `delivery.invoice.confirm` | `shop · delivery · edit` | Redirect | `CourierLedgerController@uploadConfirm` |
| POST | `/delivery/payments/propose` | `delivery.payments.propose` | `shop · delivery · edit` | JSON | `CourierLedgerController@proposePayment` |
| POST | `/delivery/payments` | `delivery.payments.store` | `shop · delivery · edit` | Redirect | `CourierLedgerController@storePayment` |
| POST | `/delivery/pull` | `delivery.pull` | `shop · delivery · edit` | Redirect | `CourierLedgerController@pull` |
| POST | `/delivery/allocations/{allocation}/dispute` | `delivery.allocations.dispute` | `shop · delivery · edit` | Redirect | `CourierLedgerController@markDisputed` |
| POST | `/api/webhooks/steadfast/dm/{method}` | `api.webhooks.steadfast` | `public` (CSRF exempt) | JSON | `WebhookController@steadfast` |
| POST | `/api/webhooks/pathao/dm/{method}` | `api.webhooks.pathao` | `public` (CSRF exempt) | JSON | `WebhookController@pathao` |
| POST | `/api/webhooks/carrybee/dm/{method}` | `api.webhooks.carrybee` | `public` (CSRF exempt) | JSON | `WebhookController@carrybee` |
| POST | `/api/webhooks/paperfly/dm/{method}` | `api.webhooks.paperfly` | `public` (CSRF exempt) | JSON | `WebhookController@paperfly` |
| POST | `/api/webhooks/redx/dm/{method}` | `api.webhooks.redx` | `public` (CSRF exempt) | JSON | `WebhookController@redx` |
| POST | `/api/webhooks/ecourier/dm/{method}` | `api.webhooks.ecourier` | `public` (CSRF exempt) | JSON | `WebhookController@ecourier` |

---

## 2. Inertia Pages, Query Params & Props

### `Delivery/ReadyToShip` (`GET /delivery/ready`, `delivery.ready`)
- **Query params:** `search: string=''`
- **Props:**
  - `orders[]`: approved/processing orders awaiting courier booking (`id`, `invoice`, `name`, `phone`, `address`, `district`, `area`, `total`, `advance`, `cod`, `items_text`, `booking_status`, `booking_error`, `suggested_method_id: ?int`, `courier_cn: ?string`, `created`)
  - `methods[]`: configured `DeliveryMethod` list (`id`, `name`, `provider`, `mode`, `is_default`, `pickup_stores[]`)
  - `filters`: `{search: string}`

### `Delivery/Parcels` (`GET /delivery/parcels`, `delivery.parcels`)
- **Query params:**
  - `status`: string, default `'In Transit'`
  - `search`: string, default `''`
  - `courier`: string, default `''`
  - `age_from`: `?int`, default `null`
  - `age_to`: `?int`, default `null`
  - `tag`: string, default `''`
  - `in_charge`: string, default `''`
- **Props:**
  - `parcels[]`: shipped/in-transit/delivered/returned parcels with `id`, `invoice`, `cn`, `courier`, `status`, `courier_status`, `name`, `phone`, `cod`, `age_days`, `call_slot: ?string`, `call_status: ?string`, `in_charge: ?string`, `return_tag: ?string`, `claim_status: ?string`, `claim_amount: ?float`, `last_checked: ?string`
  - `counts`: `Record<string, int>`
  - `filters`: `{status, search, courier, age_from, age_to, tag, in_charge}`
  - `couriers`: `string[]`, `staff`: `string[]`, `returnTags`: `string[]`

### `Delivery/Scan` (`GET /delivery/scan`, `delivery.scan`)
- **Props:** `returnTags: string[]`, `recentScans[]`, `isAdmin: bool`.

### `Delivery/Ledger` (`GET /delivery/ledger`, `delivery.ledger`)
- **Props:**
  - `summary`: `{total_receivable, total_received, pending_settlement, disputed_amount}`
  - `couriers[]`: per-courier balance cards (`method_id`, `name`, `provider`, `receivable`, `received`, `parcel_count`, `supports_pull: bool`)
  - `payments[]`: recent courier settlements (`id`, `method_name`, `amount`, `date`, `reference`, `deposit_account`, `allocations[]`)
  - `accounts[]`: finance deposit accounts (`id`, `name`, `type`)
  - `unsettled[]`: delivered orders with unpaid COD

### `Delivery/InvoiceUpload` (`GET /delivery/invoice`, `delivery.invoice`)
- **Props:** `methods[]`, `accounts[]`, `recentUploads[]`.

---

## 3. Mutations, Validation Rules, Flash Keys & Side Effects

### `POST /delivery/send` (`delivery.send`)
- **Validation:** `order_id: required|integer`, `method_id: nullable|integer`, `cn: nullable|string|max:120`, `pickup_store_id: nullable|integer`
- **Flash:** `booking_done` (array with order/CN summary) | `success` | `error`
- **Side effects:** Books parcel via `BookingService` (API courier or manual CN), stores `courier_cn`, transitions order to `Shipped`, deducts stock if not yet shipped, syncs WooCommerce.

### `POST /delivery/send-bulk` (`delivery.sendBulk`)
- **Validation:** `order_ids: required|array|min:1`, `order_ids.*: integer`, `method_id: nullable|integer`, `cn_map: nullable|array`
- **Flash:** `booking_done` | `success` | `error`
- **Side effects:** Iterates `order_ids` through `BookingService`; reports booked vs failed counts.

### `POST /delivery/{order}/retry` (`delivery.retry`)
- **Flash:** `booking_done` | `success` | `error`
- **Side effects:** Retries failed courier booking for the order.

### `POST /delivery/{order}/change-courier` (`delivery.changeCourier`)
- **Validation:** `method_id: required|integer`
- **Side effects:** Switches `courier_method_id` on an unbooked/failed order.

### `POST /delivery/{order}/cancel-booking` (`delivery.cancelBooking`)
- **Flash:** `success`
- **Side effects:** Clears pending booking state/CN and returns order to `Processing`.

### `POST /delivery/{order}/force-check` (`delivery.forceCheck`)
- **Side effects:** Polls live courier API for current consignment status and updates `courier_status` / order status.

### `PATCH /delivery/parcels/{order}` (`delivery.parcel.update`)
- **Validation:** `call_slot: nullable|string|max:20`, `call_status: nullable|string|max:30`, `in_charge: nullable|string|max:120`, `return_tag: nullable|string|max:120`, `claim_status: nullable|string|max:30`, `claim_amount: nullable|numeric|min:0`
- **Flash:** `success`
- **Side effects:** Updates parcel follow-up metadata and courier damage/loss claim fields.

### `POST /delivery/invoice/confirm` (`delivery.invoice.confirm`)
- **Validation:** `lines: required|array|min:1`, `lines.*.invoice: required|string`, `lines.*.paid_amount: required|numeric`, `source: nullable|in:upload,manual`, `deposit_account: nullable|string|max:120`
- **Flash:** `success`
- **Side effects:** Creates `CourierPayment` + `CourierPaymentAllocation` rows, posts income to `FinanceService` deposit account, marks matched orders settled.

### `POST /delivery/payments` (`delivery.payments.store`)
- **Validation:** `method_id: required|integer`, `amount: required|numeric|min:1`, `date: required|date`, `reference: nullable|string|max:120`, `deposit_account: nullable|string|max:120`, `allocations: required|array|min:1`, `allocations.*.order_id: required|integer`, `allocations.*.amount: required|numeric|min:0`
- **Flash:** `success`
- **Side effects:** Records lump-sum courier payout, allocates across specified orders, posts deposit to finance ledger.

### `POST /delivery/pull` (`delivery.pull`)
- **Validation:** `method_id: required|integer`
- **Flash:** `success` | `error`
- **Side effects:** Pulls latest settlement/status feed from supported courier APIs.

### `POST /delivery/allocations/{allocation}/dispute` (`delivery.allocations.dispute`)
- **Flash:** `success`
- **Side effects:** Marks courier payout allocation as `disputed` for reconciliation follow-up.

---

## 4. JSON Endpoints

### `POST /delivery/scan` (`delivery.scan.apply`)
- **Validation:** `code: required|string|max:120`, `type: required|in:shipping,delivery,return,rts`, `return_tag: nullable|string|max:120`, `all_biz: nullable|boolean`
- **Response (JSON):** `{ok: bool, message: string, order?: {id, invoice, name, status, cn, total}}`.
- **Side effects:** Applies scan action (`shipping` → Shipped; `delivery` → Delivered only if `deliverableByHand()`; `return`/`rts` → Returned + restock).

### `POST /delivery/invoice/preview` (`delivery.invoice.preview`)
- **Validation:** `file: required|file|max:2048` (CSV/XLSX courier settlement sheet)
- **Response (JSON):** `{lines: Array<{invoice, matched: bool, order_id: ?int, expected: float, paid_amount: float, diff: float, status: string}>, summary: {matched, unmatched, total_paid}}`.

### `POST /delivery/payments/propose` (`delivery.payments.propose`)
- **Validation:** `method_id: required|integer`, `amount: required|numeric|min:1`
- **Response (JSON):** `{allocations: Array<{order_id, invoice, receivable, proposed_amount}>, remaining: float}` (FIFO proposal).

### Public Courier Webhooks (`/api/webhooks/{steadfast|pathao|carrybee|paperfly|redx|ecourier}/dm/{method}`)
- **Auth:** Per-method webhook token/signature verified inside `WebhookController`. CSRF exempt.
- **Response (JSON):** `{ok: true}` (or HTTP 401/403 on bad token).
- **Side effects:** Updates `orders.courier_status`, transitions `Shipped` → `Delivered` or `Returned`, adjusts stock on return, logs webhook event.

---

## 5. Database Tables & Enums

- **`delivery_methods`**: `provider` (`steadfast`, `pathao`, `carrybee`, `paperfly`, `redx`, `ecourier`, `manual`), `mode` (`live`, `test`), `credentials` (encrypted), `is_active`, `is_default`.
- **`courier_rules`**: auto-courier selection rules per district/area/weight.
- **`courier_payments`**: `business_id`, `delivery_method_id`, `amount`, `date`, `reference`, `deposit_account`, `source` (`upload`, `manual`, `api`).
- **`courier_payment_allocations`**: `courier_payment_id`, `order_id`, `amount`, `status` (`settled`, `disputed`).
- **`courier_webhook_logs`**: raw webhook delivery audit log.
