# Auth, Account, Dashboard & Shared Shell — Backend Contract

> **DO NOT TOUCH / DO NOT PROPOSE CHANGES:**
> - **Landing Page** (`GET /`, `LandingController@index` → `Landing.jsx`) is **live in production** (redesigned 2026-12-17, commit `923e2a6`) — keep exact.

- **Scope:** Public pages (`Landing`, `Pricing`, `PrivacyPolicy`), Authentication (login, register, registration OTP verify, email verify, password reset/confirm/update, TOTP setup & challenge, logout), User Profile, Account Status gate page, Seller Dashboard (`Dashboard.jsx` + `/dashboard/earnings` JSON), Notifications, Sidebar Counts, Web Push subscriptions, Locale switcher, and Deferred Module placeholder shell.
- **Total routes:** 41 in this module *(note: `api.webhooks.woocommerce` is documented in `storefront.md`; total routes across all 13 modules = 535 app routes + 4 Laravel internal routes = 539)*.
- **Inertia pages (16):** `Landing`, `Pricing`, `PrivacyPolicy`, `Auth/Login`, `Auth/Register`, `Auth/VerifyRegistration`, `Auth/VerifyEmail`, `Auth/ForgotPassword`, `Auth/ResetPassword`, `Auth/ConfirmPassword`, `Auth/TotpSetup`, `Auth/TotpChallenge`, `Profile/Edit`, `Account/Status`, `Dashboard`, `Module/Placeholder`.
- **JSON endpoints (6):** `dashboard.earnings`, `sidebar.counts`, `sidebar.counts.seen`, `push.publicKey`, `push.subscribe`, `push.unsubscribe`.

---

## 1. Public & Auth Routes

| Method | URI | Route Name | Registry | Middleware | Response |
|---|---|---|---|---|---|
| GET | `/` | `landing` | `public` | `web` | Tenant host → Storefront; else `LandingController@index` (`Landing`) |
| GET | `/pricing` | `pricing` | `public` | `web` | Inertia `Pricing` |
| GET | `/privacy-policy` | `privacy-policy` | *(public Closure)* | `web` | Inertia `PrivacyPolicy` |
| POST | `/locale/{locale}` | `locale.switch` | `public` | `web` | Redirect (`session()->put('locale', ...)` — `'en'` or `'bn'`) |
| ANY | `/login` | `login.redirect` | `public` | `web` | Redirect → `/admin/login` |
| GET | `/admin/login` | `login` | `public` | `guest` | Inertia `Auth/Login` |
| POST | `/admin/login` | `login.store` | `public` | `guest` | Redirect (`LoginRequest`: `email: required\|email`, `password: required\|string`) |
| GET | `/register` | `register` | `public` | `guest` | Inertia `Auth/Register` (query `pack: ?int`) |
| POST | `/register` | `register.store` | `public` | `guest`, `throttle:6,1` | Redirect |
| GET | `/register/verify` | `registration.verify` | `account · view` | `auth` | Inertia `Auth/VerifyRegistration` |
| POST | `/register/verify` | `registration.verify.store` | `account · edit` | `auth` | Redirect (`code: required\|string\|max:10`; flash `success`) |
| POST | `/register/verify/resend` | `registration.verify.resend` | `account · edit` | `auth` | Redirect (flash `success` \| `error`) |
| GET | `/forgot-password` | `password.request` | `public` | `guest` | Inertia `Auth/ForgotPassword` |
| POST | `/forgot-password` | `password.email` | `public` | `guest` | Redirect (`email: required\|email`; flash `status`) |
| GET | `/reset-password/{token}` | `password.reset` | `public` | `guest` | Inertia `Auth/ResetPassword` |
| POST | `/reset-password` | `password.store` | `public` | `guest` | Redirect (`token`, `email`, `password: confirmed\|Password::defaults()`; flash `status`) |
| GET | `/verify-email` | `verification.notice` | `account · view` | `auth` | Inertia `Auth/VerifyEmail` |
| GET | `/verify-email/{id}/{hash}` | `verification.verify` | `account · view` | `auth`, `signed`, `throttle:6,1` | Redirect (`EmailVerificationRequest`) |
| POST | `/email/verification-notification` | `verification.send` | `account · edit` | `auth`, `throttle:6,1` | Redirect (flash `status`) |
| GET | `/confirm-password` | `password.confirm` | `account · view` | `auth` | Inertia `Auth/ConfirmPassword` |
| POST | `/confirm-password` | `password.confirm.store` | `account · edit` | `auth` | Redirect (`session()->put('auth.password_confirmed_at')`) |
| PUT | `/password` | `password.update` | `account · edit` | `auth` | Redirect (`current_password`, `password: confirmed\|Password::defaults()`; logs out other devices) |
| POST | `/logout` | `logout` | `account · edit` | `auth` | Redirect |
| GET | `/totp/setup` | `totp.setup` | `account · view` | `auth` | Inertia `Auth/TotpSetup` (`session()->put('totp_setup_secret')`) |
| POST | `/totp/setup` | `totp.setup.confirm` | `account · edit` | `auth`, `throttle:6,1` | Redirect (`code: required\|string`; flash `success`) |
| GET | `/totp/challenge` | `totp.challenge` | `account · view` | `auth` | Inertia `Auth/TotpChallenge` |
| POST | `/totp/challenge` | `totp.challenge.verify` | `account · edit` | `auth`, `throttle:6,1` | Redirect (`code: required\|string`; sets `totp_passed_at`) |

