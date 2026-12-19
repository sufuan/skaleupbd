# Scalenow Bd — Backend Contract Index

> **Verified against live local codebase:** `HEAD = 448051b` (`POS split payment, due and counter return`), following `22e217f` (PBX multi-contact ringing + proof harness) and `0e5df77` (WooCommerce 508 fix).
> **Verified via:** `php artisan route:list --json`, `app/Support/RouteRegistry.php`, `bootstrap/app.php`, all 66 controllers, 2 FormRequests, 119 models, and all 136 database tables from `database/migrations/`.
> **Read-only audit:** কোনো source code বদলানো হয়নি। কোনো secret, `.env` value বা আসল customer/seller data এখানে নেই।

---

## 1. Stack Versions (Verified)

| Layer | Package / Runtime | Exact Version |
|---|---|---|
| PHP | `php -v` | `8.4.26` (`composer.json`: `^8.3`) |
| Laravel | `php artisan --version` | `13.42.0` (`composer.json`: `^13.17`) |
| Inertia (Server) | `inertiajs/inertia-laravel` | `^2.0` |
| Inertia (Client) | `@inertiajs/react` | `^2.0.0` |
| React | `react` / `react-dom` | `^18.2.0` |
| Vite | `vite` / `laravel-vite-plugin` | `^8.0.0` / `^3.1` |
| Tailwind CSS | `tailwindcss` / `@tailwindcss/vite` | `^3.2.1` / `^4.0.0` |
| UI & HTTP | `@headlessui/react`, `lucide-react`, `axios` | `^2.0.0`, `^0.546.0`, `^1.21.1` |
| Auth & Routing | `laravel/sanctum`, `tightenco/ziggy`, `pragmarx/google2fa` | `^4.0`, `^2.0`, `^9.1` |
| Telephony & Push | `jssip`, `minishlink/web-push`, `phpoffice/phpspreadsheet` | `^3.10.1`, `^11.0`, `^5.11` |

---

## 2. Verified Counts (Ground Truth)

| Metric | Count | Breakdown / Verification Notes |
|---|---:|---|
| **Total Routes (`php artisan route:list`)** | **539** | **535** application routes across 13 modules + **4** Laravel internal routes (`GET /up`, `GET /sanctum/csrf-cookie`, `GET/PUT /storage/{path}`). |
| **Unique Inertia Pages** | **115** | 112 pages from old contract + 3 public pages (`Landing`, `Pricing`, `PrivacyPolicy`). Total `Inertia::render(...)` calls across `app/` + `routes/`: 118. |
| **JSON Endpoints** | **89** | AJAX/JSON app endpoints + `/storefront/integrations/*` (23) + `/call-center/*` telephony/session (10) + `/api/pbx/*` (3) + `/api/external/v1/*` (4) + `/api/webhooks/*` (10) + POS/Delivery/Growth/Settings/Shell JSON endpoints. |
| **Controllers** | **66** | Excluding abstract base `App\Http\Controllers\Controller`. |
| **Unrouted Public Controller Methods** | **12** | **2 truly unrouted/dead:** `PasswordSyncController::show`, `PasswordSyncController::update`. **4 Closure/Middleware-dispatched:** `LandingController::index`, `MetaAdsController::platform`, `StorefrontPublicController::home`, `StorefrontPublicController::page`. **6 internal public helpers:** `CallCenterController::pbxConfig`, `StaffRolesController::pageData`, `StorefrontPublicController::{renderPageHtml, brand, messengerUrl, productVm}`. |
| **Database Tables** | **136** | Net active tables parsed across all `database/migrations/*.php` (119 Eloquent models in `app/Models/`). |

---

## 3. Shared Inertia Props (`HandleInertiaRequests::share`)

Every Inertia response shares these 13 top-level keys (`app/Http/Middleware/HandleInertiaRequests.php`):
1. `auth` (`{user: ?{id, name, email, role, business_id, is_platform_admin, is_shop_owner, avatar}}`)
2. `nav` (sidebar structure computed from `RouteRegistry::menuFor($user)` + Call Center setup gate + pack features)
3. `storeSetup` (onboarding/setup gate state)
4. `pointsBalance` (`?int`)
5. `sfMenu` (Storefront sidebar sub-items state)
6. `viewAs` (`?{business_id, name}` when platform admin impersonates a seller)
7. `locale` (`'bn'` | `'en'`)
8. `translations` (`Record<string, string>` from `lang/{locale}.json`)
9. `translations_version` (`string`)
10. `notifications` (`{unread_count, items[]}`)
11. `sidebarCounts` (`Record<string, int>`)
12. `tokenGate` (`{blocked, balance, low, threshold}`)
13. `flash` (`{success, error, status, booking_done, fresh_api_key, slug_suggestions}`)

---

## 4. Core Files That MUST NEVER Be Overwritten (DO NOT TOUCH)

1. **Live Landing Page (Production, commit `923e2a6`):**
   - `app/Http/Controllers/LandingController.php`
   - `resources/js/Pages/Landing.jsx` (and its landing partials/assets)
