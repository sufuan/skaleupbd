# Scalenow BD — Remaining Work, Scan Summary & Production Go-Live

Last Updated: 2026-12-26 (`ui-redesign`)

## 1. Completed & Verified Modules (Production Ready)
- **Orders & POS** (`/orders/*`, `/pos`)
- **Delivery & Courier Management** (`/delivery/*` + RedX/Pathao/Steadfast/Carrybee/Paperfly)
- **Inventory & Purchase** (`/inventory/*`, `/purchase*`, `/suppliers`)
- **Messages & AI Inbox** (`/messages/*`, WhatsApp Direct, Messenger)
- **Storefront** (`/storefront/*` + public tenant storefronts)
- **Marketing & Ads** (`/marketing/*`, `/ads/*` + Meta/TikTok/Google help)
- **Customers** (`/customers`)
- **Finance & Reports** (`/finance/*`, `/reports/*` — forensic audit & consistent spacing done)
- **HRM & Points/Billing** (`/hrm/*`, `/billing` — manual TrxID purchase request -> Admin approval flow; unimplemented online payment gateway UI hidden from Seller panel)
- **Work Inbox & Task/Follow-up** (`/work-inbox/*`, `/tasks/*` — full 5-page module + Rule #29/#30)
- **Settings Studio (Seller & Admin)** (`/settings` — direct sidebar link, Quick Search `Ctrl+K`, URL sync, Security & Logs, Platform 2FA, zero-code `SIMULATION_MODE` lockdown)
- **Platform Admin Panel** (`/dashboard`, `/admin`, `/admin/sellers`, `/admin/claims`, `/admin/storefronts`, Platform Settings)

---

## 2. Remaining Active Modules (To Build / Finalize)

### A. Help & Support + Admin Ticket (`/support`, `/module/support`)
- Currently placeholder shell (`Help Center`, `Updates`).
- Scope:
  - Seller Help Center (guides, FAQs, system updates/changelog).
  - Seller-to-Admin Support Ticket creation, replies, status (`open`, `in_progress`, `resolved`, `closed`), and Admin Ticket Queue under Platform Admin.

### B. Call Center (`/call-center/*` & `/admin/call-center/*`)
- Deferred per owner priority; PBX bridge configs live in `deploy/pbx/` and `vps-package/`, and contract notes are preserved in `docs/pending/call-center-contract.md`.
- **Known minor issue to fix alongside Call Center:**
  - `resources/js/Components/PhoneHost.jsx` polls `GET /call-center/incoming/pending` and `GET /call-center/phone-config` even for sellers without Call Center enabled, logging `403` in browser console. Gate polling on `call_center` pack/permission.

---

## 3. Deferred / Paused Items (Keep for Later Stages)

### A. Central Payment Gateway & Seller Payout Settlement (Paused by Owner)
- **Current state:** `PaymentGatewayService` holds `payment.platform.*` (manual bKash/Nagad/Rocket numbers shown on Seller Billing manual requests) and `payment.{businessId}.*` (currently hidden from Seller UI). No automated online gateway or fallback settlement ledger is active yet.
- **Future Stage Blueprint:**
  1. Platform config (`central_enabled`, `central_commission_pct`, `central_min_payout_bdt`, `central_settlement_days`) + Seller `gateway_mode` (`own` | `central` | `auto`).
  2. `PaymentGatewayService::resolveForCheckout($businessId)` returning seller gateway if configured, else platform central gateway.
  3. Tag orders/payments with `gateway_owner` (`seller` | `platform`), `gateway_provider`, `gateway_trx_id`, `gateway_fee_bdt`, `net_seller_amount_bdt`, and verify IPN/webhooks per owner secret.
  4. Settlement ledger (`central_gateway_ledgers` + `seller_payout_requests`) tracking Pending -> Available balance, seller payout requests, and Admin approval + Finance posting.

### B. Order List Design (Note 17)
- Deferred per owner note for a later design pass.

### C. TikTok Business Verification
- Paused until TikTok Business Verification completes. Unfinished reference docs are preserved in `docs/pending/` (`TIKTOK_PROGRESS.md`, `TIKTOK_ARCHITECTURE.md`, `TIKTOK_META_NOTES.md`).

---

## 4. Production Go-Live Checklist
1. **Zero-Code Security Lockdown (`.env` on Production):**
   - `APP_ENV=production`
   - `APP_DEBUG=false`
   - `SIMULATION_MODE=false` (automatically disables purple Simulation Toolbar, blocks `/admin/sellers/{id}/view` with `403`, blocks Admin from seller-only shop URLs with `403`, and keeps Sellers blocked from `/admin/*` with `403`).
2. **Deploy & Verify:**
   - `composer install --no-dev --optimize-autoloader`
   - `npm ci && npm run build`
   - `php artisan migrate --force`
   - `php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache`
   - `php artisan app:preflight`
3. **Live Smoke Checks:**
   - Wildcard subdomain DNS + SSL (`*.scalenowbd.com`)
   - Live courier / SMS / Meta credentials tested once on production.

---

## 5. Pending Reference Folder (`docs/pending/`)
- `docs/pending/call-center-contract.md` — Call Center backend contract (unfinished module)
- `docs/pending/TIKTOK_PROGRESS.md` — TikTok integration progress (waiting verification)
- `docs/pending/TIKTOK_ARCHITECTURE.md` — TikTok integration architecture
- `docs/pending/TIKTOK_META_NOTES.md` — TikTok / Meta notes
