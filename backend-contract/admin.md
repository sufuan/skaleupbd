# Platform Admin Module — Backend Contract

- **Scope:** Platform Super-Admin console: Platform Dashboard, Sellers management (approve/reject/update/subscribe/refund/manual payment/points/view-as), Point Claim approvals, Platform Audit Log, Storefronts moderation & custom-domain activation, and Admin Call Center (8 pages: Overview, Approvals, Sellers, Number Stock, Packages & Pricing, Usage Reports, Contact Leads, Activity Log).
- **Total routes:** 47 (all `web`, `auth`, `verified`, `totp`, `platform` context in `RouteRegistry` — denied `403` for non-platform users).
- **Inertia pages (14):** `Platform/Dashboard`, `Platform/Sellers`, `Platform/SellerDetail`, `Platform/Claims`, `Platform/AuditLog`, `Platform/Storefronts`, `Platform/CallCenter/{Overview, Approvals, Sellers, Numbers, Pricing, Usage, Leads, Audit}`.
- **Controllers:** `PlatformController`, `ViewAsController`, `PlatformStorefrontController`, `CallCenterAdminController`.

---

## 1. Platform Core Routes (22 routes)

| Method | URI | Route Name | Response | Validation / Side Effects |
|---|---|---|---|---|
| GET | `/admin` | `platform.dashboard` | Inertia `Platform/Dashboard` | Platform KPIs, pending sellers/claims, revenue summary |
| GET | `/admin/sellers` | `platform.sellers` | Inertia `Platform/Sellers` | Query `q: string=''`. Lists all businesses with status/points/pack |
| GET | `/admin/sellers/{business}` | `platform.seller` | Inertia `Platform/SellerDetail` | Seller profile, orders/points/payments history, packs |
| PATCH | `/admin/sellers/{business}` | `platform.seller.update` | Redirect (`success`) | `name: required\|max:120`, `owner_name\|email: nullable\|max:120`, `phone: nullable\|max:30`, `address: nullable\|max:400` |
| POST | `/admin/sellers/{business}/approve` | `platform.seller.approve` | Redirect (`success`\|`error`) | Marks business `approved`, unlocks seller dashboard |
| POST | `/admin/sellers/{business}/reject` | `platform.seller.reject` | Redirect (`success`\|`error`) | `status_note: required\|max:500`. Marks business `rejected` |
| POST | `/admin/sellers/{business}/subscribe` | `platform.seller.subscribe` | Redirect (`success`\|`error`) | `package_id: required\|exists:point_packs,id`, `amount: nullable\|numeric\|min:0`, `method: required\|max:40`, `note: nullable\|max:200`. Assigns pack & credits points |
| POST | `/admin/sellers/{business}/refund-first-purchase` | `platform.seller.refund` | Redirect (`success`\|`error`) | Reverses onboarding/first-purchase charge |
| POST | `/admin/sellers/{business}/payments` | `platform.seller.payment` | Redirect (`success`) | `amount: required\|numeric\|min:1`, `method: required\|max:40`, `note: nullable\|max:200`. Records manual payment |
| POST | `/admin/sellers/{business}/points` | `platform.seller.points` | Redirect (`success`\|`error`) | `amount: required\|integer\|min:1`, `note: required\|max:200`. Credits bonus/manual points & logs `token_transactions` |
| POST | `/admin/sellers/{business}/view` | `platform.viewAs.enter` | Redirect (`success`) | Sets `view_as_business_id` in session; redirects into seller `/dashboard` |
| POST | `/admin/view-as/exit` | `platform.viewAs.exit` | Redirect (`success`) | Clears `view_as_business_id`; returns to `/admin` |
| GET | `/admin/packages` | `platform.packages` | Redirect | Redirects to `/settings?group=packages` |
| GET | `/admin/claims` | `platform.claims` | Inertia `Platform/Claims` | Pending/approved/rejected seller point top-up claims |
| POST | `/admin/claims/{claim}/approve` | `platform.claims.approve` | Redirect (`success`\|`error`) | Approves claim idempotently & credits points to seller |
| POST | `/admin/claims/{claim}/reject` | `platform.claims.reject` | Redirect (`success`\|`error`) | `admin_note: required\|max:300`. Rejects claim with reason |
| GET | `/admin/audit-log` | `platform.auditLog` | Inertia `Platform/AuditLog` | Query `page: int=1`. Paginated platform admin audit log |
| GET | `/admin/storefronts` | `platform.storefronts` | Inertia `Platform/Storefronts` | Lists all seller storefronts, pending custom domains & abuse reports |
| POST | `/admin/storefronts/{storefront}/takedown` | `platform.storefronts.takedown` | Redirect (`success`) | `note: nullable\|max:500`. Suspends storefront immediately |
| POST | `/admin/storefronts/{storefront}/restore` | `platform.storefronts.restore` | Redirect (`success`) | Restores suspended storefront |
| POST | `/admin/storefronts/{storefront}/domain-added` | `platform.storefronts.domainAdded` | Redirect (`success`\|`error`) | Marks verified custom domain active on cPanel/host |
| POST | `/admin/storefronts/reports/{report}/resolve` | `platform.storefronts.reports.resolve` | Redirect (`success`) | `status: required\|in:resolved,dismissed`, `note: nullable\|max:500` |

