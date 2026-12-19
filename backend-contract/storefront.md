# Storefront & Website Integrations Module — Backend Contract

> **DO NOT TOUCH / DO NOT PROPOSE CHANGES:**
> - The **WooCommerce one-click connect flow** (`integrations.woo.auth-start`, `api.webhooks.woo-auth`, `integrations.woo.store/show/events/import-history/destroy`, `integrations.woo.status-map.*`, and `api.webhooks.woocommerce`) is **production live** (verified with `sitarafasion.com`, fixed in `0e5df77`). Keep its exact routes, payloads, and behavior untouched.

- **Scope:** Seller hosted Storefront (overview, 4-step wizard, drag-and-drop page builder, publish/unpublish/versions, branding, custom domains, store settings), Website Connect page, 23 `/storefront/integrations/*` JSON endpoints (API keys, outbound webhooks, WooCommerce, product mapping, connection health), Public Tenant Storefront (Blade/HTML), and External REST API (`/api/external/v1/*`).
- **Total routes:** 74 (57 authenticated shop routes + 11 public storefront/redirect routes + 6 public external API / Woo webhook routes).
- **Inertia pages (9):** `Storefront/Overview`, `Storefront/Setup`, `Storefront/Wizard`, `Storefront/Published`, `Storefront/Pages`, `Storefront/Editor`, `Storefront/Settings`, `Storefront/Connect`. *(Note: `Storefront/Setup` is the entry door; 4 legacy GET routes `/storefront/{subdomain|branding|builder|domains}` redirect to Settings/Pages.)*
- **JSON endpoints (32):** `storefront.state`, `storefront.availability`, `storefront.onboarding.save`, `storefront.logo`, `storefront.images`, `storefront.pages.draft`, 20 `/storefront/integrations/*` endpoints, 4 `/api/external/v1/*` endpoints, and 2 Woo webhook endpoints.
- **Controllers:** `StorefrontController`, `StorefrontPublicController`, `ExternalOrderController`, `Integrations\{ApiKeyController, ConnectionHealthController, ExternalProductController, ProductMappingController, WebhookSettingsController, WooAuthCallbackController, WooConnectController, WooStatusMapController, WooWebhookController}`.

---

## 1. Seller Storefront Routes & Permissions

