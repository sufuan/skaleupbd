# CHECKLIST — Shell + Dashboard (nothing may be dropped)

Read line by line from `resources/js/Layouts/AppLayout.jsx`, `resources/js/Pages/Dashboard.jsx`, `app/Support/RouteRegistry.php` (server-built menu), `HandleInertiaRequests.php`, `DashboardStatsService.php` at commit `8cd2113`. Labels are the English `t()` source keys; the real app shows বাংলা when locale=bn. **[C]** = conditional visibility (condition stated). Report against this file line by line after each step.

## A. SHELL (AppLayout — every page)

### A1. Sidebar frame
- [ ] Desktop sidebar, sticky, own scroll (scroll position remembered across pages; active item scrolled into view). Current: 268px (`sidebar.css`, overriding 248px in skaleup.css).
- [ ] Collapse/Expand button at bottom (panel SVG icon + "Collapse"/"Expand"); desktop ≥1024px collapsed = 64px icon rail (labels, section titles, sub-items, search, chevrons, badges, plan card hidden; icons centred). Choice remembered (localStorage `sb-rail`).
- [ ] Mobile: off-canvas drawer opened by header burger, dim overlay (tap overlay closes), closes automatically on navigation.
- [ ] Workspace header: avatar square with initial, name, caption, chevron (display only, not a menu). Variants: seller = shop name + "Workspace"; view-as = viewed shop name + "Shop view - full access"; platform admin = "Platform Admin" + "Not a shop", initial "P", plum band styling.
- [ ] "Quick Search" button (search icon + `CTRL K` kbd) → opens Quick Search modal (A6).
- [ ] Section titles uppercase; a section may have no title (`sec: null`).
- [ ] Nav item states: default, hover, active (exactly ONE href in the whole sidebar is active — longest match), group open (chevron › rotates), **[C] locked** (store setup incomplete: visible but disabled, lock SVG, tooltip "Locked - finish your store setup first").
- [ ] Group with children: click toggles sub-menu (does not navigate); open on arrival if it holds the current page or was opened by hand earlier in session. Item without children: plain link.
- [ ] Sub-items: indented list with left border; child badge; **[C]** note child (plain muted text, e.g. "Menu opens after the owner finishes setup"); string children (Task & Follow-up, Support) link to the parent href.
- [ ] Badges: red count pill on the owning sub-item; collapsed parent shows SUM of own+children, badge moves to child when opened; hidden when 0. Counts poll `GET /sidebar-counts` every 15s. Badge keys: `orders_list`, `delivery_ready`, `purchases_toreceive`, `work_control`, `sellers_pending` (watermarked: visiting the owning page clears via `POST /sidebar-counts/seen`), `messages_inbox` (AI drafts waiting for approval — tooltip on Inbox child), `callcenter_missed`, `callcenter_pending_payments`, `callcenter_new_leads`, `notifications_unread` (bell). Optional static `item.badge` pill.
- [ ] **[C] "Your Plan" card** (only when `pointsBalance` is not null — seller with a shop; never platform admin, not in view-as): "YOUR PLAN", "1,250 points", "Points left for orders and calls", "Top up" link → `/billing`.
- [ ] "Log out" item at very bottom (POST logout).

