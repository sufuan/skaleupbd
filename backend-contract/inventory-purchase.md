# Inventory & Purchase Module — Backend Contract

- **Scope:** Product catalog (single/combo/wrap), variants, categories, brands, bulk import/export, stock ledger & physical reconciliation, multi-branch stock & transfers, warranty claims & settings, purchase orders, quick stock-in, receiving, vouchers, and suppliers/payables.
- **Total routes:** 49 (32 inventory + 17 purchase/supplier; all `web`, `auth`, `verified`, `totp`).
- **Inertia pages (14):**
  - Inventory (6): `Inventory/Dashboard`, `Inventory/Products`, `Inventory/AddProduct`, `Inventory/Ledger`, `Inventory/Branches`, `Inventory/Warranty`.
  - Purchase (8): `Purchase/Dashboard`, `Purchase/Index`, `Purchase/Create`, `Purchase/QuickStock`, `Purchase/Show`, `Purchase/Receive`, `Purchase/Voucher`, `Purchase/Suppliers`.
- **Controllers:** `InventoryController` (`app/Http/Controllers/InventoryController.php`), `InventoryOpsController` (`app/Http/Controllers/InventoryOpsController.php`), `PurchaseController` (`app/Http/Controllers/PurchaseController.php`).

---

## 1. Routes & Permissions

### Inventory (32 routes)
| Method | URI | Route Name | Registry (`context · key · tick`) | Response | Controller |
|---|---|---|---|---|---|
| GET | `/inventory/dashboard` | `inventory.dashboard` | `shop · inventory · view` | Inertia `Inventory/Dashboard` | `InventoryController@dashboard` |
| GET | `/inventory/products` | `inventory.products` | `shop · inventory · view` | Inertia `Inventory/Products` | `InventoryController@products` |
| GET | `/inventory/products/create` | `inventory.products.create` | `shop · inventory · view` | Inertia `Inventory/AddProduct` | `InventoryController@createProduct` |
| POST | `/inventory/products` | `inventory.products.store` | `shop · inventory · edit` | Redirect | `InventoryController@storeProduct` |
| POST | `/inventory/products/import` | `inventory.products.import` | `shop · inventory · edit` | Redirect | `InventoryController@importProducts` |
| GET | `/inventory/products/export` | `inventory.products.export` | `shop · inventory · export` | XLSX/CSV download | `InventoryController@exportProducts` |
| GET | `/inventory/products/template` | `inventory.products.template` | `shop · inventory · export` | XLSX download | `InventoryController@templateProducts` |
| PATCH | `/inventory/products/{product}` | `inventory.products.update` | `shop · inventory · edit` | Redirect | `InventoryController@updateProduct` |
| DELETE | `/inventory/products/{product}` | `inventory.products.destroy` | `shop · inventory · delete` | Redirect | `InventoryController@destroyProduct` |
| POST | `/inventory/products/{product}/copy` | `inventory.products.copy` | `shop · inventory · edit` | Redirect | `InventoryController@copyProduct` |
| POST | `/inventory/products/{product}/toggle` | `inventory.products.toggle` | `shop · inventory · edit` | Redirect | `InventoryController@toggleProduct` |
| POST | `/inventory/products/{product}/adjust` | `inventory.products.adjust` | `shop · inventory · edit` | Redirect | `InventoryController@adjustStock` |
| POST | `/inventory/categories` | `inventory.categories.store` | `shop · inventory · edit` | Redirect | `InventoryController@storeCategory` |
| DELETE | `/inventory/categories/{category}` | `inventory.categories.destroy` | `shop · inventory · delete` | Redirect | `InventoryController@destroyCategory` |
| POST | `/inventory/brands` | `inventory.brands.store` | `shop · inventory · edit` | Redirect | `InventoryController@storeBrand` |
| DELETE | `/inventory/brands/{brand}` | `inventory.brands.destroy` | `shop · inventory · delete` | Redirect | `InventoryController@destroyBrand` |
| POST | `/inventory/products/{product}/variants` | `inventory.variants.store` | `shop · inventory · edit` | Redirect | `InventoryController@storeVariant` |
| PATCH | `/inventory/variants/{variant}` | `inventory.variants.update` | `shop · inventory · edit` | Redirect | `InventoryController@updateVariant` |
| DELETE | `/inventory/variants/{variant}` | `inventory.variants.destroy` | `shop · inventory · delete` | Redirect | `InventoryController@destroyVariant` |
| GET | `/inventory/ledger` | `inventory.ledger` | `shop · inventory · view` | Inertia `Inventory/Ledger` | `InventoryOpsController@ledger` |
| POST | `/inventory/reconcile` | `inventory.reconcile` | `shop · inventory · edit` | Redirect | `InventoryOpsController@reconcile` |
| GET | `/inventory/branches` | `inventory.branches` | `shop · inventory · view` | Inertia `Inventory/Branches` | `InventoryOpsController@branches` |
| POST | `/inventory/branches/toggle-stock` | `inventory.branches.toggleStock` | `shop · inventory · edit` | Redirect | `InventoryOpsController@toggleBranchStock` |
| POST | `/inventory/branches` | `inventory.branches.store` | `shop · inventory · edit` | Redirect | `InventoryOpsController@storeBranch` |
| PATCH | `/inventory/branches/{branch}` | `inventory.branches.update` | `shop · inventory · edit` | Redirect | `InventoryOpsController@updateBranch` |
| DELETE | `/inventory/branches/{branch}` | `inventory.branches.destroy` | `shop · inventory · delete` | Redirect | `InventoryOpsController@destroyBranch` |
| POST | `/inventory/transfers` | `inventory.transfers.store` | `shop · inventory · edit` | Redirect | `InventoryOpsController@storeTransfer` |
| PATCH | `/inventory/transfers/{transfer}` | `inventory.transfers.update` | `shop · inventory · edit` | Redirect | `InventoryOpsController@updateTransfer` |
| GET | `/inventory/warranty` | `inventory.warranty` | `shop · inventory · view` | Inertia `Inventory/Warranty` | `InventoryOpsController@warranty` |
| POST | `/inventory/warranty` | `inventory.warranty.store` | `shop · inventory · edit` | Redirect | `InventoryOpsController@storeClaim` |
| PATCH | `/inventory/warranty/{claim}` | `inventory.warranty.update` | `shop · inventory · edit` | Redirect | `InventoryOpsController@updateClaim` |
| POST | `/inventory/warranty-settings` | `inventory.warranty.settings` | `shop · inventory · edit` | Redirect | `InventoryOpsController@saveWarrantySettings` |

