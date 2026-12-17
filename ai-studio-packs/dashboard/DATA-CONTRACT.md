# DATA-CONTRACT — Shell + Dashboard

Exact shapes from `DashboardController.php` + `DashboardStatsService.php`, `HandleInertiaRequests.php`, `RouteRegistry::menuFor()` at `8cd2113`. **Do not rename any field, status or route.** All sample values are fabricated; no real seller, phone, address, credential or token appears anywhere. If a separate sample-data file is in the pack, it follows these shapes.

## Page request
`GET /dashboard?from=YYYY-MM-DD&to=YYYY-MM-DD&basis=approved|created|courier`
- Dates are Asia/Dhaka calendar days. Default: today/today. `basis` default `approved` (omitted from URL when approved). Lone `?day=` = single day (compat). Range clamped: to ≤ today, max 92 days (start pulled forward), from/to swapped if reversed.
- Basis columns: `approved`→approved_at, `created`→created_at, `courier`→shipped_at. Basis drives ONLY My Dashboard KPI row, Orders by Source, Top Selling Products (B1) and Activity "Orders by Date Basis" figures.
- Decision + Operations are current-state (ignore range). "Previous" = equal-length window immediately before the range.
- A platform admin not viewing a shop gets a different page (Platform Home, out of scope); seller / view-as gets this Dashboard.

## Dashboard props (top level)
`{ billing, my, history, ov, dc, ops, prod, mkt, team, act }` — types below. Money = number (float, BDT, may have decimals; UI rounds). Counts = int. `pct` = number|null (null when previous is 0).

### billing: object|null (null if no shop/wallet table)
```json
{ "balance": 180, "blocked": false, "low": true, "ending_soon": false,
  "cycle_end": "02 Jan 2027", "wallet_expires_at": null }
```
Dates pre-formatted `d M Y` or null. ending_soon = cycle/wallet end within 3 days.

### my
```json
{ "from":"2026-12-11","to":"2026-12-17","days":7,
  "range_label":"11 Dec – 17 Dec 2026","range_short":"11 Dec – 17 Dec",
  "prev_from":"2026-12-04","prev_to":"2026-12-10","prev_label":"4 Dec – 10 Dec 2026",
  "day":"2026-12-17","is_today":false,"day_label":"11 Dec – 17 Dec 2026",
  "day_short":"11 Dec – 17 Dec","prev_short":"4 Dec – 10 Dec","prev_iso":"2026-12-10",
  "until_hour":21,"basis":"approved",
  "kpis":{ "orders":{"value":142,"prev":118,"pct":20.3},
           "revenue":{"value":98650.0,"prev":81200.0,"pct":21.5},
           "profit":{"value":31420.0,"prev":0,"pct":null} },
  "pending_web":9,"revenue_all_time":1284450.0,
  "web_series":[ {"date":"Dec 11","web":14,"inc":3} ],
  "sources":[ {"label":"Website","count":86,"value":112400.0},
              {"label":"Facebook","count":41,"value":58900.0},
              {"label":"Direct","count":15,"value":18750.0} ],
  "channels":[ {"label":"Website","count":86,"value":112400.0},
               {"label":"Social","count":41,"value":58900.0},
               {"label":"Direct","count":15,"value":18750.0} ],
  "counts30":[ {"date":"Nov 18","created":11,"sent":8} ],
  "hourly_day":{ "combined":[24 ints], "web":[24 ints], "inc":[24 ints] },
  "hourly_prev":{ "combined":[24 ints], "web":[24 ints], "inc":[24 ints] },
  "top_products":[ {"name":"Sample Cotton Panjabi","sku":"DEMO-101","qty":38,"return_pct":5.3} ] }
```
Notes: `web_series` = 1 entry per day of selected range (created_at; web=source WEB, inc=INCOMPLETE_ORDER). `counts30` = always last 30 Dhaka days ending today, regardless of range. `until_hour` 0–23 (23 if range does not end today). `sources` labels are shop-defined source labels (fallback = code); `channels` labels only `Social|Website|Direct|Other`. Source/channel `value` = booked value excluding Cancelled, Returned, Incomplete, Lost, Pending Cancel, Pending Return; `count` = all orders in cohort. `top_products` max 5, qty desc. `pending_web` = current Pending+WEB count (not range). `is_today` true only when from=to=today.

