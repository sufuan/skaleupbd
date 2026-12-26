# Call Center (Seller Side) Module — Backend Contract

> **DO NOT TOUCH / DO NOT PROPOSE CHANGES:**
> - Floating Dial Pad / `PhoneHost.jsx` / `resources/js/phone.js` / JsSIP WebRTC client / SIP bridge (`deploy/pbx/`) and `/api/pbx/*` machine endpoints are **production live** — keep their exact wire contracts untouched.
> - Admin Call Center pages (`Platform/CallCenter/*`, 8 pages) are documented in `admin.md`.

- **Scope:** Seller Call Center 5-step setup wizard & settings, owner dashboard, order call queue + auto-call rules, missed callbacks, call history + reviews, staff/owner call report, session/call lifecycle endpoints, and PBX machine webhooks.
- **Total routes:** 44 (41 authenticated shop routes + 3 `/api/pbx/*` machine routes).
- **Inertia pages (7):** `CallCenter/Setup`, `CallCenter/Dashboard`, `CallCenter/Orders`, `CallCenter/Missed`, `CallCenter/History`, `CallCenter/Report`, `CallCenter/Inactive` *(rendered by `CallCenterSetupGate` middleware for staff when owner setup is incomplete)*.
- **JSON endpoints (13):** `callcenter.phoneConfig`, `callcenter.call.start`, `callcenter.call.status`, `callcenter.call.hangup`, `callcenter.incoming`, `callcenter.incoming.pending`, `callcenter.recent`, `callcenter.session.start`, `callcenter.session.answered`, `callcenter.session.hangup`, plus 3 `/api/pbx/*` routes.
- **Controllers:** `CallCenterController` (`app/Http/Controllers/CallCenterController.php`), `PbxApiController` (`app/Http/Controllers/PbxApiController.php`).
- **Gate middleware:** `CallCenterSetupGate` (`callcenter.gate`) enforces 5-condition setup completion (approved package, shared or assigned number, ≥1 staff, `ever_had_minutes = true`, `tested = true`). Incomplete setup redirects owners to `/call-center/setup` and renders `CallCenter/Inactive` for staff.

---

## 1. Routes & Permissions

### Seller Pages & Redirects
| Method | URI | Route Name | Registry (`context · key · tick`) | Extra MW | Response |
|---|---|---|---|---|---|
| GET | `/call-center/setup` | `callcenter.setup` | `shop · callcenter · view` | `callcenter.gate` | Inertia `CallCenter/Setup` |
| GET | `/call-center/dashboard` | `callcenter.dashboard` | `shop · callcenter · view` | `callcenter.gate` | Inertia `CallCenter/Dashboard` |
| GET | `/call-center/orders` | `callcenter.orders` | `shop · callcenter · view` | `callcenter.gate` | Inertia `CallCenter/Orders` |
| GET | `/call-center/missed` | `callcenter.missed` | `shop · callcenter · view` | `callcenter.gate` | Inertia `CallCenter/Missed` |
| GET | `/call-center/history` | `callcenter.history` | `shop · callcenter · view` | `callcenter.gate` | Inertia `CallCenter/History` |
| GET | `/call-center/report` | `callcenter.report` | `shop · callcenter · view` | `callcenter.gate` | Inertia `CallCenter/Report` |
| GET | `/call-center/auto` | `callcenter.auto` | `shop · callcenter · view` | `callcenter.gate` | Redirect → `/call-center/orders?tab=auto` |
| GET | `/call-center/ai-review` | `callcenter.aiReview` | `shop · callcenter · view` | `callcenter.gate` | Redirect → `/call-center/history` |
| GET | `/call-center/team` | `callcenter.team` | `shop · callcenter · view` | `callcenter.gate` | Redirect → `/call-center/setup` |