### Purchase & Suppliers (17 routes)
| Method | URI | Route Name | Registry (`context · key · tick`) | Response | Controller |
|---|---|---|---|---|---|
| GET | `/purchase` | `purchase.dashboard` | `shop · purchase · view` | Inertia `Purchase/Dashboard` | `PurchaseController@dashboard` |
| GET | `/purchases` | `purchases.index` | `shop · purchase · view` | Inertia `Purchase/Index` | `PurchaseController@index` |
| GET | `/purchases/create` | `purchases.create` | `shop · purchase · view` | Inertia `Purchase/Create` | `PurchaseController@create` |
| POST | `/purchases` | `purchases.store` | `shop · purchase · edit` | Redirect | `PurchaseController@store` |
| GET | `/purchases/quick` | `purchases.quick` | `shop · purchase · view` | Inertia `Purchase/QuickStock` | `PurchaseController@quickForm` |
| POST | `/purchases/quick` | `purchases.quick.store` | `shop · purchase · edit` | Redirect | `PurchaseController@storeQuick` |
| GET | `/purchases/{purchase}` | `purchases.show` | `shop · purchase · view` | Inertia `Purchase/Show` | `PurchaseController@show` |
| GET | `/purchases/{purchase}/voucher` | `purchases.voucher` | `shop · purchase · view` | Inertia `Purchase/Voucher` | `PurchaseController@voucher` |
| GET | `/purchases/{purchase}/receive` | `purchases.receive` | `shop · purchase · view` | Inertia `Purchase/Receive` | `PurchaseController@receiveForm` |
| POST | `/purchases/{purchase}/receive` | `purchases.receive.store` | `shop · purchase · edit` | Redirect | `PurchaseController@storeReceive` |
| POST | `/purchases/{purchase}/pay` | `purchases.pay` | `shop · purchase · edit` | Redirect | `PurchaseController@payPurchase` |
| DELETE | `/purchases/{purchase}` | `purchases.destroy` | `shop · purchase · delete` | Redirect | `PurchaseController@destroy` |
| GET | `/suppliers` | `suppliers.index` | `shop · purchase · view` | Inertia `Purchase/Suppliers` | `PurchaseController@suppliers` |
| POST | `/suppliers` | `suppliers.store` | `shop · purchase · edit` | Redirect | `PurchaseController@storeSupplier` |
| PATCH | `/suppliers/{supplier}` | `suppliers.update` | `shop · purchase · edit` | Redirect | `PurchaseController@updateSupplier` |
| DELETE | `/suppliers/{supplier}` | `suppliers.destroy` | `shop · purchase · delete` | Redirect | `PurchaseController@destroySupplier` |
| POST | `/suppliers/{supplier}/pay` | `suppliers.pay` | `shop · purchase · edit` | Redirect | `PurchaseController@paySupplier` |

