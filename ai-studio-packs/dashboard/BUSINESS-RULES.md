# BUSINESS-RULES — Shell + Dashboard (design changes, rules never)

Verified from code at `8cd2113` (`TokenService`, `DashboardStatsService`, `DashboardController`, `HandleInertiaRequests`, `RouteRegistry`, `AppLayout.jsx`) and the approved method. Nothing here is invented; where a rule does not appear on this screen, that is stated so you do not add UI for it.

## Points and balance
- Sellers buy point packs. A point is deducted the moment a unique order enters the database and is **never refunded by status changes** (cancel/return does not give it back). Do not show any "points will be returned" copy. (A separate platform-admin 7-day first-purchase refund exists in admin/billing — not on this screen, do not add it.)
- **Zero balance = view-only** on Scalenow Bd surfaces until top-up (when enforcement is on): red shell strip, dashboard still readable. Never design a state that hides the seller's own numbers, and never imply orders on the seller's own website are blocked.
- Low balance warns before the stop (shell amber strip + dashboard banner, incl. pack reset / wallet end within 3 days). Points chip and Your Plan card always show the same live wallet balance as Billing.
- A shop pending approval/rejected gets no points banner (its status page explains it). Seller approval is the platform owner's job only — no approval control exists in this shell/dashboard.
- Payment is manual (claims/approvals in admin); the only action here is links to `/billing`. No gateway checkout UI.

## Money — backend only
- **Every taka figure comes from the backend.** Your prototype displays sample figures; never add your own revenue/profit/ROAS math, forecasts or "insights". The only client sums allowed are those already in the reference code (chart totals from given rows, Order Counts sums, earnings Total row).
- **Revenue = Delivered orders only** (Σ grand_total of Delivered), everywhere on this page, including all-time, agents and earnings. Keep the "Delivered orders only" hints.
- Profit = delivered revenue − item cost×qty − delivery charge of those delivered orders. It can be negative. Overview labels it "Estimated" — keep that.
- Booked/source value excludes Cancelled, Returned, Incomplete, Lost, Pending Cancel, Pending Return. Count still counts orders received. Do not "fix" count and value to match.
- Ad figures: Overview Ad Spend = recorded Finance "Ad" expenses; Marketing ad_spend/ad_revenue are 0 today and True ROAS shows "-". Invent no campaign data.
- Courier Cost = rate-card charges of delivered orders in the range; Pending COD = current receivable. Do not relabel them.

## Dates and counting
- A day is an **Asia/Dhaka calendar day**; the live Dhaka clock stays. Range max 92 days, never future.
- **Counting basis** (Approved date / Web order date / Courier date) is a real server switch driving only the My Dashboard KPIs, Orders by Source and Top Selling Products. Inflow charts (web series, hourly, heatmap, counts) stay created-based; Decision/Operations/Pending Web Orders/Pending COD/customers are current state. Do not make the basis switch look like it changes everything, and do not drop the basis chips that say what is being counted.
- "Previous" is always the equal-length window right before the range; percentage is hidden when previous is 0 (never show ∞ or 100%).
- "Sent to Courier" has one definition everywhere: orders created in the period that were handed to a courier. Tabs must agree.
- **History card is separate:** pre-connect imported orders appear ONLY in "Before Scalenow Bd"; main numbers count only after connecting. Never merge them.

## Visibility, packages, roles
- The menu is **server-built and permission-filtered**: render exactly what arrives. A page the user cannot open is never offered (Quick Search uses the same menu). Shop-hidden menus stay hidden.
- **Package feature visibility:** a pack without Call Center must not show Call Center, Auto Call Center or Call Center Report. Call Center is a separate add-on; do not add a dial pad or call button to this design.
- Store setup incomplete: menu visible but locked, only Store Setup usable. Do not unlock it in design.
- **Admin view-as-seller has FULL power** (not read-only), marked by the plum banner with minutes left and Exit view. Platform admin shell is labelled "Platform Admin / Not a shop"; seller login shows only the shop menu. Role separation is 100%.
- Settings children differ by context (no Staff & Roles in view-as, platform groups only for platform). Render given children; do not add groups.

## Couriers and data privacy (context, mostly other modules)
- Courier success rate is strictly per-seller, per connected courier only — no platform fallback, no shared data. **No success-rate UI exists on the Dashboard; do not add one.**
- A courier name appears here only from real waiting orders. Delivered/Returned status is automatic from couriers; dashboard rows are display-only (no send/status buttons in Operations table).
- Notifications are tenant-scoped (own shop only). Badge counts are live and watermarked; messages badge = AI drafts waiting for approval.
- Sample data only in the prototype: no real seller name, phone, address, credential or token, ever.

## Language and ease
- Sellers are non-technical: Bangla-first, plain words, one clear main action per screen, big touch targets. English `t()` keys in CHECKLIST are the translation keys — do not rename them.
- Brand exactly "Scalenow Bd". No emoji. Each feature has exactly one home: do not duplicate a card/control into another view to "improve" it.