### Registration Validation (`POST /register`, `register.store`)
- `name: required|string|max:255`, `shop_name: required|string|max:120`, `email: required|string|lowercase|email|max:255|unique:users`, `mobile: ($mobileRequired ? required : nullable)|string|max:20`, `password: required|confirmed|Password::defaults()`, `pack_id: required|integer|exists:point_packs,id (where is_active=true)`.
- **Side effects:** Creates `Business` + owner `User`, binds chosen `PointPack`, sends verification OTP/email if enabled.
- *(Correction vs old `frontend-contract.md`: `Auth/Register` `packs[]` items have `{id, name, price_bdt, credits, validity_type, features[]}` — old contract had a bogus `A: scalar` key.)*

---

## 2. Profile, Account Status, Dashboard & Shell Endpoints

| Method | URI | Route Name | Registry | Response | Validation / Notes |
|---|---|---|---|---|---|
| GET | `/profile` | `profile.edit` | `account · view` | Inertia `Profile/Edit` | `mustVerifyEmail: bool`, `status: ?string` |
| PATCH | `/profile` | `profile.update` | `account · edit` | Redirect | `ProfileUpdateRequest`: `name: required\|max:255`, `email: required\|lowercase\|email\|unique(ignore self)` |
| DELETE | `/profile` | `profile.destroy` | `account · delete` | Redirect | `password: required\|current_password` |
| GET | `/account/status` | `account.status` | `account · view` | Inertia `Account/Status` | Shown by `SellerApprovalGate` when business is `pending` or `rejected` |
| GET | `/dashboard` | `dashboard` | `shop · dashboard · view` | Inertia `Dashboard` (or `Platform/Dashboard` for platform admin outside view-as) | Query: `from`, `to`, `day`, `basis` (`created`\|`delivered`). *(Correction: `team.customers` keys `none`, `repeat_rate`, `district_label` are scalars, not arrays.)* |
| GET | `/dashboard/earnings` | `dashboard.earnings` | `shop · dashboard · view` | **JSON** | Returns earnings breakdown for dashboard chart/drawer |
| GET | `/sidebar-counts` | `sidebar.counts` | `account · view` | **JSON** | Live badge counts for sidebar menu items |
| POST | `/sidebar-counts/seen` | `sidebar.counts.seen` | `account · edit` | **JSON** | Marks sidebar badge counters seen |
| POST | `/notifications/read-all` | `notifications.readAll` | `account · edit` | Redirect | Marks all user notifications read |
| POST | `/notifications/{notification}/read` | `notifications.read` | `account · edit` | Redirect | Marks single notification read |
| GET | `/push/public-key` | `push.publicKey` | `account · view` | **JSON** | `{publicKey: ?string}` (VAPID public key) |
| POST | `/push/subscribe` | `push.subscribe` | `account · edit` | **JSON** | `endpoint: required\|url\|max:1000`, `keys.p256dh: required\|max:255`, `keys.auth: required\|max:255` |
| POST | `/push/unsubscribe` | `push.unsubscribe` | `account · edit` | **JSON** | `endpoint: required\|max:1000` |
| GET | `/module/{slug}` | `module` | `account · view` | Inertia `Module/Placeholder` | Whitelisted deferred module slugs |

---

## 3. Global Shared Inertia Props (`HandleInertiaRequests::share`)

Every Inertia page receives these shared props from `app/Http/Middleware/HandleInertiaRequests.php`:
- `auth`: `{user: ?{id, name, email, role, business_id, is_platform_admin, is_shop_owner, avatar}}`
- `nav`: Role- and pack-filtered sidebar menu array built from `RouteRegistry::menuFor($user)`
- `storeSetup`: `{needed: bool, complete: bool, ...}` (used by `StoreSetupGate`)
- `pointsBalance`: `?int` (current business token balance)
- `sfMenu`: Storefront menu visibility/state
- `viewAs`: `?{business_id, name}` (non-null when platform admin is viewing as a seller)
- `locale`: `'bn'` | `'en'`
- `translations`: `Record<string, string>` (loaded from `lang/{locale}.json`)
- `translations_version`: `string` (cache-busting hash)
- `notifications`: `{unread_count: int, items: Array<{id, title, body, url, read_at, created_at}>}`
- `sidebarCounts`: `Record<string, int>` (pending orders, unread messages, missed calls, etc.)
- `tokenGate`: `{blocked: bool, balance: int, low: bool, threshold: int}`
- `flash`: `{success: ?string, error: ?string, status: ?string, booking_done: ?object, fresh_api_key: ?string, slug_suggestions: ?string[]}`

---

## 4. Database Tables & Enums

- **`users`** (`role`, `business_id`, `is_platform_admin`, `is_shop_owner`, `totp_secret`, `totp_enabled_at`, `staff_active`), **`businesses`**, **`sessions`**, **`password_reset_tokens`**, **`registration_otps`**, **`notifications`**, **`push_subscriptions`**, **`trusted_devices`**.
