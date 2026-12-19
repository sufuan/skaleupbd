# Settings Module — Backend Contract

- **Scope:** Single-page hub `Settings/Index` (`?group=...`, default `'home'`) covering Business Profile, Features Menu, Merchant/Bank details, Order Sources, Order Toggles/Auto-Approve/Auto-Archive, Print & SMS Templates, Inventory/Finance/SMS Settings, Couriers & Courier Rules, Staff & Roles (`ownerOnly`), Device Approvals (`ownerOnly`), Seller Channel Connections (`ownerOnly`), Meta Pixel/CAPI, Payment Gateways (seller & platform), AI Reply/Rules/Knowledge/Training/Negotiation/Behavior/Proposals, Maintenance (cache clear, stock rederive, deletion logs restore), and Platform-global settings (TOTP, Channels, Point Packs, Pricing, Registration verification, AI Talker).
- **Total routes:** 79 (all `web`, `auth`, `verified`, `totp`).
- **Inertia pages (1):** `Settings/Index`.
- **JSON endpoints (6):** `settings.aiRules.test`, `settings.aiTalker.test`, `settings.aiTraining.test`, `settings.channels.check`, `settings.myChannels.check`, `settings.smsCheck`.
- **Controllers:** `SettingsController`, `CourierSettingsController`, `StaffRolesController`, `ChannelConnectionsController`, `PaymentGatewayController`, `MetaAdsController@pixelSave/@pixelTest`.

> **Correction vs old `frontend-contract.md`:** In `Settings/Index`, device actions `/settings/devices/{device}/{action}` resolve to 3 separate routes: `settings.devices.approve`, `settings.devices.reject`, and `settings.devices.revoke` (the old contract collapsed all three to `settings.devices.approve`).

---

## 1. Hub Page & Query Param

- **`GET /settings`** (`settings`, `shop · settings · view`) → Inertia `Settings/Index`.
- **Query param:** `group: string='home'` (switches active settings group/section).
- **Props:** `group`, `isPlatformAdmin: bool`, `business`, `merchant`, `sources[]`, `templates`, `orderSettings`, `inventorySettings`, `financeSettings`, `smsSettings`, `couriers[]`, `courierRules[]`, `staffData` (from `StaffRolesController::pageData()`), `devices` (`enabled`, `pending[]`, `approved[]`), `myChannels`, `pixels`, `paymentGateway`, `ai` (`reply`, `talker`, `negotiation`, `behavior`, `rules[]`, `knowledge[]`, `training`, `proposals[]`), `deletionLogs[]`, `platform` (only for platform admin: `totp`, `channels`, `packs[]`, `pricing`, `registration`, `paymentGateway`).

---

## 2. Shop-Scope Routes, Validation & Side Effects

### Business, Menu, Merchant, Sources, Templates & Advanced
- **`POST /settings/business`** (`settings.business`, `shop · settings · edit`): `name: required|max:120`, `mobile: nullable|max:30`, `address: nullable|max:300`, `invoice_slug: required|max:10`, `default_delivery_cost: required|numeric|min:0`, `default_delivery_cost_outside: nullable|numeric|min:0`, `owner_name|email|category|website|currency|timezone|language|facebook_page: nullable`. Flash: `success`.
- **`POST /settings/features-menu`** (`settings.featuresMenu`): `hidden: array`, `hidden.*: string|max:60`. Flash: `success`. Hides/shows optional sidebar items per business.
- **`POST /settings/merchant`** (`settings.merchant`): `trade_licence|bank_account_name|bank_branch: nullable|max:120`, `tin|account_number: nullable|max:60`. Flash: `success`.
- **`POST /settings/sources`** (`settings.sources`): `sources: required|array`, `sources.*.id: integer`, `label: required|max:60`, `is_visible: boolean`. Also `POST /settings/sources/add` (`label: max:60`), `PATCH /settings/sources/{source}` (`label`, `is_visible`), `DELETE /settings/sources/{source}`, `POST /settings/sources/reset`. Flash: `success` | `error`.
- **`POST /settings/templates`** (`settings.templates`): `reminder|advance: required|max:1000`, `invoice_template: in:a4,a5,thermal,t80,t58`, `slip_template|shipping_label_template: in:a4,a5,label,t80`, `purchase_voucher_template: nullable|in:a4,a5,t80`. Flash: `success`.
- **`POST /settings/advanced`** (`settings.advanced`): `invoice_show_sku: boolean`, `default_source: nullable|max:40`.
- **`POST /settings/cache-clear`**, **`POST /settings/maintenance/rederive-stock`**, **`POST /settings/deletion-logs/{log}/restore`**: Clears shop cache / rebuilds stock balances from ledger / restores soft-deleted record. Flash: `success` | `error`.