---

## 2. Admin Call Center Routes (`CallCenterAdminController` — 25 routes)

| Method | URI | Route Name | Response / Validation |
|---|---|---|---|
| GET | `/admin/call-center` | `platform.callCenter.overview` | Inertia `Platform/CallCenter/Overview` |
| GET | `/admin/call-center/approvals` | `platform.callCenter.approvals` | Inertia `Platform/CallCenter/Approvals` |
| POST | `/admin/call-center/approvals/{payment}/approve` | `platform.callCenter.approve` | `extension: nullable\|regex:/^\d{3,6}$/`, `bonus_minutes: nullable\|int 0..100000`. Idempotent approval via `CallPaymentService::approvePayment()` |
| POST | `/admin/call-center/approvals/{payment}/reject` | `platform.callCenter.reject` | `reason: required\|max:300`. Releases requested number back to `available` |
| GET | `/admin/call-center/sellers` | `platform.callCenter.sellers` | Inertia `Platform/CallCenter/Sellers` |
| POST | `/admin/call-center/sellers/{business}/adjust-minutes` | `platform.callCenter.adjustMinutes` | `minutes: required\|integer\|not_in:0`, `reason: required\|max:300` |
| POST | `/admin/call-center/sellers/{business}/fee-due` | `platform.callCenter.feeDue` | Marks seller monthly fee due (blocks outbound calls) |
| POST | `/admin/call-center/sellers/{business}/fee-paid` | `platform.callCenter.feePaid` | Clears fee-due block |
| POST | `/admin/call-center/sellers/{business}/suspend` | `platform.callCenter.suspend` | Suspends seller call center |
| POST | `/admin/call-center/sellers/{business}/activate` | `platform.callCenter.activate` | Re-activates suspended call center |
| POST | `/admin/call-center/sellers/{business}/release-number` | `platform.callCenter.releaseNumber` | Unassigns dedicated number back to stock |
| POST | `/admin/call-center/sellers/{business}/change-package` | `platform.callCenter.changePackage` | `package_id: required\|exists:call_packages,id` |
| GET | `/admin/call-center/number-stock` | `platform.callCenter.numbers` | Inertia `Platform/CallCenter/Numbers` |
| POST/PUT/DELETE | `/admin/call-center/number-stock[/{number}]` | `platform.callCenter.numbers.{store\|update\|destroy}` | Manages DID inventory (`phone`, `sip_extension`, `monthly_fee`, `install_fee`, `status`) |
| GET | `/admin/call-center/packages-pricing` | `platform.callCenter.pricing` | Inertia `Platform/CallCenter/Pricing` *(Note: old contract mixed `settings` keys into `packages[]`/`packs[]`; real props keep `settings`, `packages[]`, and `packs[]` separate)* |
| PUT | `/admin/call-center/packages-pricing/settings` | `platform.callCenter.settings.update` | `numFee\|install: numeric\|min:0`, `rate: numeric\|gt:0`, `vat: 0..100`, `minRech: int>=0`, `bkash\|nagad: nullable\|max:20`, `shared: regex:/^096\d{8}$/`, `late: int 0..1440` |
| PUT | `/admin/call-center/packages-pricing/packages/{package}` | `platform.callCenter.packages.update` | `price: nullable\|numeric\|min:0`, `staffLimit: int>=1`, `isActive: boolean` |
| PUT | `/admin/call-center/packages-pricing/packs/{pack}` | `platform.callCenter.packs.update` | `amount: numeric>=1`, `isFeatured: boolean`, `isActive: boolean` |
| GET | `/admin/call-center/usage-reports` | `platform.callCenter.usage` | Inertia `Platform/CallCenter/Usage`. Query `range: int=7` |
| GET | `/admin/call-center/contact-leads` | `platform.callCenter.leads` | Inertia `Platform/CallCenter/Leads` |
| POST | `/admin/call-center/contact-leads/{lead}/status` | `platform.callCenter.leads.status` | `status: required\|in:new,contacted,closed` |
| PUT | `/admin/call-center/contact-leads/{lead}/note` | `platform.callCenter.leads.note` | `note: nullable\|max:1000` |
| GET | `/admin/call-center/activity-log` | `platform.callCenter.audit` | Inertia `Platform/CallCenter/Audit` |

---

## 3. Database Tables & Enums

- **`businesses`** (`approval_status`: `pending`, `approved`, `rejected`), **`platform_audit_logs`**, **`payment_claims`**, **`point_packs`**, **`token_transactions`**, **`storefronts`**, **`storefront_domains`**, **`storefront_reports`** (`status`: `open`, `resolved`, `dismissed`), **`call_accounts`**, **`call_numbers`**, **`call_payments`**, **`call_packages`**, **`call_minute_packs`**, **`call_contact_leads`** (`status`: `new`, `contacted`, `closed`), **`call_admin_audits`**.