| Method | URI | Route Name | Registry (`context · key · tick · flags`) | Response |
|---|---|---|---|---|
| GET | `/storefront` | `storefront.overview` | `shop · storefront · view` | Inertia `Storefront/Overview` |
| GET | `/storefront/setup` | `storefront.setup` | `shop · storefront · view` | Inertia `Storefront/Setup` |
| GET | `/storefront/wizard` | `storefront.wizard` | `shop · storefront · view` | Inertia `Storefront/Wizard` |
| POST | `/storefront/onboarding` | `storefront.onboarding.save` | `shop · storefront · edit` | JSON |
| POST | `/storefront/wizard/publish` | `storefront.wizard.publish` | `shop · storefront · edit` | Redirect |
| GET | `/storefront/published` | `storefront.published` | `shop · storefront · view` | Inertia `Storefront/Published` |
| GET | `/storefront/state` | `storefront.state` | `shop · storefront · view` | JSON |
| GET | `/storefront/availability` | `storefront.availability` | `shop · storefront · view` | JSON |
| POST | `/storefront/publish` | `storefront.publish` | `shop · storefront · edit` | Redirect |
| POST | `/storefront/unpublish` | `storefront.unpublish` | `shop · storefront · edit` | Redirect |
| POST | `/storefront/logo` | `storefront.logo` | `shop · storefront · edit` | JSON |
| POST | `/storefront/images` | `storefront.images` | `shop · storefront · edit` | JSON |
| POST | `/storefront/subdomain` | `storefront.subdomain.save` | `shop · storefront · edit` | Redirect |
| POST | `/storefront/branding` | `storefront.branding.save` | `shop · storefront · edit` | Redirect |
| POST | `/storefront/builder` | `storefront.builder.save` | `shop · storefront · edit` | Redirect |
| GET | `/storefront/pages` | `storefront.pages` | `shop · storefront · view` | Inertia `Storefront/Pages` |
| POST | `/storefront/pages` | `storefront.pages.create` | `shop · storefront · edit` | Redirect |
| GET | `/storefront/pages/{page}/edit` | `storefront.pages.edit` | `shop · storefront · view` | Inertia `Storefront/Editor` |
| GET | `/storefront/pages/{page}/preview` | `storefront.pages.preview` | `shop · storefront · view` | HTML preview |
| POST | `/storefront/pages/{page}/draft` | `storefront.pages.draft` | `shop · storefront · edit` | JSON |
| POST | `/storefront/pages/{page}/publish` | `storefront.pages.publish` | `shop · storefront · edit` | Redirect |
| POST | `/storefront/pages/{page}/duplicate` | `storefront.pages.duplicate` | `shop · storefront · edit` | Redirect |
| POST | `/storefront/pages/{page}/pause` | `storefront.pages.pause` | `shop · storefront · edit` | Redirect |
| POST | `/storefront/pages/{page}/resume` | `storefront.pages.resume` | `shop · storefront · edit` | Redirect |
| POST | `/storefront/pages/{page}/restore/{version}` | `storefront.pages.restore` | `shop · storefront · edit` | Redirect |
| DELETE | `/storefront/pages/{page}` | `storefront.pages.delete` | `shop · storefront · delete` | Redirect |
| GET | `/storefront/settings` | `storefront.settings` | `shop · storefront · view` | Inertia `Storefront/Settings` |
| POST | `/storefront/settings` | `storefront.settings.save` | `shop · storefront · edit` | Redirect |
| POST | `/storefront/domains` | `storefront.domains.request` | `shop · storefront · edit` | Redirect |
| POST | `/storefront/domains/{domain}/verify` | `storefront.domains.verify` | `shop · storefront · edit` | Redirect |
| POST | `/storefront/domains/{domain}/primary` | `storefront.domains.primary` | `shop · storefront · edit` | Redirect |
| DELETE | `/storefront/domains/{domain}` | `storefront.domains.remove` | `shop · storefront · delete` | Redirect |
| GET | `/storefront/connect` | `storefront.connect` | `shop · settings · view` | Inertia `Storefront/Connect` |
| POST | `/storefront/connect/key` | `storefront.connect.key` | `shop · settings · edit` | Redirect |
| POST | `/storefront/connect/webhook` | `storefront.connect.webhook` | `shop · settings · edit` | Redirect |
| POST | `/storefront/connect/test-order` | `storefront.connect.test` | `shop · settings · edit` | Redirect |
| GET | `/storefront/{subdomain\|branding\|builder\|domains}` | `storefront.*.page` | `shop · storefront · view` | Redirect (legacy aliases) |

---

## 2. Website Integrations JSON Endpoints (`/storefront/integrations/*`)