### Seller Mutations (Form/Inertia Redirects)
| Method | URI | Route Name | Registry | Extra MW | Controller Method |
|---|---|---|---|---|---|
| POST | `/call-center/setup` | `callcenter.setup.save` | `shop · callcenter · edit` | `callcenter.gate` | `saveSetup` |
| POST | `/call-center/payments` | `callcenter.payments.submit` | `shop · callcenter · edit` | `callcenter.gate`, `throttle:15,1` | `submitPayment` |
| POST | `/call-center/package-contact` | `callcenter.package.contact` | `shop · callcenter · edit` | `callcenter.gate`, `throttle:10,1` | `contactPackage` |
| POST | `/call-center/number/shared` | `callcenter.number.shared` | `shop · callcenter · edit` | `callcenter.gate` | `useSharedNumber` |
| POST | `/call-center/request-number` | `callcenter.requestNumber` | `shop · callcenter · edit` | `callcenter.gate` | `requestNumber` |
| POST | `/call-center/staff` | `callcenter.staff.store` | `shop · callcenter · edit` | `callcenter.gate` | `addStaff` |
| DELETE | `/call-center/staff/{staff}` | `callcenter.staff.destroy` | `shop · callcenter · delete` | `callcenter.gate` | `removeStaff` |
| POST | `/call-center/settings/late-minutes` | `callcenter.settings.late` | `shop · callcenter · edit` | `callcenter.gate` | `saveLateMinutes` |
| POST | `/call-center/test-call` | `callcenter.testCall` | `shop · callcenter · edit` | `callcenter.gate`, `throttle:10,1` | `testCall` |
| POST | `/call-center/auto/settings` | `callcenter.auto.settings` | `shop · callcenter · edit` | `callcenter.gate` | `saveAutoSettings` |
| POST | `/call-center/auto/run` | `callcenter.auto.run` | `shop · callcenter · edit` | `callcenter.gate`, `throttle:20,1` | `runAutoBatch` |
| POST | `/call-center/orders/{order}/result` | `callcenter.orders.result` | `shop · callcenter · edit` | `callcenter.gate` | `saveOrderResult` |
| POST | `/call-center/missed/{callback}/result` | `callcenter.missed.result` | `shop · callcenter · edit` | `callcenter.gate` | `saveMissedResult` |
| POST | `/call-center/reviews` | `callcenter.reviews.store` | `shop · callcenter · edit` | `callcenter.gate` | `saveReview` |
| POST | `/call-center/buy-minutes` | `callcenter.buyMinutes` | `shop · callcenter · edit` | — | `buyMinutes` (legacy) |
| POST | `/call-center/buy-minutes/{claim}/submit` | `callcenter.buyMinutes.submit` | `shop · callcenter · edit` | — | `submitMinutesPayment` (legacy) |
| POST | `/call-center/connect` | `callcenter.connect` | `shop · callcenter · edit` | — | `connect` (legacy) |
| POST | `/call-center/rules` | `callcenter.rules` | `shop · callcenter · edit` | — | `saveRules` (legacy) |
| POST | `/call-center/log` | `callcenter.log` | `shop · callcenter · edit` | — | `log` (legacy) |
| POST | `/call-center/auto/toggle` | `callcenter.auto.toggle` | `shop · callcenter · edit` | — | `autoToggle` (legacy) |
| POST | `/call-center/auto/start` | `callcenter.auto.start` | `shop · callcenter · edit` | — | `autoStart` (legacy) |

### JSON / Media / Telephony Endpoints (DO NOT ALTER WIRE SHAPE)
| Method | URI | Route Name | Registry | Extra MW | Controller Method |
|---|---|---|---|---|---|
| GET | `/call-center/phone-config` | `callcenter.phoneConfig` | `shop · callcenter · view` | — | `phoneConfig` |
| POST | `/call-center/call/start` | `callcenter.call.start` | `shop · callcenter · edit` | — | `startCall` |
| GET | `/call-center/call/{id}/status` | `callcenter.call.status` | `shop · callcenter · view` | — | `callStatus` |
| POST | `/call-center/call/{id}/hangup` | `callcenter.call.hangup` | `shop · callcenter · edit` | — | `hangup` |
| GET | `/call-center/call/{id}/recording` | `callcenter.recording` | `shop · callcenter · view` | — | `recording` (audio stream) |
| GET | `/call-center/incoming` | `callcenter.incoming` | `shop · callcenter · view` | — | `incomingLookup` |
| GET | `/call-center/incoming/pending` | `callcenter.incoming.pending` | `shop · callcenter · view` | — | `pendingIncoming` |
| GET | `/call-center/recent` | `callcenter.recent` | `shop · callcenter · view` | — | `recentCalls` |
| POST | `/call-center/session/start` | `callcenter.session.start` | `shop · callcenter · edit` | `callcenter.gate`, `throttle:30,1` | `startSessionCall` |
| POST | `/call-center/session/{id}/answered` | `callcenter.session.answered` | `shop · callcenter · edit` | `callcenter.gate` | `markSessionAnswered` |
| POST | `/call-center/session/{id}/hangup` | `callcenter.session.hangup` | `shop · callcenter · edit` | `callcenter.gate` | `endSessionCall` |
| POST | `/api/pbx/authorize` | `api.pbx.authorize` | *(not in RouteRegistry; CSRF exempt)* | `pbx.secret`, `throttle:300,1` | `PbxApiController@authorize` |
| POST | `/api/pbx/events` | `api.pbx.events` | *(not in RouteRegistry; CSRF exempt)* | `pbx.secret`, `throttle:300,1` | `PbxApiController@events` |
| POST | `/api/pbx/incoming` | `api.pbx.incoming` | *(not in RouteRegistry; CSRF exempt)* | `pbx.secret`, `throttle:300,1` | `PbxApiController@incoming` |