---

## 2. Inertia Pages, Query Params & Props

- **`Inventory/Dashboard`**: `kpis` (total SKUs, stock value, low stock, out of stock, reserved), `lowStock[]`, `topMovers[]`, `recentMovements[]`.
- **`Inventory/Products`**: Query `search: string=''`. Props: `products[]` (with `variants[]`, `components[]`, `category_id`, `brand_id`, `price`, `cost`, `offer_price`, `stock_qty`, `reserved_qty`, `available`, `alert_qty`, `is_active`, `featured`, `type`, `image`), `categories[]`, `brands[]`, `filters: {search}`.
  > **Correction vs old `frontend-contract.md`:** `POST /inventory/products/{product}` with `_method: 'PATCH'` maps to `inventory.products.update` (not `inventory.products.import`).
- **`Inventory/AddProduct`**: `categories[]`, `brands[]`, `singleProducts[]` (for combo components), `warrantySettings`.
- **`Inventory/Ledger`**: Query `search: ?string`, `type: ?string`, `direction: ?string`, `from: ?string`, `to: ?string`. Props: `movements[]` (paginated), `products[]` (for reconciliation), `filters`.
- **`Inventory/Branches`**: `branchStockEnabled: bool`, `branches[]` (`id`, `name`, `type`, `address`, `phone`, `is_active`, `stock_units`), `transfers[]`, `products[]`.
- **`Inventory/Warranty`**: Query `search: ?string`, `status: ?string`. Props: `claims[]`, `products[]`, `settings` (`types[]`, `resolutions[]`, `reject_reasons[]`, `cancel_reasons[]`, `turnaround_days`, `default_period`, `default_type`, `terms`), `filters`.
- **`Purchase/Dashboard`**: Query `period: ?string`, `supplier: ?int`. Props: `kpis`, `topSuppliers[]`, `recentPurchases[]`, `dueAlerts[]`, `filters`.
- **`Purchase/Index`**: Query `tab: ?string`, `q: string=''`. Props: `purchases[]`, `counts`, `filters`, `accounts[]`.
- **`Purchase/Create` / `Purchase/QuickStock`**: `suppliers[]`, `products[]`.
- **`Purchase/Show` / `Purchase/Voucher` / `Purchase/Receive`**: `purchase` (with `supplier`, `items[]`, `payments[]`, `attachments[]`, `status`, `total`, `paid`, `due`), `accounts[]`, `business` (on voucher).
- **`Purchase/Suppliers`**: Query `tab: ?string`, `q: string=''`, `from: ?string`, `to: ?string`. Props: `suppliers[]` (with `total_purchased`, `total_paid`, `due`), `payments[]`, `accounts[]`, `filters`.