### A2. Seller menu (server-built, permission-filtered — design must render whatever arrives)
Items are filtered by the user's module ticks, package features and shop-hidden menus; never hard-code visibility. Full possible tree (label → href, icon name):
- [ ] (no section) **Dashboard** → `/dashboard` (grid)
- [ ] **OPERATIONS**
  - Orders (box) `/orders`: New Order `/orders/create` · Order List `/orders` [badge orders_list] · POS Orders `/orders/pos` · Auto Pick Orders `/orders/autopick` · Auto Call Center `/orders/autocall` **[C: stripped if pack has no Call Center]** · Order Block List `/orders/block-list` · Preorders `/orders/preorders` · Orders Dashboard `/orders/dashboard`
  - POS (cart) → `/pos`
  - Delivery (truck) `/delivery/ready`: Ready to Ship `/delivery/ready` [delivery_ready] · Courier Management `/delivery/parcels` · Scan To Update `/delivery/scan` · Courier Invoice Upload `/delivery/invoice` · Courier Ledger `/delivery/ledger`
  - Inventory (layers) `/inventory/dashboard`: Inventory Dashboard · Products `/inventory/products` · Stock Ledger `/inventory/ledger` · Branches `/inventory/branches` · Warranty `/inventory/warranty`
  - Messages (chat) `/messages/inbox`: Inbox [messages_inbox, tooltip "AI drafts waiting for your approval"] · Comments `/messages/comments` · AI Activity `/messages/activity` · AI Auto Reply `/settings?group=ai`
  - Purchase (cart) `/purchase`: Purchase Dashboard `/purchase` · Purchases `/purchases` [purchases_toreceive] · Suppliers `/suppliers`
  - Task & Follow-up (check) `/module/task`: Task Board · Agent Cockpit · Follow-up Management · My Follow-ups · Follow-up Performance (all → `/module/task`)
  - Call Center (phone) **[C: children depend on setup/role]** — owner, setup incomplete: only Call Setup `/call-center/setup` (parent href = setup); owner, complete: Call Dashboard `/call-center/dashboard` · Order Calls `/call-center/orders` · Missed Calls `/call-center/missed` [callcenter_missed] · Call History `/call-center/history` · Reports `/call-center/report` · Call Setup; active call staff: Order Calls · Missed Calls · Call History · My Report `/call-center/report`; staff before setup complete: note "Menu opens after the owner finishes setup"; non-call staff: item absent. Pack without Call Center: module not offered.
  - Work Inbox (inbox) `/work-inbox/control`: Work Control [work_control] · Settings `/work-inbox/settings`
- [ ] **GROWTH**
  - Ads (chart) `/ads`: Dashboard `/ads` · Meta Ads `/ads/meta` · Record Ad Spend `/ads/record-spend` · Ad Profit `/ads/ad-profit` · TikTok `/ads/tiktok` · Google `/ads/google`
  - Marketing (megaphone) `/marketing`: Automation `/marketing` · SMS Marketing `/marketing/sms` · SMS Report `/marketing/report` · Sales Growth `/marketing/growth`
  - Customers (users) `/customers`: Customer List · Bulk Upload `/customers/upload`
  - Storefront (store) `/storefront` **[C: children from store state]** — no store / suspended: Overview only; store exists: Overview · My Pages `/storefront/pages` · Store Settings `/storefront/settings`; own-website connect mode: Overview · Connect Website `/storefront/connect`; platform admin (not view-as) gets extra child All Storefronts `/admin/storefronts`.
- [ ] **BUSINESS CONTROL**
  - HRM (briefcase) `/hrm`: HR Dashboard · Attendance `/hrm/attendance` · Departments & SOP `/hrm/departments` · HR Settings `/hrm/settings` · Payroll `/hrm/payroll` **[C: payroll switch on]**
  - Finance (wallet) `/finance`: Finance Dashboard · Accounts & Bank `/finance/accounts` · Income & Expense `/finance/income-expense` · Cash Flow `/finance/cash-flow`
  - Reports (report) `/reports`: Profit & Loss `/reports` · Order Report `/reports/order` · Courier Report `/reports/courier` · Product Report `/reports/product` · Employee Report `/reports/employee` · Call Center Report `/reports/call` **[C: stripped without Call Center pack]** · Customer Report `/reports/customer`
  - Points & Billing (wallet) → `/billing`
  - Settings (gear) `/settings`, query-driven children `/settings?group=…`: Settings Dashboard `home` · Business Settings `business` · API Connection `api` · Calls & Orders `calls` · AI & Auto Reply `ai` · Security & Records `security` · Seller Packages `packages` **[C: platform admin in shop menu only]** · Staff & Roles `staff` **[C: shop owner only; absent in view-as]**
  - Support (help) `/module/support`: Help Center · Updates (both → `/module/support`)
- [ ] **[C] Store-setup locked variant** (new seller, setup incomplete): extra top item **Store Setup** → `/storefront/setup` (the only usable one); every other item locked/disabled, children removed; topbar actions all off.