| Method | URI | Route Name | Registry | Validation / Query |
|---|---|---|---|---|
| GET | `/storefront/integrations/keys` | `integrations.api-keys.index` | `shop · storefront · view` | Lists active/revoked API keys |
| POST | `/storefront/integrations/keys` | `integrations.api-keys.store` | `shop · storefront · edit · ownerOnly` | `scopes: required\|array\|min:1`, `scopes.*: in:<VALID_SCOPES>` |
| DELETE | `/storefront/integrations/keys/{id}` | `integrations.api-keys.destroy` | `shop · storefront · delete · ownerOnly` | Revokes key |
| GET | `/storefront/integrations/webhook` | `integrations.webhook-settings.show` | `shop · storefront · view` | Returns outbound webhook config |
| PUT | `/storefront/integrations/webhook` | `integrations.webhook-settings.update` | `shop · storefront · edit · ownerOnly` | `url: required\|string\|max:500` |
| POST | `/storefront/integrations/webhook/test` | `integrations.webhook-settings.test` | `shop · storefront · edit` | Sends signed test payload |
| POST | `/storefront/integrations/webhook/secret` | `integrations.webhook-settings.secret` | `shop · storefront · edit · ownerOnly` | Rotates HMAC secret |
| POST | `/storefront/integrations/webhook/enable` | `integrations.webhook-settings.enable` | `shop · storefront · edit` | Enables delivery |
| POST | `/storefront/integrations/webhook/disable` | `integrations.webhook-settings.disable` | `shop · storefront · edit` | Disables delivery |
| GET | `/storefront/integrations/woo` | `integrations.woo.show` | `shop · storefront · view` | Woo connection status *(DO NOT TOUCH)* |
| POST | `/storefront/integrations/woo` | `integrations.woo.store` | `shop · storefront · edit · ownerOnly` | `site_url`, `consumer_key: min:10`, `consumer_secret: min:10` |
| POST | `/storefront/integrations/woo/auth-start` | `integrations.woo.auth-start` | `shop · storefront · edit · ownerOnly` | `site_url: required\|string\|max:500` *(DO NOT TOUCH)* |
| POST | `/storefront/integrations/woo/import-history` | `integrations.woo.import-history` | `shop · storefront · edit · ownerOnly` | `days: required\|integer\|in:0,1,7,30` |
| GET | `/storefront/integrations/woo/events` | `integrations.woo.events` | `shop · storefront · view` | Recent Woo webhook events |
| DELETE | `/storefront/integrations/woo` | `integrations.woo.destroy` | `shop · storefront · delete · ownerOnly` | Disconnects Woo store |
| GET | `/storefront/integrations/woo/status-map` | `integrations.woo.status-map.show` | `shop · settings · view` | Query `refresh: boolean` |
| PUT | `/storefront/integrations/woo/status-map` | `integrations.woo.status-map.update` | `shop · settings · edit` | `inboundMap.*: in:<OUR_STATUSES>`, `pushMap.*: max:64` |
| GET | `/storefront/integrations/products/unmatched` | `integrations.product-mapping.index` | `shop · storefront · view` | Query `page: int=1` |
| GET | `/storefront/integrations/products/local` | `integrations.product-mapping.search` | `shop · storefront · view` | Query `q: string=''` |
| POST | `/storefront/integrations/products/match` | `integrations.product-mapping.match` | `shop · storefront · edit` | `externalProductId: required\|integer`, `localProductId: nullable\|integer` |
| POST | `/storefront/integrations/products/auto-match` | `integrations.product-mapping.auto-match` | `shop · storefront · edit` | Auto-matches by SKU/name |
| GET | `/storefront/integrations/products/summary` | `integrations.product-mapping.summary` | `shop · storefront · view` | Matched vs unmatched counts |
| GET | `/storefront/integrations/connections/{connection}/health` | `integrations.connections.health` | `shop · storefront · view` | Live lightweight health test (`reports/orders/totals` for Woo, 15s timeout) |

---

## 3. Storefront Validation Rules, Flash Keys & Side Effects

- **`storefront.onboarding.save`** (JSON): `step: required|integer|min:0|max:3`, `payload: nullable|array`. Autosaves wizard draft progress.
- **`storefront.wizard.publish`**: `template: required|in:single,store,offer`, `name: required|string|max:60`, `logo: nullable|string|max:300`, `color: required|regex:/^#[0-9a-fA-F]{6}$/`, `slug: required|string|max:30`, `agree: required|boolean`. Flash: `error`, `slug_suggestions` (when slug taken). Creates subdomain, default page from template, publishes shop.
- **`storefront.logo`** (JSON): `logo: required|file|image|max:1024`. Returns `{url}`.
- **`storefront.images`** (JSON): `image: required|file|image|max:10240`. Returns `{url}`.
- **`storefront.pages.create`**: `name: required|string|min:2|max:60`, `template: required|in:single,store,offer`. Flash: `success` | `error`.
- **`storefront.pages.draft`** (JSON): `blocks: required|array`. Saves draft JSON for editor autosave.
- **`storefront.settings.save`**: Dispatches by `section` input (`brand`, `contact`, `tracking`, `delivery`):
  - `brand`: `display_name: min:2|max:40`, `theme_color: hex`, `logo: nullable|max:300`, `remove_logo: nullable|boolean`
  - `contact`: `phone|whatsapp: nullable|max:20`, `facebook: nullable|max:200`, `address|footer_text: nullable|max:300`, `return_policy: nullable|max:1000`
  - `tracking`: `pixel_id|ga4_id: nullable|max:40`, `capi_token: nullable|max:500`
  - `delivery`: `delivery_inside|delivery_outside: required|numeric|min:0|max:10000`
  - Flash: `success` | `error`.