---

## 3. Validation Rules, Flash Keys & Side Effects

### Product Create / Update (`inventory.products.store`, `inventory.products.update`)
- **Validation:** `name: required|string|max:255`, `sku: nullable|string|max:120`, `barcode: nullable|string|max:120`, `price: required|numeric|min:0`, `cost: nullable|numeric|min:0`, `original_price: nullable|numeric|min:0`, `offer_price: nullable|numeric|min:0`, `offer_starts_at: nullable|date`, `offer_ends_at: nullable|date`, `aliases: nullable|string|max:500`, `max_discount_pct: nullable|integer|min:0|max:90`, `stock_qty: nullable|integer|min:0`, `alert_qty: nullable|integer|min:0`, `manage_stock|featured|is_active: boolean`, `type: nullable|string|in:single,combo,wrap`, `category_id: nullable|integer|exists:product_categories (scoped to business_id)`, `brand_id: nullable|integer|exists:product_brands (scoped to business_id)`, `weight: nullable|numeric|min:0`, `weight_unit: nullable|string|in:kg,g`, `short_description|long_description|shipping_note|admin_note: nullable|string`, `warranty_policy|warranty_period: nullable|string|max:255`, `image: nullable|image|max:4096`.
- **Nested variants (on store):** `variants.*.name: required|string|max:255`, `sku: nullable|string|max:120`, `price|cost: nullable|numeric|min:0`, `stock_qty: nullable|integer|min:0`.
- **Flash:** `success` | `error`.
- **Side effects:** Creates/updates product, uploads/removes image (`remove_image` bool), syncs combo components & variants, writes opening stock movement to `stock_movements`.

### Import / Export / Stock Adjustments / Variants / Taxonomy
- **`inventory.products.import`**: `file: required|file|mimes:xlsx,xls,csv,txt|max:10240`. Flash: `success` | `error`. Bulk upserts products & opening stock.
- **`inventory.products.export`**: Query `format: 'xlsx'|'csv'` (default `'xlsx'`). Streams file.
- **`inventory.products.template`**: Streams blank XLSX template.
- **`inventory.products.adjust`**: `delta: required|integer|not_in:0`, `reason: nullable|string|max:120`, `note: nullable|string|max:255`. Flash: `success` | `error`. Adjusts `stock_qty` and inserts `stock_movements` row.
- **`inventory.products.toggle`**: Input `field` (`is_active` | `featured`). Toggles boolean flag.
- **`inventory.products.copy`**: Clones product (and variants) with ` (Copy)` suffix. Flash: `success`.
- **`inventory.categories.store`**: `name: required|string|max:120`, `parent_id: nullable|integer|exists:product_categories (scoped)`. Flash: `success`.
- **`inventory.brands.store`**: `name: required|string|max:120`. Flash: `success`.
- **`inventory.variants.store`**: `name: required|string|max:255`, `sku: nullable|string|max:120`, `price|cost: nullable|numeric|min:0`, `stock_qty: nullable|integer|min:0`. Flash: `success`.
- **`inventory.variants.update`**: same + `stock_delta: nullable|integer`, `reason: nullable|string|max:120`. Flash: `success` | `error`.