### A3. Platform-admin menu (admin login sees platform sections PLUS full shop menu)
- [ ] (no section) Platform Home → `/dashboard`
- [ ] **PLATFORM**: Sellers (users) `/admin`: Seller Dashboard `/admin` · All Sellers `/admin/sellers` · Seller Verification `/admin/claims` [sellers_pending]; All Storefronts `/admin/storefronts`; Call Center (phone) `/admin/call-center`: Overview · Approvals `/admin/call-center/approvals` [callcenter_pending_payments] · Seller Accounts `/admin/call-center/sellers` · Number Stock `/admin/call-center/number-stock` · Packages & Pricing `/admin/call-center/packages-pricing` · Usage Reports `/admin/call-center/usage-reports` · Contact Leads `/admin/call-center/contact-leads` [callcenter_new_leads] · Activity Log `/admin/call-center/activity-log`; Settings: API Connection `api` · AI & Auto Reply `ai` · Security & Records `security` · Audit Log `/admin/audit-log` (direct link child).
- [ ] Then the full shop menu of A2. Topbar New Order/Order List/Send Message OFF in platform and view-as contexts.

### A4. Header / topbar (sticky)
- [ ] Burger (mobile) → opens drawer.
- [ ] Dashboard grid icon link → `/dashboard` (hidden on small screens).
- [ ] Search button (icon + "Search", label hidden small) → Quick Search modal.
- [ ] **[C: permission]** New Order → `/orders/create`; Order List → `/orders`; Send Message → `/messages/inbox` (all hidden on small screens).
- [ ] Right side: **[C]** points chip "1,250 points" → `/billing` (tooltip "Points & Billing"; seller only, same condition as plan card).
- [ ] Language switch: `EN | বাংলা` segmented, active filled; POST `/locale/{en|bn}`.
- [ ] "✦ Ask Scalenow Bd" pill button → Ask drawer (A7). (✦ is a text symbol in current code; an SVG sparkle is acceptable, no emoji.)
- [ ] Support icon (bulb) → `/module/support`.
- [ ] Notifications bell + unread count dot-badge **[C: unread>0]** → panel (A5).
- [ ] **Dark mode toggle**: moon in light / sun in dark; sets `data-theme`, remembered (localStorage `skaleup_theme`). Whole shell+dashboard must work in dark mode.
- [ ] User avatar (initials, up to 2) → user menu: name, **[C]** email, "My Profile" `/profile`, **[C: billing permission + has shop + not view-as]** "Points & Billing" `/billing`, "Log out" (danger colour, POST). Closes on outside click / navigation; opening it closes notifications and vice versa.

### A5. Notifications panel (dropdown under bell)
- [ ] Title "Notifications" + "Mark all read" (POST `/notifications/read-all`, counts refresh at once).
- [ ] **[C: push off/blocked]** call-alerts row: bell icon, "Call alerts are off", state badge, "Allow notifications so incoming calls ring on this device.", **[C]** blocked hint, **[C]** error text, "Allow" button ("Working..." while busy). Hidden when on/unsupported.
- [ ] Up to 8 items: kind icon (order=box, delivery=truck, stock=layers, task=check, info/other=bell), title, **[C]** body, relative time, unread styling + unread dot. Click: marks read first (POST `/notifications/{id}/read`) then navigates to its link **[C: link may be null]**.
- [ ] Empty: "No notifications yet".

### A6. Quick Search modal (Ctrl/Cmd+K, Esc closes, overlay click closes)
- [ ] Input auto-focused, placeholder "Search pages, orders, settings…", `ESC` kbd. Index = the user's own visible menu only (locked items and note children excluded).
- [ ] Up to 9 results: label + group small text; keyboard ↑/↓ + Enter, mouse hover selects, click navigates. Empty query shows first 9. No match: "Nothing found for that search".