2. **Call Center Live Telephony Engine, Dial Pad & SIP Bridge:**
   - `resources/js/phone.js`, `resources/js/Components/PhoneHost.jsx`, floating dial pad UI
   - `app/Http/Controllers/PbxApiController.php`, `app/Services/Pbx/*`, `deploy/pbx/*`, `vps-package/*`
   - `/call-center/phone-config`, `/call-center/call/*`, `/call-center/incoming*`, `/call-center/recent`, `/api/pbx/*`
3. **WooCommerce One-Click Connect Flow (Production, verified with `sitarafasion.com`, fixed in `0e5df77`):**
   - `app/Http/Controllers/Integrations/WooConnectController.php`
   - `app/Http/Controllers/Integrations/WooAuthCallbackController.php`
   - `app/Http/Controllers/Integrations/WooWebhookController.php`
   - `app/Http/Controllers/Integrations/WooStatusMapController.php`
   - `app/Services/Integrations/Woo*`
4. **Core App Bootstrap, Security & Permission Spine:**
   - `bootstrap/app.php` (middleware order, CSRF exemptions `api/external/*`, `api/webhooks/*`, `api/pbx/*`, unencrypted `sf_err` cookie)
   - `app/Support/RouteRegistry.php` (single default-deny permission map)
   - `app/Http/Middleware/{HandleInertiaRequests, PermissionGate, ResolveStorefrontHost, CallCenterSetupGate, TokenGate, SellerApprovalGate, StoreSetupGate, CheckInGate, ViewAsReadOnly, EnsureTotpVerified}.php`
   - `resources/js/app.jsx` (Inertia + Ziggy + `PhoneHost` mounting)

---

## 5. Module Contract Directory (13 Self-Contained Files)

| # | Module File | Routes | Inertia Pages | Scope |
|---|---|---:|---:|---|
| 1 | [`orders.md`](orders.md) | 35 | 11 | Orders CRUD, line items, bulk, autopick, autocall, blocklist, preorders, super edit, invoice, packing slip |
| 2 | [`delivery.md`](delivery.md) | 26 | 5 | Ready-to-ship, parcels, barcode scan, courier ledger, invoice upload, 6 courier webhooks |
| 3 | [`inventory-purchase.md`](inventory-purchase.md) | 49 | 14 | Products, variants, categories, brands, import/export, stock ledger, branches, transfers, warranty, POs, suppliers |
| 4 | [`pos.md`](pos.md) | 7 | 2 | Counter POS, POS orders list, **split payment, partial due, customer lookup, counter return/exchange** *(তৈরি আছে — commit `448051b`, contract দেওয়া হলো)* |
| 5 | [`messages.md`](messages.md) | 20 | 3 | Unified inbox, AI drafts, comments inbox, AI activity, Meta webhooks |
| 6 | [`call-center.md`](call-center.md) | 44 | 7 | Seller 5-step setup, dashboard, order calls, auto-call, missed callbacks, history, report, telephony JSON & PBX API |
| 7 | [`storefront.md`](storefront.md) | 74 | 8 | Storefront wizard/editor/pages/settings/domains, Connect Website, 23 `/storefront/integrations/*` JSON APIs, public shop, External API v1 |
| 8 | [`finance-reports.md`](finance-reports.md) | 31 | 14 | Finance accounts/ledger/cashflow/daily & month close, 8 Reports + export, Seller Billing / Point Packs |
| 9 | [`ads.md`](ads.md) | 16 | 5 | Meta Ads sync, manual ad spend, ad profit/ROAS, TikTok/Google Ads |
| 10 | [`hr-marketing-customers.md`](hr-marketing-customers.md) | 65 | 15 | HRM, Payroll, Marketing automation/SMS/Growth JSON, Customers CRM, Work Inbox, SMS webhooks |
| 11 | [`settings.md`](settings.md) | 79 | 1 | `Settings/Index` hub (shop, owner-only, AI, couriers, pixels, gateways, platform-global settings) |
| 12 | [`admin.md`](admin.md) | 47 | 14 | Platform dashboard, sellers, claims, audit log, storefronts, View-As, Admin Call Center (8 pages) |
| 13 | [`auth-shared.md`](auth-shared.md) | 42 | 16 | Public pages, Auth/TOTP/Verify, Profile, Account Status, Seller Dashboard, Notifications, SidebarCounts, Push, Locale |

---

## 6. ভুলের তালিকা (Errors, Outdated Items & Gaps in Old `frontend-contract.md`)

পুরনো `docs/frontend-contract.md` (`8cd2113` commit থেকে script দিয়ে তোলা) আসল বর্তমান backend (`448051b`)-এর সঙ্গে মিলিয়ে নিচের ভুল ও বাদ পড়া অংশগুলো ধরা পড়েছে:

### ক) ১৪টি ভুল Route Mapping (Submit Table-এ URL একরকম, Route Name আরেকটা)
1. `Customers/Index` (L1890): `GET /customers/${c.id}` → পুরনো contract-এ ভুলভাবে `customers.upload` লেখা ছিল; আসল route **`customers.show`**.
2. `Customers/Show` (L1953): `GET /orders/${o.id}` → ভুলভাবে `orders.pos`; আসল route **`orders.show`**.
3. `Inventory/Products` (L4010): `POST /inventory/products/${product.id}` (`_method: PATCH`) → ভুলভাবে `inventory.products.import`; আসল route **`inventory.products.update`**.
4. `Orders/Index` (L5109–5110): `POST /orders/${o.id}/archive` ও `/unarchive` → ভুলভাবে `orders.superedit.save`; আসল route **`orders.archive`** ও **`orders.unarchive`**.
5. `Orders/PosIndex` (L5343): `GET /orders/${r.id}` → ভুলভাবে `orders.pos`; আসল route **`orders.show`**.
6. `Orders/Show` (L5633–5645): ৭টি endpoint (`/items`, `/approve`, `/sms`, `/block`, `/refund-advance`, `/archive`, `/unarchive`) ভুলভাবে **`orders.superedit.save`** লেখা ছিল; আসল route-গুলো যথাক্রমে `orders.items.add`, `orders.approve`, `orders.sms`, `orders.block`, `orders.refundAdvance`, `orders.archive`, `orders.unarchive`.
7. `Settings/Index` (L8454): `POST /settings/devices/${d.id}/${action}` → শুধু `settings.devices.approve` লেখা ছিল; আসলে ৩টি আলাদা route: **`settings.devices.approve`**, **`settings.devices.reject`**, **`settings.devices.revoke`**.

### খ) Prop Shape Extractor-এর ভুল (পুরনো Script-এর Artifact)
1. `Auth/Register`: `packs[]`-এর ভিতরে ভুয়া key `A: scalar` ঢুকেছিল।
2. `Orders/Show`: `fraud.verdict` আসলে `string`, কিন্তু পুরনো contract-এ `{ Consider: scalar }` লেখা ছিল।
3. `Reports/Order`, `Reports/Courier`, `Reports/Employee`: loop-এর ভিতরের item key-গুলো ভুলভাবে top-level server prop হিসেবে দেখানো হয়েছিল (আসলে `rows[]`-এর ভিতরে)।
4. `Platform/CallCenter/Pricing`: `settings`-এর key-গুলো `packages[]` এবং `packs[]`-এর ভিতরে মিশিয়ে ফেলা হয়েছিল।
5. `Dashboard`: `team.customers`-এর `none`, `repeat_rate`, `district_label` scalar হলেও array হিসেবে দেখানো হয়েছিল।
6. `Finance/Dashboard`: conditional `$props` mutation-এর কারণে `figures`, `bridge`, `dues`, `totalCash` ইত্যাদি server prop হওয়া সত্ত্বেও "JSX-only" লেখা ছিল।
7. `CallCenter/Orders`: `orders[]`-এর বহু আসল field বাদ পড়েছিল।

### গ) পুরনো Contract-এ যেগুলো সম্পূর্ণ বাদ ছিল (এখন পূরণ করা হয়েছে)
1. **Validation rules:** একটি route-এরও server-side validation rule ছিল না।
2. **89টি JSON / AJAX / Webhook endpoint:** `/storefront/integrations/*` (23টি), `/call-center/phone-config`, `/call-center/call/*`, `/call-center/incoming*`, `/call-center/recent`, `/call-center/session/*`, `/dashboard/earnings`, `/sidebar-counts`, `/push/*`, `/delivery/scan`, `/delivery/invoice/preview`, `/delivery/payments/propose`, `/marketing/growth/*` (7টি), `/settings/*/check|test`, `/api/external/v1/*`, `/api/webhooks/*`, `/api/pbx/*` — এগুলোর contract ছিল না।
3. **Query param default, Flash key, Side effects, DB Table & Enum:** সম্পূর্ণ অনুপস্থিত ছিল।
4. **৩টি Public Inertia Page:** `Landing`, `Pricing`, `PrivacyPolicy` পুরনো contract-এ ছিল না।
5. **Unrouted Controller Methods:** `PasswordSyncController` (২টি dead method) এবং 4টি named route (`api.pbx.authorize`, `api.pbx.events`, `api.pbx.incoming`, `privacy-policy`) যেগুলো `RouteRegistry::MAP`-এর বাইরে — চিহ্নিত করা হয়েছে।

### ঘ) `8cd2113`-এর পরের নতুন Backend পরিবর্তন (যেগুলো পুরনো Contract জানত না)
1. **`923e2a6`:** নতুন `LandingController` ও live `Landing` page।
2. **`0e5df77`:** WooCommerce connection health test `reports/orders/totals` (15s timeout) + human-friendly error messages।
3. **`22e217f`:** `GET /call-center/call/{id}/status`-এ নতুন `answered: bool` ও `answered_at: ?ISO8601`; incoming/recent phone matching-এ `+8801`/`8801`/`01` normalization।
4. **`448051b`:** POS split payment, আংশিক বকেয়া (`pos.orders.payments`), customer due lookup (`pos.customer`), invoice lookup (`pos.lookup`), এবং counter return/exchange (`pos.orders.return`) — **তৈরি আছে, contract `pos.md`-এ সম্পূর্ণ দেওয়া হয়েছে**।