### Ledger, Branches, Transfers & Warranty (`InventoryOpsController`)
- **`inventory.reconcile`**: `counts: required|array`, `counts.*: integer|min:0`. Flash: `success` | `error`. Computes delta per product and writes adjustment movements.
- **`inventory.branches.store` / `update`**: `name: required|string|max:120`, `type: required|string|in:store,warehouse,central`, `address: nullable|string|max:255`, `phone: nullable|string|max:30`, `is_active: boolean` (update). Flash: `success`.
- **`inventory.transfers.store`**: `from_branch_id: required|integer|exists:branches (scoped)`, `to_branch_id: required|integer|different:from_branch_id|exists:branches (scoped)`, `product_id: required|integer`, `qty: required|integer|min:1`, `cartons: nullable|integer|min:0`, `note: nullable|string|max:255`. Flash: `success` | `error`. Deducts from source branch into in-transit transfer.
- **`inventory.transfers.update`**: `status: required|string|in:received,cancelled`. Flash: `success` | `error`. Credits destination branch (`received`) or restores source branch (`cancelled`).
- **`inventory.warranty.store`**: `product_id: nullable|integer|exists:products (scoped)`, `customer_name: required|string|max:120`, `customer_phone: nullable|string|max:30`, `serial_no|invoice_no|type: nullable|string|max:120`, `issue: required|string`, `received_date: nullable|date`. Flash: `success`.
- **`inventory.warranty.update`**: `status: required|string|in:received,in_repair,sent_to_supplier,back_from_supplier,ready_for_pickup,closed,rejected,cancelled`, `resolution: nullable|string|max:120|required_if:status,closed|in:<configured resolutions>`, `reject_reason|cancel_reason: nullable|string|max:120`, `note: nullable|string`. Flash: `success` | `error`.
- **`inventory.warranty.settings`**: `types|resolutions|reject_reasons|cancel_reasons: array`, `turnaround_days: integer|min:1|max:90`, `default_period|default_type: nullable|string|max:60`, `terms: nullable|string`. Flash: `success`.

### Purchases & Suppliers (`PurchaseController`)
- **`purchases.store`**: `supplier_id: required|integer`, `date: required|date`, `note: nullable|string|max:2000`, `tags: nullable|string|max:255`, `items: required|array|min:1`, `items.*.product_id: required|integer`, `items.*.qty: required|integer|min:1`, `items.*.unit_cost: required|numeric|min:0`, `attachments: nullable|array|max:10`, `attachments.*: file|max:5120|mimes:jpg,jpeg,png,gif,webp,pdf`. Flash: `success`. Creates PO (`ordered` status).
- **`purchases.quick.store`**: `date: required|date`, `note: nullable|string|max:2000`, `items: required|array|min:1` (`product_id`, `qty`, `unit_cost`). Flash: `success`. Immediately receives stock & updates weighted average cost.
- **`purchases.receive.store`**: `lines: required|array`, `lines.*.received: nullable|integer|min:0`, `lines.*.damaged: nullable|integer|min:0`. Flash: `success` | `error`. Credits received qty to inventory & updates PO status (`partial` / `received`).
- **`purchases.pay` / `suppliers.pay`**: `amount: required|numeric|min:0.01`, `account_id: required|integer`, `date: required|date`, `note: nullable|string|max:300`. Flash: `success` | `error`. Records supplier payment & posts expense in `FinanceService`.
- **`suppliers.store` / `update`**: `name: required|string|max:120`, `phone: nullable|string|max:30`, `email: nullable|email|max:120`, `address: nullable|string|max:500`, `terms_days: nullable|integer|min:0|max:365`, `note: nullable|string|max:1000`. Flash: `success` | `error`.

---

## 4. Database Tables & Enums

- **`products`**: `type` (`single`, `combo`, `wrap`), `weight_unit` (`kg`, `g`), `stock_qty`, `reserved_qty`, `manage_stock`, `is_active`, `featured`.
- **`product_variants`**, **`product_categories`**, **`product_brands`**, **`product_combo_items`**.
- **`stock_movements`**: append-only ledger (`direction`: `in`/`out`, `type`, `qty`, `before_qty`, `after_qty`, `reference_type`, `reference_id`).
- **`branches`**: `type` (`store`, `warehouse`, `central`), `is_active`.
- **`branch_stocks`**, **`branch_transfers`** (`status`: `in_transit`, `received`, `cancelled`).
- **`warranty_claims`**: `status` (`received`, `in_repair`, `sent_to_supplier`, `back_from_supplier`, `ready_for_pickup`, `closed`, `rejected`, `cancelled`).
- **`purchases`**, **`purchase_items`**, **`suppliers`**, **`supplier_payments`**.