### Order, Inventory, Finance, SMS & Payment Gateway
- **`POST /settings/order-toggles`** (`settings.orderToggles`): 6 booleans (`show_email`, `show_alt_number`, `mandatory_source`, `mandatory_shipping_note`, `mandatory_advance_txn`, `cross_sale`).
- **`POST /settings/auto-approve`** (`settings.autoApprove`): `auto_approve_enabled: boolean`, `auto_approve_threshold: int 1..100`.
- **`POST /settings/order-archive`** (`settings.orderArchive`): `auto_archive_enabled: boolean`, `auto_archive_days: int 1..3650`.
- **`POST /settings/inventory`** (`settings.inventory`): `branch_stock_enabled|warehouse_cartons|stock_management_disabled: boolean`, `valuation: in:average_cost`.
- **`POST /settings/finance`** (`settings.finance`): `daily_closing: boolean`, `advance_account_id: nullable|integer`.
- **`POST /settings/marketing-sms`** (`settings.marketingSms`): `rate: numeric 0..100`, `cap_day: int 0..50`, `cap_week: int 0..200`, `add_balance: nullable|numeric 0..1000000`, `provider: in:amarsms,nishchit`, `mode: in:demo,live`, `sender_id: nullable|max:40`, `api_key|webhook_secret: nullable|max:255`.
- **`POST /settings/sms-check`** (`settings.smsCheck`, **JSON**): `key: nullable|max:255`. Tests SMS API key & returns balance JSON.
- **`POST /settings/sms-test`** (`settings.smsTest`): `phone: required|max:20`, `message: nullable|max:500`. Sends test SMS.
- **`POST /settings/payment-gateway`** (`settings.paymentGateway`): Seller bKash/Nagad/SSLCommerz gateway config. Flash: `success`.
- **`POST /settings/pixel/{provider}`** (`settings.pixel.save`): `id|test_event_code: nullable|max:120`, `token: nullable|string`, `clear_token: nullable|boolean`. **`POST /settings/pixel/{provider}/test`** (`settings.pixel.test`): Sends test CAPI event.

### Couriers & Rules (`CourierSettingsController`)
- **`POST /settings/courier-methods`** (`settings.courierMethods`): `name: required|max:120` (quick manual method).
- **`POST /settings/couriers`** (`settings.couriers.store`): `name: required|max:120`, `courier_type: required|in:<CourierMethod::TYPES>`, `charge_inside_dhaka|charge_outside_dhaka: nullable|numeric|min:0`, `default_shipping_note: nullable|max:500`, `credentials: nullable|array`, `sandbox: nullable|boolean`.
- **`PATCH /settings/couriers/{courier}`** (`settings.couriers.update`), **`DELETE /settings/couriers/{courier}`** (`destroy`), **`POST /settings/couriers/{courier}/{toggle|default|preferred|test|sync-stores}`**. Flash: `success` | `error`.
- **`POST /settings/courier-rules`** (`settings.courierRules.store`): `scope: required|in:product,category,district,area`, `product_id: nullable|integer`, `category|district|area: nullable|max:120`, `courier_method_id: required|integer`, `priority: nullable|int 1..99`. **`DELETE /settings/courier-rules/{rule}`**.