### A7. Ask Scalenow Bd drawer (right drawer + overlay, Esc/overlay/X close)
- [ ] Head: ✦ icon, "Ask Scalenow Bd", "Quick help, straight from your own settings", close X.
- [ ] "Common questions" chips (6 fixed topics): How do I connect a courier? / How do I change the default courier? / How does AI reply work? / How do I connect WhatsApp? / Where do I see low stock? / An order is not going to the courier. (Exact answer texts + links are in `ASK_TOPICS` in AppLayout.jsx — copy them, do not rewrite: links `/settings?group=api`, `/settings?group=ai`, `/inventory/dashboard`, `/delivery/ready`.)
- [ ] Answer card **[C: topic chosen]**: question, answer, primary button link (closes drawer).
- [ ] Footer input "Type a question…" filters the chips live; no match: "Nothing found for that search".

### A8. Banners / strips under header (in this order)
- [ ] **[C: view-as]** plum banner: "**{shop_name}** - You are working in this shop as its owner", "{n} minutes left", "Exit view" button (POST `/admin/view-as/exit`). Full power, NOT read-only.
- [ ] **[C: points blocked and shop not pending/rejected]** red strip: "**Points finished - your shop is view-only.** New orders and changes are paused until you top up." + "See Points & Billing" → `/billing`.
- [ ] **[C: low, not blocked, not pending]** amber strip: "**Points are running low** ({balance} left). Top up soon so your orders never stop." + same link.

### A9. Global hosts, toasts, modals
- [ ] Success toast (flash.success, 6s) and error toast (flash.error, 6s, error styling); identical repeats toast again.
- [ ] **[C: flash.booking_done]** courier booking modal (stays until closed; overlay click or Done closes): green check circle, "Booked with {method}", "{invoice} · The order has moved to Shipped.", **[C]** "Tracking: **{tracking_id}**", "Print the paper for the parcel:", "Print Invoice" → `/orders/{order_id}/invoice` (new tab), "Print Packing Slip" (primary) → `/orders/{order_id}/packing-slip` (new tab), "Done".
- [ ] Confirm dialog (generic): message, "Cancel", red "Yes, continue"; overlay click = cancel.
- [ ] Phone host mount point **[C: not on /call-center pages]** — existing PBX phone (green FAB etc.) lives here in the real app. **Reserve the space only; do not redesign or rebuild the dial pad in this pack.**

## B. DASHBOARD PAGE

### B0. Page head (all views)
- [ ] **[C: billing present, not blocked, low OR ending_soon]** amber banner above: "**Points are running low**: {balance} points left" + **[C]** "· pack resets {cycle_end}" + **[C]** "· wallet ends {wallet_expires_at}" + ". Top up" → `/billing`. (Zero-balance banner is NOT repeated here — shell strip A8 covers it.)
- [ ] 8 view tabs, client-side, default "My Dashboard": My Dashboard · Overview · Decision · Operations · Products · Marketing · Customers & Team · Activity. Active tab styling; must remain usable on mobile (scroll/wrap — your design, all 8 reachable).
- [ ] Dhaka clock box: "DHAKA TIME" + live Asia/Dhaka time with seconds (e.g. 9:41:07 PM), ticks every second.
- [ ] Previous period ‹ button (shifts whole range back by its own length); Next period › **[C: disabled when range ends today]** (never goes past today).
- [ ] Date button (calendar SVG + range label "17 Dec 2026" or "11 Dec 2026 – 17 Dec 2026") → calendar popover: month ‹ › (› disabled at current month), "December 2026", weekday heads Mo Tu We Th Fr Sa Su (Monday first), day grid (future days disabled/faded, today bold, range edges filled, in-range tinted), hint text "Click a day, then another day for a range. Same day twice = single date." → after first click "From {date} - now click the end day (same day = single date)". Outside click / Esc closes. Selecting navigates `GET /dashboard?from=&to=` (+`&basis=` if not approved). Server caps range at 92 days, clamps to today.
- [ ] "Today" button (calendar icon), "Last 7 days", "Last 30 days".
- [ ] Refresh icon button (spins + disabled while reloading).