- **`storefront.connect.key`**: Rotates legacy API key, flashes `fresh_api_key` (one-time reveal via `session()->pull('fresh_api_key')`).

---

## 4. Public Tenant Storefront & External REST API

### Public Tenant Storefront (Resolved by `ResolveStorefrontHost` middleware)
- `GET /` (tenant host → `StorefrontPublicController@home`), `GET /{sfPageSlug}` (`sf.page`), `GET /p/{product}` (`sf.product`), `GET /order-success/{invoice}` (`sf.success`; query `t=''`, `pe=''`), `GET /report` (`sf.report`), `POST /report` (`sf.report.store`, `throttle:5,1`, honeypot `website: max:0`).
- **`POST /order`** (`sf.order`): `customer_name: required|max:120`, `customer_phone: required|max:20`, `customer_address: required|min:10|max:500`, `district: required|max:60` (validated against `StorefrontService::districts()`), `product_id: required|integer`, `variant_id|page_id: nullable|integer`, `qty: nullable|integer|min:1|max:20`, `idem: nullable|max:80`, UTM/fbclid/CAPI event IDs. Errors ride in unencrypted cookie `sf_err`. Server re-prices item, checks stock, deducts 1 point, fires Meta CAPI if configured.

### External REST API & Woo Webhooks (CSRF Exempt)
- **`POST /api/external/v1/orders`** (`api.external.orders`, `throttle:external-api`): `customerName`, `customerNumber`, `products[]` (`quantity`, `price`), optional `externalRef`, `webStatus: in:processing,incomplete`. Creates order & deducts 1 point.
- **`GET /api/external/v1/orders/{externalRef}`** (`api.external.orders.show`): Returns order & courier status JSON.
- **`POST /api/external/v1/products`** (`api.external.products`, `api.key`): Upserts up to 100 external products (`externalId`, `variationId`, `sku`, `name`, `price`).
- **`POST /api/external/v1/stock/check`** (`api.external.stock.check`, `api.key`): Checks live stock for up to 100 items.
- **`POST /api/webhooks/woo-auth`** (`api.webhooks.woo-auth`): Signed WooCommerce one-click OAuth callback (`b`, `s`, `sig`).
- **`POST /api/webhooks/woocommerce/{connection}`** (`api.webhooks.woocommerce`): Signed WooCommerce order/product webhook receiver.

---

## 5. Database Tables & Enums

- **`storefronts`**: `business_id`, `slug`, `display_name`, `theme_color`, `logo`, `status` (`draft`, `published`, `suspended`), `delivery_inside`, `delivery_outside`, `pixel_id`, `ga4_id`, `capi_token`, `onboarding_step`, `onboarding_payload`.
- **`storefront_pages`**: `storefront_id`, `name`, `slug`, `template` (`single`, `store`, `offer`), `status` (`draft`, `published`, `paused`), `draft_blocks`, `published_blocks`, `is_home`.
- **`storefront_page_versions`**, **`storefront_domains`** (`status`: `pending`, `verified`, `active`, `failed`), **`storefront_reports`** (`status`: `open`, `resolved`).
- **`website_connections`** (`provider`: `woocommerce`, `custom`; `status`: `pending`, `active`, `failed`, `disconnected`), **`api_keys`**, **`webhook_endpoints`**, **`webhook_deliveries`**, **`external_products`**, **`woo_webhook_events`**.