### Owner-Only Security & Channels (`ownerOnly` flag)
- **`POST /settings/staff-roles`**, **`PATCH /settings/staff-roles/{role}`**, **`DELETE /settings/staff-roles/{role}`**: `name: required|max:120|unique(scoped)`, `ticks: nullable|array`.
- **`POST /settings/staff`** (`settings.staff.store`): `name: required|max:120`, `email: required|email|unique:users`, `password: required|min:8`, `role_id: nullable|exists:roles(scoped)`, `monthly_salary: nullable|numeric|min:0`.
- **`PATCH /settings/staff/{user}`** (`settings.staff.update`): same + `staff_active: boolean`, `password: nullable|min:8`.
- **`POST /settings/devices/toggle`** (`enabled: boolean`), **`POST /settings/devices/{device}/{approve|reject|revoke}`**.
- **`POST /settings/my-channels`** (`settings.myChannels.store`): `channel: in:facebook,whatsapp`, `external_id: required|max:60`, `parent_external_id: nullable|max:60`, `display_name: nullable|max:120`, `phone_number: nullable|max:40`, `token: nullable|max:2000`.
- **`POST /settings/my-channels/check`** (**JSON**), **`POST /settings/my-channels/disconnect`** (`channel: in:facebook,whatsapp`).

### Shop AI Configuration
- **`POST /settings/ai-reply`**: `facebook|whatsapp|instagram|comment: in:off,draft,auto,full_auto`, `working_hours: nullable|max:200`.
- **`POST /settings/ai-negotiation`**: `max_discount: int 0..90`, `step: int 1..50`, `free_delivery_min: numeric|min:0`.
- **`POST /settings/ai-behavior`**: `angry_holding: boolean`, `honorific: in:auto,apu,bhaiya,none`, `daily_llm_cap: int 0..100000`, `debounce_seconds: int 0..60`.
- **`POST /settings/ai-rules`** / **`PATCH /{rule}`** / **`DELETE /{rule}`** / **`POST /test`** (**JSON**): `name`, `trigger_type: in:intent,keyword`, `match_text`, `action: in:answer,draft,hide,handover`, `reply_template`, `active: boolean`; test: `text: required|max:500`.
- **`POST /settings/ai-knowledge`** / **`PATCH /{entry}`** / **`DELETE /{entry}`**: `title: max:160`, `body: max:4000`.
- **`POST /settings/ai-training/profile`**: `delivery_inside|delivery_outside`, `cod_enabled`, `exchange_rule`, `return_rule`, `shop_address`, `tone`, `language: in:auto,bn,en`.
- **`POST /settings/ai-training/rules`** (`rule: max:300`) / **`DELETE /{index}`**, **`POST /teach`** (`question`, `answer`), **`POST /learn`**, **`POST /test`** (**JSON**, `text: max:500`), **`POST /suggestions/{index}/{approve|reject}`**, **`POST /settings/ai-proposals/{proposal}/{approve|reject}`**.
- **`POST /settings/ai-talker/test`** (**JSON**): `provider: in:gemini,claude`, `key: nullable|max:300`.

---

## 3. Platform-Global Settings (`platform · settings` — Platform Admin Only)

- **`POST /settings/totp`** (`settings.totp`): `enabled: required|boolean`. Enforces/relaxes 2FA TOTP globally.
- **`POST /settings/channels`** (`settings.channels`) & **`POST /settings/channels/check`** (**JSON**): Platform Meta App credentials (`app_id`, `app_secret`, FB/WA/IG tokens).
- **`POST /settings/ai-talker`** (`settings.aiTalker`): `enabled`, `normal_provider|complex_provider: in:gemini,claude`, `normal_model|complex_model`, `route_angry`, `route_long_bargain`, `gemini_key`, `claude_key`.
- **`POST /settings/packages`** / **`PATCH /{package}`** / **`DELETE /{package}`**: `name: max:80`, `price_bdt: numeric|min:0`, `credits: int 1..100000000`, `validity_type: in:monthly,yearly_wallet`, `active: boolean`, `features.*: in:<PointPack::FEATURE_CATALOG>`.
- **`POST /settings/pricing`** (`settings.pricing`): `points_per_order: int 1..100`, `onboarding_fee_bdt`, `onboarding_fee_enabled`, `low_balance_threshold`, `payment_instructions`, `enforcement_enabled`.
- **`POST /settings/registration`** (`settings.registration`): `verify_enabled: boolean`, `verify_channel: in:sms,email,both`.
- **`POST /settings/payment-gateway/platform`**: Platform bKash/Nagad gateway config.

---

## 4. Database Tables & Enums