### history: object|null (null when no pre-connect orders)
```json
{ "orders":2410,"booked_value":3120800.0,"delivered":1892,"revenue":2465900.0,"returned":211,"cancelled":240 }
```

### ov (Overview; created_at cohort of range)
```json
{ "received":156,"approved":121,"processing":34,"shipped":29,"delivered":58,
  "cancelled":14,"cancelled_pct":9,"returned":8,"incomplete":13,"web":97,
  "revenue":98650.0,"revenue_prev":81200.0,"revenue_pct":21.5,"profit":31420.0,
  "ad_spend":6500.0,"courier_cost":7420.0,"pending_cod":43800.0,"sent":87 }
```
`approved`=Processing+Shipped+Delivered. `ad_spend` here = Finance "Ad" expenses in range (can be non-zero, unlike mkt). `pending_cod` = current COD receivable (not range). `revenue_pct` may be null.

### dc (Decision)
```json
{ "confidence":82,"live_rules":17,"breaching":3,"open_tasks":24,"critical_open":1,"verdict":"major" }
```
`verdict`: `"major"|"some"|"none"`. confidence int 0–100.

### ops (Operations)
```json
{ "stuck":[ {"label":"Web orders stuck","count":6,"rules":["pending_stuck"]},
            {"label":"Unassigned work","count":4,"assignee":"pool"} ],
  "not_sent_total":43,
  "courier_rows":[ {"invoice":"INV-1001","name":"Sample Customer","courier":"pathao","status":"Processing"},
                   {"invoice":"INV-1002","name":"Demo Buyer","courier":"-","status":"Pending"} ],
  "couriers":["pathao","steadfast"] }
```
`stuck` always the 10 boxes in CHECKLIST B4 order; each has `rules` (array) OR `assignee:"pool"`. `courier_rows` max 5, status only `Pending|Processing`, courier = lowercase first word of delivery method or `"-"`.

### prod / mkt / team / act
```json
{ "top":[{"name":"Sample Cotton Panjabi","qty":38}],
  "low_rows":[{"name":"Demo Winter Shawl","stock":2,"sold":57}],
  "low_total_stock":1240,"low_count":7,"total_sold":5310 }
{ "profit_days":[{"label":"Dec 11","profit":4210.0},{"label":"Dec 12","profit":-350.0}],
  "ad_spend":0.0,"ad_revenue":0.0,"heatmap_hours":[24 ints],"heatmap_weekday":"Thursday" }
{ "agents":[{"rank":1,"name":"Sample Agent","processed":64,"processing_pct":18,"revenue":41200.0}],
  "customers":{"total":860,"repeat":214,"one":502,"none":144,"repeat_rate":24.9,
               "district_label":"Dhaka","district_count":310} }
{ "feed":[{"text":"Order approved","invoice":"INV-1001","when":"17 Dec, 9:41 PM"}],
  "web_day":97,"inc_day":13,"created_day":156,"sent_day":87 }
```
`prod.top` max 8 (excludes Cancelled); `low_rows` max 10. `profit_days` daily ≤14-day range, else weekly. `heatmap_weekday` = weekday name for 1 day, else short range. `act.feed` max 12, latest first, free-text `text` from server.

### Earning Reports endpoint
`GET /dashboard/earnings` (JSON, only on button press) → `{ "year":2026, "months":[{"label":"Jan","revenue":0.0,"profit":0.0}, … 12 entries Jan–Dec] }`. Current Dhaka year, Delivered orders by created_at month, history excluded. UI hides all-zero months, sums Total row client-side.

## Status / source values (exact, never rename)
Order statuses: `Pending, Processing, Shipped, Delivered, Returned, Cancelled`; extra: `Incomplete, Pending Return, Pending Cancel, Lost`. Processing sub-statuses exist in Orders module (not shown here). Source codes seen by dashboard logic: `WEB, INCOMPLETE_ORDER, FB, MESSENGER, INSTAGRAM, WHATSAPP, TIKTOK, DIRECT` (+ shop-defined). Notification kinds: `order, delivery, stock, task, info` (other → bell).

