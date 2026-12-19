# POS (Point of Sale) Module — Backend Contract

- **Scope:** In-shop counter sales (creates ordinary `Order` with `source = 'POS'`, deducts 1 point, shares single inventory & finance ledger), POS order history list, split payment, partial due collection, customer due lookup, and counter return/exchange.
- **Total routes:** 7 (all `web`, `auth`, `verified`, `totp`, `shop · orders`).
- **Inertia pages (2):** `Pos/Index`, `Orders/PosIndex`.
- **JSON endpoints (5):** `pos.customer`, `pos.lookup`, plus `pos.store`, `pos.orders.payments`, `pos.orders.return` (dual-mode: return JSON when `Accept: application/json`, or redirect with flash for Inertia form submits).
- **Controllers:** `PosController` (`app/Http/Controllers/PosController.php`), `OrderController@posOrders` (`app/Http/Controllers/OrderController.php:279`).

> **অবস্থা (Status Note):** POS split payment, আংশিক বকেয়া (partial due & due collection), customer lookup এবং return/exchange-এর backend **তৈরি আছে** (local commit `448051b`, `main`-এ push-এর অপেক্ষায় — contract নিচে সম্পূর্ণ দেওয়া হলো; `Not found` নয়)।

---

## 1. Routes & Permissions

| Method | URI | Route Name | Registry (`context · key · tick`) | Response | Controller |
|---|---|---|---|---|---|
| GET | `/pos` | `pos.index` | `shop · orders · view` | Inertia `Pos/Index` | `PosController@index` |
| POST | `/pos` | `pos.store` | `shop · orders · edit` | Redirect or JSON `201` | `PosController@store` |
| GET | `/pos/customer` | `pos.customer` | `shop · orders · view` | JSON | `PosController@customer` |
| GET | `/pos/lookup` | `pos.lookup` | `shop · orders · view` | JSON | `PosController@lookup` |
| POST | `/pos/orders/{order}/payments` | `pos.orders.payments` | `shop · orders · edit` | Redirect or JSON `200` | `PosController@collectDue` |
| POST | `/pos/orders/{order}/return` | `pos.orders.return` | `shop · orders · edit` | Redirect or JSON `201` | `PosController@returnSale` |
| GET | `/orders/pos` | `orders.pos` | `shop · orders · view` | Inertia `Orders/PosIndex` | `OrderController@posOrders` |

---

## 2. Inertia Pages, Query Params & Props

### `Pos/Index` (`GET /pos`, `pos.index`)
- **Query params:** `sale: ?int` (when set, loads the completed POS receipt into the `sale` prop)
- **Props:**
  - `products[]`: active business products:
    - `{id: int, name: string, sku: ?string, barcode: ?string, category_id: ?int, category: ?string, price: float, image: ?string, available: int, variants: Array<{id: int, name: string, sku: ?string, price: float, available: int}>}`
  - `categories[]`: `{id: int, name: string, parent_id: ?int, product_count: int}`
  - `paymentMethods`: `string[]` — exact values: `['Cash', 'bKash', 'Nagad', 'Rocket', 'Bank', 'Card']`
  - `today`: `{count: int, total: float, paid: float, due: float, by_method: Record<string, float>}` *(excludes Returned/Cancelled sales and `'Exchange Credit'` from till totals)*
  - `recent[]`: last 8 non-returned/non-cancelled POS sales today: `{id: int, invoice: string, total: float, paid: float, due: float, items: int, at: string}`
  - `sale`: `?object` (nullable; populated when `?sale={id}` matches an owned POS order — `PosService::saleArray($o)` with `line_items[]` and `items: int` unit count)

### `Orders/PosIndex` (`GET /orders/pos`, `orders.pos`)
- **Query params:** `search: string=''`, `from: string=''`, `to: string=''`, `per_page: int=20`, `page: int=1`
- **Props:** `orders` (paginator of `source = 'POS'` orders), `filters: {search, from, to, per_page}`, `summary`.
  > **Correction vs old `frontend-contract.md`:** Clicking a row opens `GET /orders/{order}` (`orders.show`), NOT `orders.pos`.

---

## 3. Mutations, Validation Rules, Flash Keys & Side Effects

### `POST /pos` (`pos.store`) — Create Counter Sale (Full, Split, or Partial/Full Due)
- **Validation:**
  - `items`: `required|array|min:1`
  - `items.*.product_id`: `required|integer`
  - `items.*.variant_id`: `nullable|integer`
  - `items.*.qty`: `required|integer|min:1|max:100000`
  - `discount`: `nullable|numeric|min:0`
  - `payment_method`: `required_without:payments|nullable|string|in:Cash,bKash,Nagad,Rocket,Bank,Card` *(legacy single-method mode)*
  - `payments`: `sometimes|array|max:10` *(split/partial/due mode; `[]` = full due, requires valid `customer_phone`)*
  - `payments.*.method`: `required|string|in:Cash,bKash,Nagad,Rocket,Bank,Card`
  - `payments.*.amount`: `required|numeric|min:0`
  - `payments.*.reference`: `nullable|string|max:120`
  - `customer_name`: `nullable|string|max:120`
  - `customer_phone`: `nullable|string|max:25`