- **`businesses`**, **`settings`** (key-value per business or platform), **`roles`**, **`users`**, **`trusted_devices`** (`status`: `pending`, `approved`, `rejected`, `revoked`), **`channel_connections`** (`channel`: `facebook`, `whatsapp`, `instagram`), **`delivery_methods`**, **`courier_rules`**, **`ai_rules`**, **`ai_knowledge_entries`**, **`ai_proposals`**, **`point_packs`** (`validity_type`: `monthly`, `yearly_wallet`), **`deletion_logs`**.

---

## 5. Platform-Dynamic Settings (2026-12-19 — AI Studio Settings round)

Platform admin only (RouteRegistry `platform · settings · edit` + controller `is_platform_admin` check; a view-as-seller admin keeps full power). One JSON row per section in `platform_settings`; defaults in `App\Services\PlatformDynamicSettings` are the current live copy, so a missing row changes nothing. Every field is `sometimes` — a form may post its whole section or only changed fields; lists replace whole, `landing.contact` merges key by key, unknown fields are dropped. Inertia posts get redirect-back + `success` flash; JSON callers get `{ok, section, settings}`.

- **`POST /admin/settings/branding`** (`platform.settings.branding`): `site_name, tagline, logo_url, favicon_url, announcement_enabled (bool), announcement_text, announcement_link, registration_open (bool), maintenance_mode (bool), maintenance_message`. URLs must be http(s), a `/path`, a `#anchor`, or empty.
- **`POST /admin/settings/landing`** (`platform.settings.landing`): `hero_badge, hero_title, hero_subtitle, hero_cta, hero_secondary_cta, features[] (max 50), how_it_works[] (max 50), faqs[] (max 100), footer_about, footer_copyright, contact{phone,whatsapp,email,address}, sync_pricing_from_packages (bool)`. Content lists are plain data exactly as sent (max 4 levels, strings max 5000). **Empty `features`/`how_it_works`/`faqs` = the frontend keeps its built-in content.**
- **`POST /admin/settings/sms-otp`** (`platform.settings.smsOtp`): `provider, sender_id, mode, api_key, otp_length (4..10), otp_expiry_minutes (1..120), max_otp_per_hour (1..100), admin_alert_phone`. `api_key` is encrypted at rest; blank/absent keeps the stored key; props only ever carry `api_key: ''`, `api_key_set`, `api_key_last4`, `api_key_masked`.
- **`POST /admin/settings/courier-platform`** (`platform.settings.courierPlatform`): `enabled_couriers[]` (strings, de-duplicated; default `PATHAO, STEADFAST, REDX, CARRYBEE, PAPERFLY, ECOURIER`), `sandbox_mode (bool), webhook_base_url, auto_sync_interval_minutes (1..1440)`.
- **`POST /admin/settings/call-center-pricing`** (`platform.settings.callCenterPricing`): `rate_per_minute_bdt, minimum_recharge_bdt, free_trial_minutes, included_agent_seats, packages[]` — stored exactly as sent; the real `CallPackage`/`CallMinutePack` tables behind `/admin/call-center` are NOT touched. `0` means "not set in this form".
- **`POST /admin/settings/ai-limits`** (`platform.settings.aiLimits`): `default_daily_shop_cap, max_shops_free_tier` (0 = no cap / not set), `allow_custom_seller_prompts (bool)`.

**Props:** `Settings/Index` gets `platformDynamic = {branding, landing, sms_otp, courier_platform, call_center_pricing, ai_limits}` (snake_case) for platform admins only, `null` for sellers. `Landing` gets public-safe `platformDynamic = {branding, landing}` only; the existing design ignores it until the frontend round reads it.

**Enforced vs stored:** only `maintenance_mode` (503 + message for guests/sellers/storefronts; platform admin, login/logout/password-reset/TOTP/verify-email, `/up` and all `/api/*` webhooks/external/PBX always pass) and `registration_open` (GET/POST `/register` 403 when closed, admin bypass, `/register/verify` untouched) are enforced, by `PlatformDynamicGate` middleware, which serves defaults if the table is missing. SMS/courier/call-pricing/AI sections are storage + props only in this round — the live engines keep their existing settings and tables.