## Shell shared props (every page)
```json
{ "auth":{ "user":{"id":1,"name":"Sample Owner","email":"owner@example.com","is_platform_admin":false,"role":"admin","business_id":1},
           "context":"shop",
           "business":{"id":1,"name":"Sample Fashion House","public_id":"demo"},
           "permissions":["dashboard","orders","billing"],
           "permission_ticks":{}, "payroll_enabled":false },
  "nav":{ "sections":[ {"sec":null,"items":[{"label":"Dashboard","icon":"grid","href":"/dashboard"}]},
                       {"sec":"Operations","items":[{"label":"Orders","icon":"box","href":"/orders",
                          "children":[{"label":"Order List","href":"/orders","badgeKey":"orders_list"}]}]} ],
          "topbar":{"new_order":true,"order_list":true,"send_message":true} },
  "storeSetup":{"complete":true},
  "pointsBalance":1250,
  "sfMenu":{"hasStore":true,"mode":"hosted","suspended":false,"hasPaid":true,"menu":["overview","pages","settings"],"subdomain":"sample"},
  "viewAs":null,
  "locale":"bn","translations":{},"translations_version":"…",
  "notifications":{"items":[{"id":1,"kind":"order","title":"New order","body":"INV-1001","link":"/orders","read":false,"time":"5 minutes ago"}],"unread":3},
  "sidebarCounts":{"orders_list":12,"delivery_ready":8,"messages_inbox":2,"purchases_toreceive":0,"work_control":24,"sellers_pending":0,"callcenter_missed":1,"callcenter_pending_payments":0,"callcenter_new_leads":0,"notifications_unread":3},
  "tokenGate":{"balance":1250,"blocked":false,"low":false,"pending":false},
  "flash":{"success":null,"error":null,"booking_done":null} }
```
Variations:
- Nav item: `{label, icon, href, children?, badgeKey?, badge?, settings?, locked?}`. Child: `{label, href, badgeKey?, badgeTitle?}` | settings child `{label, g}` or `{label, href}` | `{note}` | plain string. Icons are names mapped to SVG paths in AppLayout (`grid, box, truck, layers, chat, cart, check, phone, inbox, chart, megaphone, users, briefcase, wallet, store, report, gear, help, …`).
- `auth.context`: `"shop"|"platform"`. `auth.business` may be null. `auth.user` is the full user model in the real app — prototype uses only id/name/email/is_platform_admin/role/business_id; invent no other personal fields.
- `pointsBalance`: int|null (null = hide chip + plan card). `sfMenu`/`storeSetup`/`tokenGate`/`sidebarCounts`/`nav` may be null.
- `viewAs`: `{business_id, shop_name, owner_name, started_at, expires_at, seconds_left}` or null.
- `tokenGate.pending` true when shop status pending/rejected (suppresses points strips).
- `flash.booking_done`: `{method, invoice, tracking_id|null, order_id}` or null.
- `translations`: flat key→string map for locale; UI falls back to the English key.
- Poll: `GET /sidebar-counts` every 15s returns the counts object; `POST /sidebar-counts/seen {key}` returns fresh counts. Other shell actions: `POST /locale/{en|bn}`, `POST /notifications/{id}/read`, `POST /notifications/read-all`, `POST /admin/view-as/exit`, POST logout.

## Empty sample (must be demonstrable)
All counts 0, `history:null`, empty arrays (`sources, channels, top_products, courier_rows, couriers, top, low_rows, agents, feed`), `web_series`/`counts30` present with zeros, hourly/heatmap 24 zeros, `pct:null`, `dc:{confidence:100,breaching:0,open_tasks:0,critical_open:0,verdict:"none",…}`, customers all 0 with `district_label:"Unknown"`, earnings 12 zero months, notifications `[]`. Zero-balance: `pointsBalance:0`, `tokenGate:{balance:0,blocked:true,low:false,pending:false}`, `billing.blocked:true`.