### B1. My Dashboard (default view)
Counting-basis switch: dropdown with Approved date (`approved`) / Web order date (`created`) / Courier date (`courier`), tooltip/aria "Counted on"; changing it reloads server-side (`?basis=`, omitted when approved) and drives the 3 KPI cards, Orders by Source, Top Selling Products. Display-only pills: day pill ("Today" or short range, calendar icon), basis chip (names active basis).
- [ ] KPI row, 5 cards:
  1. **Total Orders** — basis dropdown + day pill, value, delta line: "↗/↘ {pct}%  Previous {prev}" or just "Previous {prev}" **[C: pct null when previous = 0]**.
  2. **Revenue** — ৳ money, same controls/delta, hint "Delivered orders only".
  3. **Profit** — ৳ money, same controls/delta.
  4. **Pending Web Orders** — day pill only (no basis dropdown), value, blank sub-line (current-state count, not range).
  5. **Total Revenue** — pill "All time", ৳ all-time delivered revenue, sub "Delivered orders only".
- [ ] **[C: history not null]** "Before Scalenow Bd" card: note "Your store history from before connecting. The numbers above count only after connecting." + 6 figures: Total Orders · Order Value ৳ · Delivered · Revenue ৳ · Returned · Cancelled.
- [ ] **Web Order Report** card: day pill; tabs "Web Orders" / "Incomplete Orders"; bar chart one bar per day of selected range (value on top of non-zero bars, date labels thinned to ~10, tooltip = date). Empty (all zero): dashed box, box SVG, "**No web orders in this period** / The selected date range has no web orders to chart."
- [ ] **Orders by Source** card: basis chip + day pill; "VIEW" segmented: Source/Channel and Chart/Table.
  - Chart: donut, "Total Orders: {n}", "Total Value: ৳…", legend rows (colour dot, label (count), ৳ value). Empty legend: "No orders in this period".
  - Table: columns Source | Orders | Value; empty row "No orders in this period". (Header stays "Source" in Channel mode too — keep or flag, do not silently invent data.)
- [ ] **Order Counts** card: sub "Orders created vs sent to courier in the selected range"; dropdown Last 30 days (default) / Last 7 days / Today (client-side slice of counts30, independent of page range); legend boxes "Created {sum}" / "Sent to Courier {sum}"; paired bars per day (tooltip "{date} - Created {n} · Sent to Courier {n}"), date labels every other day.
- [ ] **Earning Reports** card: "Year" pill. Initially NOT loaded: dashed box "This report is loaded only when you ask for it. Press the button to load this year's earnings." + primary "Load Earning Reports" button ("Loading..." + disabled while fetching `GET /dashboard/earnings`; failure silently returns to button). Loaded: table Month {year} | Revenue | Profit, only months with revenue>0 or profit≠0, bold Total row; all-zero: "No earnings recorded this year yet." (+ Total row still shown).
- [ ] **Hourly Combined** card: sub = "{from} – {to}" or previous range, + **[C: today, hour<23]** "· Today so far (HH:00)"; dropdown Combined / Web Orders / Incomplete Orders; segmented Today-or-range / Yesterday-or-previous-range; 24-hour line chart, y-axis 5 ticks, gridlines, x labels every 3 hours (12 AM, 3 AM, … 9 PM).
- [ ] **Top Selling Products** card: **[C]** grey pill "Top {n}" (max 5), basis chip + day pill; ranked rows: rank circle 1–5, product box SVG tile (no photo in data), name, "SKU {sku} - Return {return_pct}%", qty pill, progress bar relative to top qty. Empty: "No products sold in this period".

### B2. Overview
- [ ] 12 KPI cards: Orders Received (sub day/range label) · Approved Orders (sub "Processing + Shipped + Delivered") · Processing · Shipped · Delivered · Cancelled (sub "{pct}% of total") · Return · Revenue ৳ (delta vs previous, same null rule) · Profit ৳ (sub "Estimated") · Ad Spend ৳ (sub "No ad accounts connected" — current fixed sub-label) · Courier Cost ৳ (sub day label) · Pending COD ৳ (sub "COD receivable").
- [ ] **Order Funnel** card: sub "{label} · Web orders only"; horizontal bars Web Orders / Incomplete / Processing with counts.
- [ ] **Order Counts** card: sub label; bars Created / Sent to Courier with counts.

### B3. Decision (current state, ignores date range)
- [ ] **Decision Box** card: donut with "{confidence}%" centre, "Confidence", text "How much of today's rules are working properly (orders, stock and courier together).", verdict line — exactly one of "Major rule breach: act now" / "Some rules need attention" / "No major rule breach", sub "{breaching} / {live_rules} rules need attention · {open_tasks} open tasks · {critical_open} critical", primary link "Open Work Inbox" → `/work-inbox/control`.

