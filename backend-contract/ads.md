# Ads Module — Backend Contract

- **Scope:** Meta Ads account connection & insight sync, manual ad spend recording (Meta / TikTok / Google / Other), ad-to-order profitability (ROAS / net profit after ad spend), and TikTok / Google Ads platform connection shells.
- **Total routes:** 16 (all `web`, `auth`, `verified`, `totp`, `shop · ads`). *(Note: Meta Pixel & CAPI settings routes `settings.pixel.save` and `settings.pixel.test` live under `/settings/pixel` and are documented in `settings.md`.)*
- **Inertia pages (5):** `Ads/Dashboard`, `Ads/Meta`, `Ads/RecordSpend`, `Ads/Profit`, `Ads/Platform` *(rendered via Closure for `/ads/tiktok` and `/ads/google`)*.
- **Controller:** `MetaAdsController` (`app/Http/Controllers/MetaAdsController.php`).

---

## 1. Routes & Permissions

| Method | URI | Route Name | Registry (`context · key · tick`) | Response | Controller |
|---|---|---|---|---|---|
| GET | `/ads` | `ads.index` | `shop · ads · view` | Inertia `Ads/Dashboard` | `MetaAdsController@index` |
| GET | `/ads/meta` | `ads.meta` | `shop · ads · view` | Inertia `Ads/Meta` | `MetaAdsController@meta` |
| GET | `/ads/record-spend` | `ads.record` | `shop · ads · view` | Inertia `Ads/RecordSpend` | `MetaAdsController@record` |
| GET | `/ads/ad-profit` | `ads.profit` | `shop · ads · view` | Inertia `Ads/Profit` | `MetaAdsController@profit` |
| GET | `/ads/tiktok` | `ads.tiktok` | `shop · ads · view` | Inertia `Ads/Platform` | Closure → `MetaAdsController@platform('tiktok')` |
| GET | `/ads/google` | `ads.google` | `shop · ads · view` | Inertia `Ads/Platform` | Closure → `MetaAdsController@platform('google')` |
| POST | `/ads/connect` | `ads.connect` | `shop · ads · edit` | Redirect | `MetaAdsController@connect` |
| POST | `/ads/disconnect` | `ads.disconnect` | `shop · ads · edit` | Redirect | `MetaAdsController@disconnect` |
| POST | `/ads/sync` | `ads.sync` | `shop · ads · edit` | Redirect | `MetaAdsController@sync` |
| POST | `/ads/sync-all` | `ads.syncAll` | `shop · ads · edit` | Redirect | `MetaAdsController@sync` |
| POST | `/ads/options` | `ads.options` | `shop · ads · edit` | Redirect | `MetaAdsController@options` |
| POST | `/ads/test-connection` | `ads.testConnection` | `shop · ads · edit` | Redirect | `MetaAdsController@testConnection` |
| POST | `/ads/spend` | `ads.spend.store` | `shop · ads · edit` | Redirect | `MetaAdsController@storeSpend` |
| DELETE | `/ads/spend/{id}` | `ads.spend.destroy` | `shop · ads · delete` | Redirect | `MetaAdsController@destroySpend` |
| POST | `/ads/platform/{platform}/connect` | `ads.platform.connect` | `shop · ads · edit` | Redirect | `MetaAdsController@platformConnect` |
| POST | `/ads/platform/{platform}/disconnect` | `ads.platform.disconnect` | `shop · ads · edit` | Redirect | `MetaAdsController@platformDisconnect` |

---

## 2. Inertia Pages, Query Params & Props

- **Common Query Param:** `days: int` (default `30`; supported presets e.g. `7`, `14`, `30`, `90`).
- **`Ads/Dashboard`**: `ads` (`days`, `total_spend_bdt`, `total_spend_usd`, `orders_count`, `revenue`, `roas`, `cpa`, `by_platform[]`, `daily[]`, `connected_platforms[]`).
- **`Ads/Meta`**: `ads`, `connection: ?{ad_account_id, name, usd_rate, active, billed_to, last_synced_at, status}`, `campaigns[]` (`id`, `name`, `spend_usd`, `spend_bdt`, `impressions`, `clicks`, `ctr`, `cpc`, `orders`, `roas`).
- **`Ads/RecordSpend`**: `entries[]` (`id`, `platform`, `amount`, `txn_date`, `campaign: ?string`, `note: ?string`, `account_id: ?int`), `accounts[]` (finance accounts), `platforms` (`['Meta', 'TikTok', 'Google', 'Other']`).
- **`Ads/Profit`**: `days`, `summary` (`revenue`, `cogs`, `delivery`, `ad_spend`, `net_profit`, `roas`, `profit_per_order`), `daily[]`, `by_campaign[]`.
- **`Ads/Platform`**: `platform` (`'tiktok'` | `'google'`), `connection: ?{advertiser_id, name, connected_at}`, `entries[]`.

---

## 3. Validation Rules, Flash Keys & Side Effects

- **`POST /ads/connect`** (`ads.connect`): `ad_account_id: required|string`, `token: required|string`. Flash: `success` | `error`. Encrypts & saves Meta Ads token, validates against Graph API, triggers initial sync.
- **`POST /ads/disconnect`** (`ads.disconnect`): Flash: `success`. Clears Meta Ads credentials and disables auto-sync.
- **`POST /ads/sync` / `/ads/sync-all`** (`ads.sync`, `ads.syncAll`): Flash: `success` | `error`. Pulls latest campaign spend insights from Meta Graph API into `meta_ad_insights`.
- **`POST /ads/options`** (`ads.options`): `usd_rate: nullable|numeric|min:1|max:1000`, `active: nullable|boolean`, `billed_to: nullable|string|max:120`. Flash: `success`. Updates USD→BDT conversion rate and billing metadata.
- **`POST /ads/test-connection`** (`ads.testConnection`): Flash: `success` | `error`. Pings Meta Marketing API with stored token.
- **`POST /ads/spend`** (`ads.spend.store`): `platform: required|in:Meta,TikTok,Google,Other`, `amount: required|numeric|min:0.01`, `txn_date: nullable|date`, `campaign: nullable|string|max:160`, `note: nullable|string|max:300`, `account_id: nullable|integer`. Flash: `success` | `error`. Records manual ad spend and optionally posts expense to `FinanceService` account.
- **`DELETE /ads/spend/{id}`** (`ads.spend.destroy`): Flash: `success` | `error`. Deletes manual ad spend entry & voids linked finance transaction.
- **`POST /ads/platform/{platform}/connect`** (`ads.platform.connect`): `advertiser_id: required|string|max:120`, `token: required|string`, `name: nullable|string|max:120`. Flash: `success`. Stores encrypted TikTok/Google Ads connection.
- **`POST /ads/platform/{platform}/disconnect`** (`ads.platform.disconnect`): Flash: `success`. Removes platform connection.

---

## 4. Database Tables & Enums

- **`meta_ad_accounts`** / **`ad_platform_connections`**: `business_id`, `platform` (`meta`, `tiktok`, `google`), `ad_account_id`/`advertiser_id`, `token` (encrypted), `usd_rate`, `active`, `last_synced_at`.
- **`meta_ad_insights`**: daily campaign spend/impressions/clicks synced from Meta.
- **`ad_spends`**: manual spend entries (`platform`: `Meta`, `TikTok`, `Google`, `Other`, `amount`, `txn_date`, `campaign`, `finance_transaction_id`).