---

## 2. Inertia Pages, Query Params & Props

- **`CallCenter/Setup`**: `state` (5-step wizard state, `complete: bool`, `steps`, `blockReason: ?string`, `balance`, `feeDue`, `lowBalance`), `packages[]`, `availableNumbers[]`, `minutePacks[]`, `staff[]`, `hrmCandidates[]`, `pendingPayments[]`, `rejectedPayments[]`, `paymentAccounts` (bKash/Nagad numbers), `lateMinutes: int`, `justDone: bool` (from `session()->pull('cc_just_done')`).
- **`CallCenter/Dashboard`** (owner only): `stats` (`today_calls`, `confirmed_orders`, `uncalled_or_late`, `balance`), `hourly[]`, `attention[]`, `missedCount: int`, `blockReason: ?string`.
- **`CallCenter/Orders`**: Query `tab: ?string` (`list` | `auto`), `filter: string='all'` (`all`, `uncalled`, `late`, `owner`, `confirmed`). Props: `orders[]` (`id`, `invoice`, `customer_name`, `customer_phone`, `source`, `status_badge`, `age_label`, `delay_min: ?int`, `tries: int`, `claimed_by: ?string`, `claimed_by_me: bool`, `with_owner: bool`, `can_call: bool`), `counts`, `filter`, `tab`, `isOwner: bool`, `autoSettings` (owner only), `blockReason: ?string`.
- **`CallCenter/Missed`**: `callbacks[]` (`id`, `phone`, `customer_name: ?string`, `missed_at`, `attempts`, `status`, `last_result: ?string`), `blockReason: ?string`.
- **`CallCenter/History`**: Query `status: string='all'`, `staff: string='all'`. Props: `calls[]` (`id`, `direction`, `phone`, `customer_name: ?string`, `staff_name`, `started_at`, `duration_sec`, `minutes_charged`, `status`, `order_id: ?int`, `review: ?{tags[], note}`), `staffList[]` (owner only), `filters`, `isOwner: bool`.
- **`CallCenter/Report`**: `isOwner: bool`, `summary`, `staffRows[]` (includes separate `no_answer` column — never counted as staff fault; staff only see own row).
- **`CallCenter/Inactive`**: rendered for staff when owner has not finished setup. Props: `message: string`.

---

## 3. Validation Rules, Flash Keys & Side Effects