### B4. Operations (current state, ignores date range)
- [ ] **Stuck Orders** card: sub "Open a box to see the work in Work Inbox"; 10 clickable count boxes (count + label), each → `/work-inbox/control?rule=…` unless noted: Web orders stuck (pending_stuck) · RTS not sent (ready_to_ship) · Courier hold (courier_hold) · Pending return (return_undecided) · Shipped too long (shipped_stuck) · Callback missed (callback_missed) · Unassigned work (`?assignee=pool`) · Chat follow-up (ai_handover,window_closing,ai_draft_stuck,comment_reply) · Warranty overdue (warranty_overdue) · Courier issue (booking_failing,parcel_lost_damaged). Zero counts still shown.
- [ ] **Courier Table - Orders Not Sent To Courier**: sub "{not_sent_total} orders waiting" + **[C]** "· {couriers joined}"; table Invoice | Customer | Courier | Status (max 5 latest Pending/Processing; courier lowercase first word or "-"; status pill: Pending=amber, Processing=blue). Empty: "No orders are waiting". Rows are NOT links.

### B5. Products
- [ ] **Top Selling Products**: sub range label; up to 8 horizontal bars name + qty. Empty: "No products sold in this period".
- [ ] **Low And Dead Stock**: sub "{low_total_stock} in stock · {low_count} at or below alert level · {total_sold} sold all time"; table Product | Stock | Sold (max 10, lowest stock first). Empty: "No low stock products".

### B6. Marketing
- [ ] **Ad Spend Vs Profit**: sub "No campaign data"; profit bars per day (ranges ≤14 days) or per week (longer; label = week first day), ৳ values, negative profit possible (bar by absolute value); footer "Ad Spend ৳0 · Revenue from ads ৳0 · True ROAS -" (ad_spend/ad_revenue are 0.0 from server today — show as given, invent no ROAS).
- [ ] **Hourly Order Heatmap**: sub "{weekday or range} · orders per hour"; 24 cells labelled 12a…11p, **[C: n>0]** "· {n}", intensity classes 0 / 1 / 2–3 / 4+.

### B7. Customers & Team
- [ ] **Agent Performance**: sub range label; table # | Agent | Processed | Processing ({pct}%) | Revenue ৳, ranked by processed. Empty: "No processed orders in this period".
- [ ] **Customer Details**: donut Repeat / One order / No orders yet + legend with counts; "Repeat customers - {n}", "Repeat rate - {pct}%", "District: {label} - {count}" (label may be "Unknown"). All-time customers, not range.

### B8. Activity
- [ ] **Live Activity Feed**: up to 12 latest items, text + "{invoice} · {when}" (e.g. "17 Dec, 9:41 PM"). Empty: "No activity yet". Not links, not auto-refreshing.
- [ ] **Orders by Date Basis** card: "Total Orders" value + delta; "Total Sales" ৳ + delta (same my.kpis figures; note label is Total Sales here, Revenue in B1).
- [ ] **Web Orders / Incomplete**: "Web Orders: **{web_day}**", "Incomplete Orders: **{inc_day}**"; both zero → "No web orders in this period".
- [ ] **Order Counts**: rows Created **{created_day}** / Sent to Courier **{sent_day}** (numbers only).

## C. Cross-cutting states to show in the prototype
- [ ] Populated seller, today; multi-day range; each basis; dark mode; বাংলা labels; mobile drawer open; rail; every modal/popover/drawer open; empty shop (all zero/empty states above); zero-balance view-only (shell strip, dashboard still readable); low points; history card present and absent; view-as; platform shell; locked store-setup; earnings unloaded/loading/loaded/empty.
- [ ] Money format everywhere: `৳` + rounded, en-US thousands separators (e.g. ৳128,450); points use en-IN grouping in shell. Negative profit must render sensibly.
- [ ] No page-level loading skeleton or error screen exists today (server-rendered Inertia) — do not invent one; only Refresh spin and Earning Reports loading exist.