- **Flash (Inertia):** `success` (`Sale completed`) | `error`
- **JSON response (`201`):** `{sale: SaleObject}` (on `422`: `{message: string, errors: Record<string, string[]>}`).
- **Side effects:** Re-prices cart server-side (`PosService::priceCart`), creates `Order` (`source = 'POS'`, `status = 'Delivered'`, `advance = paid`), deducts 1 token, deducts stock, records `pos_payments` rows (`kind = 'payment'`), syncs `advance` to `FinanceService`.

### `POST /pos/orders/{order}/payments` (`pos.orders.payments`) — Collect Due (তৈরি আছে, commit `448051b`)
- **Validation:**
  - `payments`: `sometimes|array|min:1|max:10` (`method`, `amount: min:0.01`, `reference: nullable|max:120`)
  - OR single-line shorthand: `method: required_without:payments|in:...`, `amount: required_without:payments|numeric|min:0.01`, `reference: nullable|max:120`
- **Flash (Inertia):** `success` (`Due payment taken`) | `error`
- **JSON response (`200`):** `{sale: SaleObject}`
- **Side effects:** Verifies `order` belongs to shop & `source === 'POS'`, appends `pos_payments` (`kind = 'due_collection'`), increments `order.advance` (cannot exceed `grand_total`), updates `FinanceService::syncOrderAdvance()`.

### `POST /pos/orders/{order}/return` (`pos.orders.return`) — Counter Return or Exchange (তৈরি আছে, commit `448051b`)
- **Validation:**
  - `items`: `required|array|min:1`; `items.*.order_item_id: required|integer`; `items.*.qty: required|integer|min:1|max:100000`
  - `reason`: `nullable|string|max:255`
  - `refund_method`: `nullable|string|in:Cash,bKash,Nagad,Rocket,Bank,Card` (default `'Cash'`)
  - `exchange_items`: `sometimes|array`; `exchange_items.*.product_id: required|integer`; `exchange_items.*.variant_id: nullable|integer`; `exchange_items.*.qty: required|integer|min:1|max:100000`
  - `exchange_discount`: `nullable|numeric|min:0`
  - `payments`: `sometimes|array|max:10` (`method`, `amount: min:0`, `reference`)
- **Flash (Inertia):** `success` (`Exchange completed` | `Return completed`) | `error`
- **JSON response (`201`):** `{return: {id, type, returned_value, refund_amount, credit_amount, items[]}, sale: SaleObject, exchange_sale: ?SaleObject}`
- **Side effects:** Restocks returned items, reduces original order `grand_total`/`advance` (or marks `Returned` if full return), records `pos_returns` + `pos_return_items` + `pos_payments` (`kind = 'refund'`), and if `exchange_items` provided creates linked exchange POS order (applying `Exchange Credit` + any extra payments).

---

## 4. Read-Only JSON Lookup Endpoints (তৈরি আছে, commit `448051b`)

### `GET /pos/customer` (`pos.customer`)
- **Query params:** `phone: string=''`
- **Response (`200`):**
  - Invalid phone: `{found: false, due_total: 0, orders: []}`
  - Valid phone: `{found: bool, customer: ?{id, name, phone, address}, due_total: float, orders: Array<{id, invoice, total, paid, due, at}>, previous_pos_orders: int}` *(counts only Delivered POS orders with `grand_total > advance`)*.

### `GET /pos/lookup` (`pos.lookup`)
- **Query params:** `invoice: string` (falls back to `q: string=''`)
- **Response:** `200` `{found: true, sale: SaleObject}` or `404` `{found: false}`.

---

## 5. Database Tables & Enums

- **`orders`** (`source = 'POS'`, `payment_method`: single method name, `'Split'`, or `'Due'`).
- **`pos_payments`**: `business_id`, `order_id`, `pos_return_id: ?int`, `kind` (`payment`, `due_collection`, `refund`), `method` (`Cash`, `bKash`, `Nagad`, `Rocket`, `Bank`, `Card`, `Exchange Credit`), `amount`, `reference`, `note`, `user_id`.
- **`pos_returns`**: `business_id`, `order_id`, `exchange_order_id: ?int`, `type` (`return`, `exchange`), `returned_value`, `refund_amount`, `credit_amount`, `reason`, `user_id`.
- **`pos_return_items`**: `pos_return_id`, `order_item_id`, `product_id`, `variant_id`, `name`, `variant_name`, `qty`, `unit_price`.