- **`callcenter.payments.submit`**: Input `kind` (`package` | `number` | `minutes` | `monthly_fee`); delegates validation to `CallPaymentService` (`method: in:bKash,Nagad`, `sender_number: 11-digit 01...`, `trx_id: min:6, unique`, target id). Flash: `success` | `error`. Creates `pending` payment; for `number` atomically locks number as `requested`.
- **`callcenter.package.contact`**: Input `phone`. Flash: `success`. Creates `call_contact_leads` row for >10 staff inquiry.
- **`callcenter.number.shared`**: Flash: `success` | `error`. Assigns shared number immediately to shop.
- **`callcenter.staff.store`**: `user_id: required|integer`, `phone: required|string|max:25`. Flash: `success` | `error`. Enforces package staff limit & unique phone per shop.
- **`callcenter.staff.destroy`**: Flash: `success`. Soft-deletes `call_staff` row (preserves call history/reports).
- **`callcenter.settings.late`**: `late_minutes: required|integer|min:5|max:1440`. Flash: `success`.
- **`callcenter.testCall`**: Flash: `success` | `error` + `session()->put('cc_just_done', true)`. Runs free test call and marks `tested = true`.
- **`callcenter.auto.settings`**: `auto_call_enabled: boolean`, `auto_key1_action: required|in:confirm,tag,agent,none`, `auto_key2_action: required|in:confirm,tag,agent,none`, `auto_announcement: nullable|string|max:1000`. Flash: `success` | `error`.
- **`callcenter.auto.run`**: `order_ids: required|array|min:1|max:100`, `order_ids.*: integer`. Flash: `success` | `error`. Checks balance & `callBlockReason`, queues auto-call batch.
- **`callcenter.orders.result`**: `evidence_id: required|integer`, `confirmed: required|boolean`. Flash: `success` | `error`. Marks order `Confirmed` or schedules retry.
- **`callcenter.missed.result`**: Input `result`. Flash: `success`. Updates `call_missed_callbacks` status.
- **`callcenter.reviews.store`**: `call_evidence_id: required|integer`, `tags: nullable|array|max:10`, `tags.*: string|max:80`, `note: nullable|string|max:1000`. Flash: `success`.

---

## 4. Key JSON Wire Contracts (Production Telephony — Keep Exact)

- **`GET /call-center/phone-config`**: Returns `{enabled: bool, wss_url, sip_domain, extension, password, caller_id, stun_servers[]}` (delegates to `pbxConfig()`).
- **`POST /call-center/call/start`**: Validation: `phone: nullable|string|max:30`, `order_id: nullable|integer`. Returns `{id, status, phone, ...}` or `422` if blocked.
- **`GET /call-center/call/{id}/status`**: Returns `{id, status, duration_sec, answered: bool, answered_at: ?ISO8601, ended_at: ?ISO8601, ...}` *(updated in commit `22e217f`: added `answered` and `answered_at`)*.
- **`POST /call-center/call/{id}/hangup`**: Requests bridge hangup and returns updated call status JSON.
- **`GET /call-center/incoming`** (`phone`, `order_id`), **`GET /call-center/incoming/pending`**, **`GET /call-center/recent`**: Match `+8801` / `8801` / `01` phone variants (updated in `22e217f`) and return caller/order context for the floating phone bar.
- **`POST /call-center/session/start`**: `phone: required|string|max:30`, `order_id: nullable|integer`, `missed_callback_id: nullable|integer`, `customer_name: nullable|string|max:120`. Atomically claims order (row lock) and returns session payload.
- **`POST /call-center/session/{id}/answered`** & **`POST /call-center/session/{id}/hangup`** (`no_answer: bool`, `elapsed_sec: int`): Deducts `ceil(elapsed_sec / 60)` minutes once in a DB transaction, increments `tries` on `no_answer` (escalates to owner after 3rd try), writes append-only `call_evidences` row.

---

## 5. Database Tables & Enums

- **`call_accounts`**: per-shop balance, package_id, number_mode (`shared`, `dedicated`), `ever_had_minutes`, `tested`, `fee_due`, `suspended`, `late_minutes`, `auto_call_enabled`, `auto_key1_action`, `auto_key2_action`, `auto_announcement`.
- **`call_packages`**, **`call_minute_packs`**, **`call_numbers`** (`status`: `available`, `requested`, `assigned`, `suspended`; `sip_extension`), **`call_payments`** (`kind`: `package`, `number`, `minutes`, `monthly_fee`; `method`: `bKash`, `Nagad`; `status`: `pending`, `approved`, `rejected`), **`call_staff`** (soft deletes), **`call_evidences`** (append-only; `direction`: `in`, `out`; `status`: `answered`, `missed`, `no_answer`), **`call_order_claims`**, **`call_missed_callbacks`**, **`call_reviews`**, **`call_contact_leads`**, **`call_admin_audits`**, **`pbx_calls`**, **`pbx_events`**, **`pbx_seats`**.
