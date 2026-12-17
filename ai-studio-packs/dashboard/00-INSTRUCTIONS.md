# Scalenow Bd — Shell + Dashboard Redesign (Google AI Studio pack)

## Context / Objective
Scalenow Bd is a live multi-seller SaaS dashboard for non-technical Bangladeshi F-commerce sellers (Laravel + Inertia React). The landing page was redesigned in Google AI Studio; the dashboard modules already exist and work. This pack is the FIRST dashboard module: **the Shell (sidebar + header, present on every page) plus the Dashboard page** (the screen a seller sees first every day). Objective: redesign exactly what exists — more beautiful, easier, same brand language as the landing page — so we can wire your React prototype back into the real app with real data. This is a REDESIGN, not a new invention.

**Main focus:** nothing may be dropped, nothing invented. Every field, button, filter, tab, modal, badge and empty state in `CHECKLIST.md` must survive; every number must come from the data shape in `DATA-CONTRACT.md`; the look must match `DESIGN-SYSTEM.md` + `landing-reference/`.

## Do
- Read this file, then CHECKLIST.md, DATA-CONTRACT.md, BUSINESS-RULES.md, DESIGN-SYSTEM.md, look at every screenshot, read the reference code and the exact rendered HTML in this file.
- Redesign in the 3 steps below, **in this same AI Studio project**, updating the same project each step. Stop after each step and show the owner.
- Component-wise React + TypeScript, one component per file, sample data in a separate data file, no backend, no API calls (simulate the documented endpoints from the sample data).
- Desktop and mobile both, properly. Mobile is not a shrunk desktop.
- Bangla-first, easiest possible wording for non-technical sellers; keep the EN/বাংলা switch working in the prototype if feasible, otherwise Bangla labels with the switch visible. Keep English source labels from CHECKLIST.md available (the real app translates via `t()` keys — do not rename keys).
- At the end of each step, report against CHECKLIST.md line by line: where each item is. Anything missing or unclear, say so plainly and list questions.

## Do Not
- No new feature, field, chart, statistic, menu item or page. No changed business rule, no renamed field/status/route.
- No emoji anywhere. SVG line icons only. Brand is exactly **"Scalenow Bd"** (never "SkaleUp BD"; "SkaleUp" is an internal name and must not appear in UI).
- Do not redesign Call Center, the PBX phone/dial pad, Storefront, or any other module. The shell only needs a reserved place where the existing phone host mounts (see CHECKLIST §A9) — do not build a dial pad.
- Do not invent money math: display backend figures as given (see BUSINESS-RULES.md). Client-side sums that already exist in the reference code (chart totals, earnings total row) may stay exactly as they are.
- Do not start a new project per step, do not do all steps at once, do not touch any main codebase.

## Scope — what is in this pack
**Shell (AppLayout):** sidebar (workspace header, Quick Search button, server-built menu sections/items/children/badges/locked state, Your Plan points card, collapse/rail, Log out), header/topbar (burger, Dashboard icon, Search, New Order, Order List, Send Message, points chip, EN/বাংলা switch, Ask Scalenow Bd, Support, notifications bell + panel, dark/light theme toggle, user avatar + menu), Quick Search modal (Ctrl K), Ask Scalenow Bd drawer, view-as-seller banner, zero-balance view-only strip, low-points strip, toasts, courier booking-done modal, confirm dialog, mobile drawer + overlay, platform-admin shell variant, store-setup locked variant.
**Dashboard:** low/ending-soon points banner, 8 view tabs (My Dashboard, Overview, Decision, Operations, Products, Marketing, Customers & Team, Activity), Dhaka live clock, date-range picker with calendar popover, previous/next period, Today / Last 7 days / Last 30 days, refresh, and every card/chart/table/empty state listed in CHECKLIST.md. All 8 views are client-side tabs of one page; data for all of them arrives together.
**Out of scope:** every page the menu links to, Call Center/PBX phone internals, Storefront, Platform Home dashboard content (the platform *shell* variant is in scope; its home page is not), login/registration, landing page.

## Steps — the owner will only say "Step 1 করো" / "Step 2 করো" / "Step 3 করো"
### Step 1 — Shell only, desktop + mobile
Sidebar + header + all shell overlays/banners/states in CHECKLIST §A (including rail/collapsed, mobile drawer, notifications panel, user menu, Quick Search modal, Ask drawer, dark mode, locked store-setup menu, view-as banner, zero/low points strips, toasts, booking-done modal, confirm dialog), around a simple placeholder content area. Show seller shell as the default; make platform / view-as / locked variants switchable in the prototype (sample-data flag is fine). **Stop, show, report against CHECKLIST §A.**
### Step 2 — Dashboard desktop
All 8 views and every control in CHECKLIST §B inside the Step 1 shell, desktop layout, populated sample data, all tabs/filters/dropdowns/calendar/earnings-load actually interactive in the prototype. **Stop, show, report against CHECKLIST §B.**
### Step 3 — Dashboard mobile + empty / zero-balance states
Proper mobile layout for all 8 views (not shrunk desktop), plus every empty state in CHECKLIST, the zero-balance view-only state, low-points state, and loading state of Earning Reports. Final line-by-line CHECKLIST report. **Stop and show.**

## Copy-paste prompt (also in COPY-PROMPT.txt)
```text
You are redesigning ONE existing module of Scalenow Bd, a live SaaS dashboard
for non-technical Bangladeshi F-commerce sellers. This is a REDESIGN, not a
new invention. The module is: Shell (sidebar + header) + Dashboard.

Read 00-INSTRUCTIONS.md first, then look at every screenshot, the reference
code, DATA-CONTRACT.md, CHECKLIST.md, BUSINESS-RULES.md and DESIGN-SYSTEM.md.

Hard rules:
1. Keep EVERY screen, field, column, filter, button, modal and action in
   CHECKLIST.md. Dropping even one is failure.
2. Invent nothing: no new feature, no new field, no fake statistic, no
   changed business rule. If something is unclear, keep it exactly as the
   screenshot shows and list your question at the end.
3. Use only the data shape in DATA-CONTRACT.md, with the sample data given.
   Do not rename fields or status values.
4. Match DESIGN-SYSTEM.md exactly: same colours, font, radius, spacing and
   component style as the landing page reference. Brand name is exactly
   "Scalenow Bd". No emojis anywhere. SVG line icons only.
5. Sellers are non-technical. Easiest possible UI, plain Bangla-first
   wording, one clear main action per screen, big touch targets.
6. Desktop and mobile both, properly. Mobile is not a shrunk desktop.
7. Output component-wise React + TypeScript, one component per file,
   sample data in a separate data file, no backend, no API calls.
8. Work in the steps in 00-INSTRUCTIONS.md, in this same project. Stop
   after each step and show me. Do not start a new project.
9. At the end of each step, report against CHECKLIST.md line by line:
   where each item is. Anything missing, say so plainly.

I will only say "Step 1 করো", then "Step 2 করো", then "Step 3 করো".
Do only that step, then stop and show me.
```

## Pack contents
- `CHECKLIST.md` — exhaustive inventory read from the actual code (commit 8cd2113). The contract.
- `DATA-CONTRACT.md` — exact server props + fabricated sample JSON (no real seller data).
- `BUSINESS-RULES.md` — rules the design must not break.
- `DESIGN-SYSTEM.md` + `landing-reference/` — landing tokens and reference components.
- `reference-code/` — current Dashboard.jsx / AppLayout.jsx etc. **Reference for reading, not runnable** (Inertia/Laravel parts to be ignored).
- Screenshots + sample data file — see the screenshot map below.

---

## SCREENSHOT MAP — which screenshot is which part

Real PNG files are in `screenshots/` (29 images). Full map below; also `screenshots/SCREENSHOT-MAP.md`.

# SCREENSHOT MAP — which image is exactly which part

Every PNG in this folder, in order, with the screen, state and viewport it shows. All are real renders of the current code (commit `8cd2113`) with fully fabricated sample data (`sample-data.json`); method, missing states and caveats are in `screenshots/README.md`. When a redesign is checked against this pack, each numbered image below must have a counterpart — nothing in them may be dropped.


## A. My Dashboard — the default screen

### `01-my-dashboard-desktop-fullpage.png`

- **What:** Shell + My Dashboard (default landing view, Today, normal sample shop, incl. conditional "Before Scalenow Bd" history card)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x2246 px, 304 KB

![01-my-dashboard-desktop-fullpage.png](screenshots/01-my-dashboard-desktop-fullpage.png)

### `02-my-dashboard-mobile-fullpage.png`

- **What:** Shell + My Dashboard, mobile, Today, normal sample shop
- **Viewport:** 390x844 · **Capture:** full page · **Image:** 390x3865 px, 245 KB

![02-my-dashboard-mobile-fullpage.png](screenshots/02-my-dashboard-mobile-fullpage.png)

### `11-my-dashboard-last-7-days-desktop.png`

- **What:** My Dashboard with Last 7 days range selected (range labels, 7-day Web Order Report bars, previous-period deltas)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x2228 px, 304 KB

![11-my-dashboard-last-7-days-desktop.png](screenshots/11-my-dashboard-last-7-days-desktop.png)

### `12-my-dashboard-controls-alt-state-desktop.png`

- **What:** My Dashboard alternate control states together: Incomplete Orders tab, Orders by Source = Channel + Table, Earning Reports LOADED (year table from /dashboard/earnings sample)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x2283 px, 296 KB

![12-my-dashboard-controls-alt-state-desktop.png](screenshots/12-my-dashboard-controls-alt-state-desktop.png)


## B. Shell — sidebar

### `03-sidebar-desktop-expanded.png`

- **What:** Desktop sidebar with Orders and Settings sub-menus opened, badges, plan/points card, collapse + log out (tall viewport so the whole fixed sidebar fits)
- **Viewport:** 1440x1950 · **Capture:** viewport · **Image:** 1440x1950 px, 325 KB

![03-sidebar-desktop-expanded.png](screenshots/03-sidebar-desktop-expanded.png)

### `04-sidebar-desktop-collapsed-rail.png`

- **What:** Desktop sidebar collapsed to the 64px icon rail (Collapse button)
- **Viewport:** 1440x1000 · **Capture:** viewport · **Image:** 1440x1000 px, 160 KB

![04-sidebar-desktop-collapsed-rail.png](screenshots/04-sidebar-desktop-collapsed-rail.png)

### `05-sidebar-mobile-open.png`

- **What:** Mobile sidebar drawer open over the dashboard (hamburger)
- **Viewport:** 390x844 · **Capture:** viewport · **Image:** 390x844 px, 60 KB

![05-sidebar-mobile-open.png](screenshots/05-sidebar-mobile-open.png)


## C. Shell — header panels, modal, drawer, date picker

### `06-header-notifications-desktop.png`

- **What:** Header notifications panel open (unread + read items, Mark all read, call-alerts row as this browser reports it)
- **Viewport:** 1440x1000 · **Capture:** viewport · **Image:** 1440x1000 px, 244 KB

![06-header-notifications-desktop.png](screenshots/06-header-notifications-desktop.png)

### `07-header-user-menu-desktop.png`

- **What:** Header avatar user menu open (name, email, My Profile, Points & Billing, Log out)
- **Viewport:** 1440x1000 · **Capture:** viewport · **Image:** 1440x1000 px, 203 KB

![07-header-user-menu-desktop.png](screenshots/07-header-user-menu-desktop.png)

### `08-quick-search-modal-desktop.png`

- **What:** Quick Search modal (Ctrl K / sidebar search / header Search), page index from the nav
- **Viewport:** 1440x1000 · **Capture:** viewport · **Image:** 1440x1000 px, 191 KB

![08-quick-search-modal-desktop.png](screenshots/08-quick-search-modal-desktop.png)

### `09-ask-scalenow-drawer-desktop.png`

- **What:** "Ask Scalenow Bd" help drawer open with a common question answered
- **Viewport:** 1440x1000 · **Capture:** viewport · **Image:** 1440x1000 px, 219 KB

![09-ask-scalenow-drawer-desktop.png](screenshots/09-ask-scalenow-drawer-desktop.png)

### `10-date-range-picker-open-desktop.png`

- **What:** Dashboard date / date-range calendar popover open (one picker: click a day, then another; same day twice = single date)
- **Viewport:** 1440x1000 · **Capture:** viewport · **Image:** 1440x1000 px, 207 KB

![10-date-range-picker-open-desktop.png](screenshots/10-date-range-picker-open-desktop.png)

### `13-header-notifications-mobile.png`

- **What:** Header notifications panel, mobile
- **Viewport:** 390x844 · **Capture:** viewport · **Image:** 390x844 px, 69 KB

![13-header-notifications-mobile.png](screenshots/13-header-notifications-mobile.png)


## D. The other 7 dashboard tabs

### `14-view-overview-desktop.png`

- **What:** Dashboard tab: Overview (Today, normal sample shop)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x1000 px, 147 KB

![14-view-overview-desktop.png](screenshots/14-view-overview-desktop.png)

### `15-view-decision-desktop.png`

- **What:** Dashboard tab: Decision (Today, normal sample shop)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x1000 px, 121 KB

![15-view-decision-desktop.png](screenshots/15-view-decision-desktop.png)

### `16-view-operations-desktop.png`

- **What:** Dashboard tab: Operations (Today, normal sample shop)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x1000 px, 161 KB

![16-view-operations-desktop.png](screenshots/16-view-operations-desktop.png)

### `17-view-products-desktop.png`

- **What:** Dashboard tab: Products (Today, normal sample shop)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x1000 px, 131 KB

![17-view-products-desktop.png](screenshots/17-view-products-desktop.png)

### `18-view-marketing-desktop.png`

- **What:** Dashboard tab: Marketing (Today, normal sample shop)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x1000 px, 121 KB

![18-view-marketing-desktop.png](screenshots/18-view-marketing-desktop.png)

### `19-view-customers-team-desktop.png`

- **What:** Dashboard tab: Customers & Team (Today, normal sample shop)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x1000 px, 131 KB

![19-view-customers-team-desktop.png](screenshots/19-view-customers-team-desktop.png)

### `20-view-activity-desktop.png`

- **What:** Dashboard tab: Activity (Today, normal sample shop)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x1000 px, 166 KB

![20-view-activity-desktop.png](screenshots/20-view-activity-desktop.png)

### `21-view-overview-mobile.png`

- **What:** Dashboard tab: Overview, mobile
- **Viewport:** 390x844 · **Capture:** full page · **Image:** 390x2221 px, 106 KB

![21-view-overview-mobile.png](screenshots/21-view-overview-mobile.png)

### `22-view-operations-mobile.png`

- **What:** Dashboard tab: Operations, mobile
- **Viewport:** 390x844 · **Capture:** full page · **Image:** 390x1397 px, 107 KB

![22-view-operations-mobile.png](screenshots/22-view-operations-mobile.png)


## E. Empty, zero-balance, low-points, dark, Bangla

### `23-empty-shop-desktop-fullpage.png`

- **What:** Empty / brand-new shop: My Dashboard with zero data, no history card, all real empty branches (dashed empty, No orders in this period, No products sold)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x1770 px, 218 KB

![23-empty-shop-desktop-fullpage.png](screenshots/23-empty-shop-desktop-fullpage.png)

### `24-empty-activity-desktop.png`

- **What:** Empty shop: Activity tab (No activity yet)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x1000 px, 115 KB

![24-empty-activity-desktop.png](screenshots/24-empty-activity-desktop.png)

### `25-empty-shop-mobile-fullpage.png`

- **What:** Empty / brand-new shop, mobile
- **Viewport:** 390x844 · **Capture:** full page · **Image:** 390x2985 px, 164 KB

![25-empty-shop-mobile-fullpage.png](screenshots/25-empty-shop-mobile-fullpage.png)

### `26-zero-balance-view-only-desktop.png`

- **What:** Zero balance / view-only: red AppLayout top strip "Points finished - your shop is view-only" + 0 points in header and plan card (dashboard itself still renders; blocking of writes is server-side)
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x2287 px, 313 KB

![26-zero-balance-view-only-desktop.png](screenshots/26-zero-balance-view-only-desktop.png)

### `27-low-points-desktop.png`

- **What:** Low points: amber AppLayout strip plus the Dashboard "Points are running low" banner with Top up link
- **Viewport:** 1440x1000 · **Capture:** viewport · **Image:** 1440x1000 px, 200 KB

![27-low-points-desktop.png](screenshots/27-low-points-desktop.png)

### `28-my-dashboard-dark-theme-desktop.png`

- **What:** Dark theme (header theme toggle, data-theme=dark), My Dashboard
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x2203 px, 301 KB

![28-my-dashboard-dark-theme-desktop.png](screenshots/28-my-dashboard-dark-theme-desktop.png)

### `29-my-dashboard-bangla-desktop.png`

- **What:** Bangla locale (real lang/bn.json translations), My Dashboard
- **Viewport:** 1440x1000 · **Capture:** full page · **Image:** 1440x2204 px, 300 KB

![29-my-dashboard-bangla-desktop.png](screenshots/29-my-dashboard-bangla-desktop.png)


---

## How these were made (method)

- **Real code, not a redraw.** A local Vite harness imported the app's own files unchanged from commit `8cd2113`: `resources/js/Pages/Dashboard.jsx`, `resources/js/Layouts/AppLayout.jsx` (+ `sidebar.css`), `resources/js/Components/ConfirmHost.jsx`, `LanguageSwitcher.jsx`, `PushControl.jsx`, `resources/js/lib/i18n.js`, `resources/css/app.css` (which pulls `skaleup.css` + Tailwind with the app's own `tailwind.config.js`). No app file was edited, nothing was deployed, no live site was opened and nobody logged in anywhere.
- **Only three things were stubbed**, because there is no Laravel server in a harness: (1) `@inertiajs/react` — `usePage` returns the sample props, `Link` renders a plain link/button, `router.*` are no-ops, so navigation does not happen; (2) `fetch` — `/sidebar-counts` and `/dashboard/earnings` return the sample JSON in `sample-data.json`, everything else 404; (3) `PhoneHost` — the real component renders only a hidden `<audio>` until a PBX seat is ready (`if (!st.ready) ...`), and the sample shop has no live seat, so the stub renders nothing, same as the real code would here. Call Center is out of this pack anyway.
- **Data is fully fabricated** (`sample-data.json`): "Sample Fashion Shop", "Sample Owner", `owner@example.com`, Sample Customer 1-6, invoices `SAMPLE-10xx`, invented money/counts. No real seller, customer, phone, address, credential or token anywhere (grepped). Shapes, field names and label strings were copied from `DashboardController`, `DashboardStatsService`, `HandleInertiaRequests` and `RouteRegistry::MENU` — shop-owner context, Call Center setup complete, Storefront = Overview/My Pages/Store Settings, Settings children incl. Staff & Roles. Anchor day 2026-12-17 (Dhaka); the header clock in the images is the real capture-time clock.
- **Capture:** Playwright Chromium, deviceScaleFactor 1. Desktop 1440x1000, mobile 390x844, one tall 1440x1950 shot so the whole fixed sidebar fits. "Full page" = whole scroll height; the sidebar is fixed/100vh in the real CSS, so in full-page desktop shots it ends after the first viewport — that is the real layout, use `03-sidebar-desktop-expanded.png` for the complete sidebar. Every image was opened and looked at; none is blank or broken.
- **Font caveat:** the app loads Figtree from fonts.bunny.net, which this machine could not reach, so text fell back to the system sans stack that `skaleup.css` itself declares. Spacing may differ by a pixel or two from live. The `↗`/`↘` delta arrows also rendered in the headless font's own glyph style; in code they are plain text characters, not emoji or icons.
- The design defects visible in the images (tabs wrapping to 3 rows at 1440, one giant bar for a single day, KPI cards of uneven height, mobile "Top Selling Products" title wrapping, the notifications call-alerts row showing "blocked" in this browser) are **the current real UI** — they were not cleaned up for the pack.

## States that do NOT exist in the code (not invented, no screenshot)

- **Loading skeleton / spinner page:** none. The dashboard is server-rendered Inertia props; the only loading signs are the Earning Reports button text changing to "Loading..." and the refresh icon spinning.
- **Dashboard error state:** none in `Dashboard.jsx` (no error branch; a failed earnings fetch just re-enables the button).
- **Custom dropdown menus for the selects:** the counting-basis select (Approved date / Web order date / Courier date), Order Counts range (Last 30 days / Last 7 days / Today) and Hourly mode (Combined / Web Orders / Incomplete Orders) are native `<select>` elements — the open list is drawn by the OS, not the app, so it cannot be captured as app design. All options are in the reference code and in the rendered HTML.
- **A separate zero-balance dashboard screen:** does not exist. Zero balance only adds the red view-only strip in AppLayout (shot 26); the dashboard itself renders normally and write-blocking is server-side.
- **Charts library / tooltips:** none — every chart is hand-drawn divs/SVG; the only tooltips are native `title` attributes.

## Exists in the shell code but NOT captured (not this seller's dashboard context)

- Platform-admin shell and view-as-seller banner (different context; this pack is the seller shell).
- Store-setup locked nav items (menu visible but disabled with a lock icon), success/error toasts, the courier "Booked with..." confirmation modal, PBX phone FAB/dial pad/incoming call bar (needs a ready call seat; Call Center is a separate module), call-notification permission prompt states other than the one this browser reported.
- Minor variants not shot separately: Decision verdicts "major"/"none", basis = Web order date / Courier date chips, earnings table for an empty year, hourly Yesterday/previous-range, Order Counts Last 7 days/Today. Same markup as the captured states, different sample numbers.

## Rendered HTML

`../rendered-html/` holds the exact saved DOM of the same renders, all CSS inlined in `<style>` tags, scripts removed — each file opens standalone with zero network requests (verified by opening `01-my-dashboard.html` from disk). 13 files: My Dashboard, the other 7 tabs, notifications open, date picker open, alternate controls + earnings loaded, empty shop, zero balance. Mobile has no separate HTML because the DOM is identical; responsiveness is entirely in the inlined CSS.


## FULL EXACT RENDERED HTML

Below is the FULL, EXACT, verbatim rendered HTML of the main screen (Shell + My Dashboard, `rendered-html/01-my-dashboard.html`) — real saved DOM from actual code at 8cd2113, CSS inlined, scripts removed, fabricated sample data only. Not a summary, not trimmed.

The other 12 screens/states are also full exact verbatim HTML files in `rendered-html/` (02 Overview, 03 Decision, 04 Operations, 05 Products, 06 Marketing, 07 Customers & Team, 08 Activity, 09 notifications open, 10 date picker open, 11 controls alt + earnings loaded, 12 empty shop, 13 zero-balance view-only). They are not repeated inside this MD only because each carries the same ~290 KB inlined CSS; read those files directly — they are the real code, nothing summarized.

````html
<!DOCTYPE html>
<!-- Scalenow Bd Shell + Dashboard: EXACT rendered DOM from the real code (commit 8cd2113, resources/js/Pages/Dashboard.jsx + Layouts/AppLayout.jsx + resources/css/skaleup.css + Tailwind + sidebar.css, all CSS inlined in <style> below), fed with FULLY FABRICATED sample data (see ../sample-data.json). No real seller/customer/phone/credential. Screen: My Dashboard, desktop, normal sample data. Scripts removed on purpose: this is the rendered template, interactions live in the reference code. The Dhaka clock text is frozen at capture time. -->
<html lang="en"><head>
  

  
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Dashboard - Scalenow Bd</title>


<style type="text/css" data-vite-dev-id="/home/hatch/workspace/skaleupbd-landing/resources/css/app.css">/* Scalenow Bd — app design system (ported from the approved prototype) */
:root{
  --acc:#411550; --acc2:#5b2a86; --ink:#221631; --mut:#7a6f8c; --line:#d8cbee;
  --bg:#f7f4fa; --card:#fff; --ok:#12805c; --warn:#b45309; --bad:#c22727;
  --chip:#f1eaf9; --rad:14px; --donut-track:#efe9f8;
  /* theme pairs for component inline styles: light value = the literal the
     components used before, dark value is set in the dark :root block */
  --acc-fill:#411550; --acc-ink:#411550; --field-bg:#fff; --field-line:#b7a6d9;
  --tgl-bg:#f3f4f6; --tgl-ink:#374151; --sel-bg:#F4EDF7;
  --note-bg:#FFFBEB; --note-line:#FDE68A; --note-ink:#92400e;
  --mut-ink:#64748B; --faint-ink:#94A3B8; --code-bg:#F7F2FA; --code-line:#E7DEF0;
  --track-bg:#F9FAFB; --track-line:#E5E7EB; --card-line:#EEF2F7; --dash-line:#D8CFE4;
  --lock-ink:#7A5200; --pg-ink:#42174F; --fld-line:#E2E8F0; --lock-line:#F0DFA8;
  --head-ink:#1E293B; --sf-line:#D9CDE4;
}
*{box-sizing:border-box}
body{font-family:ui-sans-serif,system-ui,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;color:var(--ink);background:var(--bg)}
a{color:inherit;text-decoration:none}
button{font:inherit;cursor:pointer;background:none;border:none;color:inherit}

/* ---------- shell ---------- */
.shell{display:flex;min-height:100vh}
.sb{width:248px;flex-shrink:0;background:#fff;border-right:1px solid var(--line);display:flex;flex-direction:column;position:sticky;top:0;height:100vh;overflow-y:auto}
.sb-ws{display:flex;align-items:center;gap:10px;padding:16px 16px 10px}
.sb-ava{width:38px;height:38px;border-radius:10px;background:var(--acc);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:17px}
.sb-ws .nm{font-weight:700;font-size:15px;line-height:1.15}
.sb-ws .rl{font-size:12px;color:var(--mut)}
.sb-search{margin:6px 14px 12px;display:flex;align-items:center;gap:8px;border:1px solid var(--line);border-radius:9px;padding:7px 10px;color:var(--mut);font-size:13px;background:#fbf9fd}
.sb-search kbd{margin-left:auto;font-size:10px;border:1px solid var(--line);border-radius:5px;padding:1px 5px;background:#fff}
.nav-sec{font-size:11px;letter-spacing:.08em;color:#a294bb;font-weight:700;padding:14px 18px 6px}
.nav-item{display:flex;align-items:center;gap:10px;padding:8px 14px;margin:1px 8px;border-radius:9px;font-size:14px;color:#3d3157;cursor:pointer;-webkit-user-select:none;-moz-user-select:none;user-select:none}
.nav-item:hover{background:var(--chip)}
.nav-item.act{background:var(--chip);color:var(--acc);font-weight:600}
.nav-item.locked{opacity:.45;cursor:not-allowed}
.nav-item.locked:hover{background:transparent}
.nav-item .chev{margin-left:auto;color:#b3a6cc;font-size:15px;transition:transform .15s}
.nav-item.open .chev{transform:rotate(90deg)}
.nav-item svg{flex-shrink:0}
.sub-items{margin:0 8px 4px 26px;border-left:1px solid var(--line);padding-left:6px}
.sub-items .nav-item{font-size:13.5px;padding:6px 10px;margin:1px 2px}
.badge{margin-left:auto;background:var(--bad);color:#fff;font-size:11px;font-weight:700;border-radius:20px;padding:0 7px;line-height:18px}
.badge.grey{background:#e7e0f2;color:#6d5b8f}
.main{flex:1;min-width:0;display:flex;flex-direction:column}
.topbar{height:58px;background:#fff;border-bottom:1px solid var(--line);display:flex;align-items:center;gap:6px;padding:0 18px;position:sticky;top:0;z-index:30}
.tb-item{display:flex;align-items:center;gap:7px;font-size:13.5px;color:#3d3157;padding:7px 10px;border-radius:8px}
.tb-item:hover{background:var(--chip)}
.tb-right{margin-left:auto;display:flex;align-items:center;gap:8px}
.ask-btn{border:1.5px solid var(--acc2);color:var(--acc);border-radius:20px;padding:6px 14px;font-size:13px;font-weight:600}
.tb-ava{width:34px;height:34px;border-radius:50%;background:var(--acc2);color:#fff;display:flex;align-items:center;justify-content:center;font-size:12.5px;font-weight:700}

/* ---------- ধাপ ৩: platform shell band + view-as banner ---------- */
.shell-platform .sb-ws{background:var(--acc);color:#fff;margin:10px 10px 0;border-radius:12px;padding:12px 14px}
.shell-platform .sb-ws .rl{color:#d9c8ec}
.shell-platform .sb-ws .chev{color:#d9c8ec !important}
.shell-platform .sb-ava{background:#fff;color:var(--acc)}
.shell-platform .topbar{border-bottom:2px solid var(--acc)}
.viewas-banner{background:var(--acc);color:#fff;padding:10px 18px;font-size:13.5px;display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.viewas-banner .btn-exit{background:#fff;color:var(--acc);font-weight:700;border-radius:8px;padding:5px 12px;font-size:13px;border:none;cursor:pointer}
/* View-as-seller: save buttons inside forms read as disabled - the
   shell intercepts the submit and explains instead (AppLayout). */
.view-mode .content form .btn.pri{opacity:.55}
button.tb-ava{border:none;cursor:pointer;font-family:inherit;padding:0}
.user-menu{position:absolute;top:48px;right:0;width:264px;max-width:92vw;background:var(--card);border:1px solid var(--line);border-radius:14px;box-shadow:0 18px 50px rgba(34,16,53,.22);z-index:60;overflow:hidden;padding:6px}
.user-menu-head{padding:10px 12px;border-bottom:1px solid var(--line);margin-bottom:6px}
.user-menu-item{display:flex;width:100%;padding:9px 12px;border-radius:9px;font-size:13.5px;font-weight:600;color:var(--ink);text-align:left;background:none;border:none;cursor:pointer;font-family:inherit;text-decoration:none}
.user-menu-item:hover{background:#faf7fc}
.user-menu-item.danger{color:#b3261e}
.content{padding:22px 26px 40px;max-width:1460px;width:100%;margin:0 auto}
.page-h{font-size:24px;font-weight:800;margin:0 0 4px}
.page-sub{color:var(--mut);font-size:13.5px;margin-bottom:18px}

/* ---------- generic ---------- */
.card{background:var(--card);border:1px solid var(--line);border-radius:var(--rad);padding:18px}
.card h3{margin:0 0 4px;font-size:16px}
.card-sub{color:var(--mut);font-size:12.5px;margin-bottom:10px}
.grid{display:grid;gap:16px}
.btn{display:inline-flex;align-items:center;gap:7px;border-radius:10px;padding:9px 16px;font-size:13.5px;font-weight:600;border:1px solid var(--line);background:#fff}
.btn + .btn,.btn + .btn-primary,.btn-primary + .btn,.btn-primary + .btn-primary{margin-left:8px}
.btn.pri{background:var(--acc);border-color:var(--acc);color:#fff}
.btn.pri:hover{background:var(--acc2)}
.btn:disabled{opacity:.55;cursor:default}
.pill{display:inline-block;font-size:12px;font-weight:600;border-radius:20px;padding:2px 10px;background:var(--chip);color:var(--acc);white-space:nowrap}
.pill.green{background:#e2f4ec;color:var(--ok)}
.pill.amber{background:#fdf0dc;color:var(--warn)}
.pill.red{background:#fdeaea;color:var(--bad)}
.pill.blue{background:#e3ecfd;color:#2b50c8}
table.tbl{width:100%;border-collapse:collapse;font-size:13.5px}
table.tbl th{text-align:left;font-size:11.5px;letter-spacing:.05em;color:var(--mut);text-transform:uppercase;padding:9px 10px;border-bottom:1px solid var(--line);background:#faf7fc}
table.tbl td{padding:10px;border-bottom:1px solid #f0eaf7;vertical-align:top}
.switch{width:42px;height:24px;border-radius:20px;background:#ddd3ec;position:relative;transition:background .15s;flex-shrink:0}
.switch::after{content:"";position:absolute;top:3px;left:3px;width:18px;height:18px;border-radius:50%;background:#fff;transition:left .15s;box-shadow:0 1px 3px rgba(0,0,0,.25)}
.switch.on{background:var(--acc)}
.switch.on::after{left:21px}
/* Branches page switch OFF track: inside .invx the scoped preflight
   (button{background-color:transparent}) outranks single-class utilities
   and the old bg-input class does not exist in the build at all, so the
   OFF state rendered as a lone knob with no track (Hunt K-M1). This
   two-class rule outranks the preflight and reuses the .switch track
   colour above. */
.invx .invx-switch-off{background-color:#ddd3ec}
:root[data-theme="dark"] .invx .invx-switch-off{background-color:#453266}
.inp{width:100%;border:1px solid var(--line);border-radius:9px;padding:8px 11px;font-size:13.5px;background:#fff;color:var(--ink)}
.inp:focus{outline:2px solid #d9c8f5;border-color:var(--acc2)}
label.fl{display:block;font-size:12.5px;font-weight:600;color:#55496e;margin:0 0 5px}
.frow{margin-bottom:13px}
.ptabs{display:flex;gap:4px;border-bottom:1px solid var(--line);margin-bottom:18px;flex-wrap:wrap}
.ptab{padding:9px 14px;font-size:14px;color:var(--mut);border-bottom:2.5px solid transparent;margin-bottom:-1px;cursor:pointer}
.ptab.act{color:var(--acc);font-weight:700;border-color:var(--acc)}

/* ---------- dashboard ---------- */
.kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:16px}
.kpi .lb{font-size:13px;color:var(--mut);display:flex;justify-content:space-between;align-items:center}
.kpi .vl{font-size:30px;font-weight:800;margin:6px 0 2px}
.kpi .dl{font-size:12.5px;color:var(--mut)}
.kpi .dl b{color:var(--ok);font-weight:700}
.dash-grid{display:grid;grid-template-columns:1.2fr 1fr;gap:16px;margin-bottom:16px}
.legend-dot{display:inline-block;width:9px;height:9px;border-radius:50%;margin-right:6px}
.empty-box{border:1.5px dashed var(--line);border-radius:12px;padding:34px;text-align:center;color:var(--mut)}
.funnel-row{display:flex;align-items:center;gap:10px;margin:7px 0;font-size:13.5px}
.funnel-bar{height:12px;border-radius:6px;background:var(--acc2);min-width:3px}
.funnel-track{flex:1 1 0;min-width:0;max-width:220px}

/* ---------- settings ---------- */
.set-wrap{display:flex;gap:20px;align-items:flex-start}
.set-menu{width:230px;flex-shrink:0;background:#fff;border:1px solid var(--line);border-radius:var(--rad);padding:8px;position:sticky;top:78px}
.set-menu .nav-item{margin:1px 2px}
.set-body{flex:1;min-width:0}
.set-status{display:flex;gap:8px;align-items:center;font-size:13px}
.stat-card{display:flex;justify-content:space-between;align-items:center}
.check-row{display:flex;gap:10px;align-items:center;padding:9px 0;border-bottom:1px solid #f0eaf7;font-size:14px}
.check-row:last-child{border-bottom:none}
.check-ic{width:22px;height:22px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:12px;flex-shrink:0}
.check-ic.ok{background:#e2f4ec;color:var(--ok)}
.check-ic.no{background:#fdf0dc;color:var(--warn)}
.conn-row{display:flex;align-items:center;gap:12px;padding:13px 0;border-bottom:1px solid #f0eaf7}
.conn-row:last-child{border-bottom:none}
.conn-ic{width:40px;height:40px;border-radius:11px;background:var(--chip);display:flex;align-items:center;justify-content:center;color:var(--acc);flex-shrink:0}
.rule-card{border:1px solid var(--line);border-radius:12px;padding:14px 16px;margin-bottom:12px}
.mut{color:var(--mut)} .sm{font-size:12.5px} .b{font-weight:700}
.mt8{margin-top:8px}.mt16{margin-top:16px}.mb12{margin-bottom:12px}
.flex{display:flex;align-items:center;gap:10px}.spacer{flex:1}
@media (max-width:1100px){.kpis{grid-template-columns:repeat(2,1fr)}.dash-grid{grid-template-columns:1fr}}

/* ---------- language switch ---------- */
.lang-switch{display:inline-flex;background:var(--chip);border-radius:20px;padding:3px;gap:2px}
.lang-switch button{border-radius:16px;padding:4px 12px;font-size:12.5px;font-weight:600;color:var(--mut)}
.lang-switch button.on{background:var(--acc);color:#fff}
.lang-switch.on-dark{background:rgba(255,255,255,.16)}
.lang-switch.on-dark button{color:#e7dcf7}
.lang-switch.on-dark button.on{background:#fff;color:var(--acc)}

/* ---------- stat / note boxes (theme-aware) ---------- */
.stat-box{background:#f4eefc;border-radius:12px;padding:16px 22px}
.stat-box.alt{background:var(--card);border:1px solid var(--line)}
.note-box{background:#f8f4fd;border-radius:10px;padding:10px 12px}

/* ---------- topbar extras ---------- */
.icon-btn{position:relative;display:flex;align-items:center;justify-content:center;width:36px;height:36px;border-radius:9px;color:#3d3157}
.icon-btn:hover{background:var(--chip)}
.dot-badge{position:absolute;top:2px;right:2px;min-width:17px;height:17px;border-radius:10px;background:var(--bad);color:#fff;font-size:10.5px;font-weight:700;display:flex;align-items:center;justify-content:center;padding:0 4px}
.notif-panel{position:absolute;top:48px;right:0;width:360px;max-width:92vw;background:var(--card);border:1px solid var(--line);border-radius:14px;box-shadow:0 18px 50px rgba(34,16,53,.22);z-index:60;overflow:hidden}
.notif-head{display:flex;align-items:center;padding:13px 16px;border-bottom:1px solid var(--line)}
.notif-item{display:flex;gap:11px;padding:12px 16px;border-bottom:1px solid #f0eaf7;cursor:pointer;text-align:left;width:100%}
.notif-item:hover{background:#faf7fc}
.notif-item.unread{background:#f8f4fd}
.notif-ic{width:34px;height:34px;border-radius:10px;background:var(--chip);color:var(--acc);display:flex;align-items:center;justify-content:center;flex-shrink:0}
/* contextual notification permission prompt (Call Center + bell panel + PBX Setup) */
.push-prompt{display:flex;align-items:center;gap:14px;flex-wrap:wrap;background:linear-gradient(120deg,#f6f0fb,#fdfaff);border:1px solid #e3d5f2;border-radius:14px;padding:14px 16px;margin-bottom:16px;box-shadow:0 4px 18px rgba(65,21,80,.06)}
.push-prompt-ic{width:40px;height:40px;border-radius:12px;background:#411550;color:#fff;display:flex;align-items:center;justify-content:center;flex-shrink:0}
.push-prompt-ic.sm{width:32px;height:32px;border-radius:9px}
.push-prompt-text{flex:1;min-width:200px;display:flex;flex-direction:column;gap:2px;font-size:13.5px;color:#4a3a63;line-height:1.45}
.push-prompt-text b{font-size:14.5px;color:#2a1238}
.push-prompt-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.push-allow-btn{background:#411550;color:#fff;border:none;border-radius:999px;padding:10px 18px;font-size:13.5px;font-weight:700;cursor:pointer;min-height:42px;white-space:nowrap;transition:background .15s,transform .15s}
.push-allow-btn:hover:not(:disabled){background:#55206c}
.push-allow-btn:active:not(:disabled){transform:scale(.98)}
.push-allow-btn:disabled{opacity:.6;cursor:wait}
.push-allow-btn.sm{padding:8px 14px;min-height:38px}
.push-later-btn{background:none;border:none;color:#7a6a94;font-size:13px;font-weight:600;cursor:pointer;padding:8px 10px;border-radius:999px}
.push-later-btn:hover{background:rgba(65,21,80,.07);color:#411550}
.push-blocked-hint{margin:6px 0 0;font-size:12.5px;color:#8B1E1E;background:#FDECEC;border:1px solid #F3B4B4;border-radius:9px;padding:8px 10px;line-height:1.5}
.push-prompt-err{font-size:12.5px;color:#B42318;font-weight:600}
.push-panel-row{display:flex;align-items:center;gap:11px;padding:12px 16px;border-bottom:1px solid #f0eaf7;background:#faf6fd}
.push-settings-row{display:flex;align-items:center;gap:14px;flex-wrap:wrap}
.push-on-wrap{display:flex;align-items:center;gap:6px}
.push-on-dot{width:9px;height:9px;border-radius:50%;background:#16a34a;flex-shrink:0}
:root[data-theme="dark"] .push-prompt{background:linear-gradient(120deg,#2a183f,#221331);border-color:#4a2f66}
:root[data-theme="dark"] .push-prompt-text{color:#cdbce4}
:root[data-theme="dark"] .push-prompt-text b{color:#f3ecfc}
:root[data-theme="dark"] .push-panel-row{background:#2a183f;border-color:#3d2757}
.push-prompt.is-on{background:linear-gradient(120deg,#eaf7ee,#f7fdf8);border-color:#bfe6cc}
.push-state-badge{display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:700;border-radius:999px;padding:5px 11px;white-space:nowrap;width:-moz-fit-content;width:fit-content}
.push-state-badge.on{background:#dcf2e3;color:#116b32}
.push-state-badge.off{background:#efe9f7;color:#5b4a7d}
.push-state-badge.blocked{background:#fdecec;color:#8B1E1E}
.push-off-dot{width:9px;height:9px;border-radius:50%;background:#9a8ab5;flex-shrink:0}
.push-state-badge.blocked .push-off-dot{background:#c0392b}
.push-toast{position:fixed;left:50%;bottom:22px;transform:translateX(-50%);z-index:1200;display:flex;align-items:center;gap:12px;max-width:min(92vw,480px);background:#2a1238;color:#fff;font-size:13.5px;font-weight:600;line-height:1.45;border-radius:12px;padding:13px 16px;box-shadow:0 12px 34px rgba(42,18,56,.35)}
.push-toast.ok{background:#116b32}
.push-toast.err{background:#8B1E1E}
.push-toast button{background:none;border:none;color:#fff;font-size:17px;line-height:1;cursor:pointer;padding:2px 4px;flex-shrink:0}
:root[data-theme="dark"] .push-prompt.is-on{background:linear-gradient(120deg,#14301d,#10271a);border-color:#245c36}
:root[data-theme="dark"] .push-state-badge.on{background:#1d4d2c;color:#a9e8bf}
:root[data-theme="dark"] .push-state-badge.off{background:#3d2757;color:#cdbce4}
:root[data-theme="dark"] .push-state-badge.blocked{background:#4d1d1d;color:#f3b4b4}
@media (max-width:640px){.push-prompt-actions{width:100%}.push-allow-btn{flex:1}.push-panel-row .push-allow-btn{flex:none}}
.toast{position:fixed;right:22px;bottom:22px;background:#15803D;color:#fff;border-radius:12px;padding:13px 18px;font-size:14px;font-weight:600;box-shadow:0 14px 40px rgba(34,16,53,.35);z-index:200}
.toast.err{background:#B91C1C;max-width:min(520px,90vw)}

/* ---------- global search (Ctrl+K) ---------- */
.overlay{position:fixed;inset:0;background:rgba(24,10,38,.5);z-index:120;display:flex;align-items:flex-start;justify-content:center;padding:90px 16px 16px}
.search-box{width:620px;max-width:100%;background:var(--card);border-radius:16px;box-shadow:0 24px 70px rgba(0,0,0,.35);overflow:hidden}
.search-inp{display:flex;align-items:center;gap:10px;padding:15px 18px;border-bottom:1px solid var(--line)}
.search-inp input{flex:1;border:none;outline:none;font-size:16px;background:transparent;color:var(--ink)}
.search-list{max-height:380px;overflow-y:auto;padding:6px}
.search-item{display:flex;align-items:center;gap:11px;width:100%;text-align:left;padding:10px 12px;border-radius:10px;font-size:14px;color:#3d3157}
.search-item small{margin-left:auto;color:var(--mut);font-size:12px}
.search-item.sel{background:var(--chip);color:var(--acc);font-weight:600}

/* ---------- Ask SkaleUp drawer ---------- */
.ask-drawer{position:fixed;top:0;right:0;bottom:0;width:400px;max-width:94vw;background:var(--card);z-index:130;box-shadow:-18px 0 50px rgba(34,16,53,.25);display:flex;flex-direction:column}
.ask-head{padding:16px 18px;border-bottom:1px solid var(--line);display:flex;align-items:center;gap:10px}
.ask-body{flex:1;overflow-y:auto;padding:16px 18px}
.topic-chip{display:inline-block;border:1px solid var(--line);border-radius:20px;padding:6px 12px;font-size:12.5px;margin:0 6px 8px 0;background:#fff;color:#3d3157}
.topic-chip:hover{border-color:var(--acc2);color:var(--acc)}
.ask-answer{background:#f8f4fd;border-radius:12px;padding:13px 15px;font-size:13.5px;line-height:1.55}
.ask-foot{padding:13px 16px;border-top:1px solid var(--line);display:flex;gap:8px}
.ask-foot input{flex:1}

/* ---------- auth (guest) pages ---------- */
.auth-wrap{display:flex;min-height:100vh;background:var(--bg)}
.auth-brand{width:44%;max-width:560px;background:linear-gradient(150deg,#2a0e38 0%,#411550 55%,#5b2a86 100%);color:#fff;padding:44px 48px;display:flex;flex-direction:column;position:relative;overflow:hidden}
.auth-brand::after{content:"";position:absolute;width:420px;height:420px;border-radius:50%;background:rgba(255,255,255,.06);right:-160px;bottom:-160px}
.auth-brand::before{content:"";position:absolute;width:260px;height:260px;border-radius:50%;background:rgba(255,255,255,.05);right:60px;top:-110px}
.brand-row{display:flex;align-items:center;gap:11px;position:relative;z-index:1}
.brand-mark{width:42px;height:42px;border-radius:12px;background:#fff;color:var(--acc);display:flex;align-items:center;justify-content:center;font-weight:800;font-size:21px}
.brand-name{font-size:19px;font-weight:800;letter-spacing:.01em}
.brand-tag{font-size:12px;color:#cdbbe8}
.auth-brand h1{font-size:31px;line-height:1.25;font-weight:800;margin:64px 0 14px;position:relative;z-index:1}
.auth-brand .lead{color:#d9cbf2;font-size:15px;line-height:1.6;position:relative;z-index:1;max-width:400px}
.brand-points{margin-top:34px;display:grid;gap:15px;position:relative;z-index:1}
.brand-point{display:flex;gap:11px;align-items:flex-start;font-size:14px;color:#efe8fa}
.brand-point .tick{width:21px;height:21px;border-radius:50%;background:rgba(255,255,255,.18);display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:1px}
.brand-foot{margin-top:auto;font-size:12.5px;color:#b9a5dd;position:relative;z-index:1}
.auth-side{flex:1;display:flex;flex-direction:column;padding:22px 26px}
.auth-top{display:flex;justify-content:flex-end}
.auth-box{width:100%;max-width:400px;margin:auto}
.auth-title{font-size:25px;font-weight:800;margin:0 0 5px}
.auth-sub{color:var(--mut);font-size:14px;margin-bottom:22px}
.auth-err{color:var(--bad);font-size:12.5px;margin-top:5px}
.auth-status{background:#e2f4ec;color:var(--ok);border-radius:10px;padding:10px 13px;font-size:13.5px;margin-bottom:16px}
.auth-link{color:var(--acc);font-weight:600;font-size:13.5px}
.auth-link:hover{text-decoration:underline}
.code-inp{letter-spacing:.45em;font-size:19px;font-weight:700;text-align:center}
.qr-box{display:flex;justify-content:center;padding:14px;background:#fff;border:1px solid var(--line);border-radius:12px}
.secret-code{font-family:ui-monospace,Menlo,Consolas,monospace;background:var(--chip);border-radius:9px;padding:8px 12px;font-size:13.5px;letter-spacing:.12em;text-align:center;word-break:break-all}
/* ---------- register two-step flow (reg-) ---------- */
.auth-box{transition:max-width .3s ease}
.auth-box.wide{max-width:920px}
.reg-steps{display:flex;align-items:flex-start;gap:12px;margin:2px 0 26px}
.reg-step{display:flex;align-items:center;gap:9px;font-size:14px;font-weight:600;color:var(--mut);white-space:nowrap}
.reg-step .reg-dot{width:27px;height:27px;border-radius:50%;border:1.5px solid var(--line);background:#fff;color:var(--mut);display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:700;flex:none}
.reg-step .reg-step-of{display:block;font-size:11px;font-weight:600;letter-spacing:.04em;color:var(--faint-ink);margin-top:1px}
.reg-step.on{color:var(--ink)}
.reg-step.on .reg-dot{background:var(--acc);border-color:var(--acc);color:#fff}
.reg-step.on .reg-step-of{color:var(--acc)}
.reg-step.done{color:var(--acc)}
.reg-step.done .reg-dot{background:var(--acc);border-color:var(--acc);color:#fff}
.reg-step-line{flex:1;height:1.5px;background:var(--line);border-radius:2px;min-width:14px;margin-top:13px}
.reg-step-line.done{background:var(--acc)}
.reg-sec-title{font-size:19px;font-weight:800;margin:0 0 4px;color:var(--ink)}
.reg-sec-sub{color:var(--mut);font-size:13.5px;line-height:1.55;margin-bottom:18px}
.reg-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(248px,1fr));gap:14px}
.reg-pack{text-align:left;background:#fff;border:1px solid #e6ddea;border-radius:14px;padding:20px;display:flex;flex-direction:column;cursor:pointer;color:var(--ink)}
.reg-pack:hover{border-color:#c9b3dd}
.reg-pack:focus-visible{outline:2px solid var(--acc);outline-offset:2px}
.reg-pack.sel{border-color:var(--acc);box-shadow:0 0 0 1px var(--acc),0 10px 30px rgba(65,21,80,.12)}
.reg-pack-name{font-size:15.5px;font-weight:700;display:flex;align-items:flex-start;justify-content:space-between;gap:10px}
.reg-radio{width:20px;height:20px;border-radius:50%;border:1.5px solid #d9cde4;flex:none;display:flex;align-items:center;justify-content:center;margin-top:1px}
.reg-pack.sel .reg-radio{border-color:var(--acc)}
.reg-radio i{width:10px;height:10px;border-radius:50%;background:var(--acc);display:none}
.reg-pack.sel .reg-radio i{display:block}
.reg-pack-price{font-size:29px;font-weight:800;margin:9px 0 2px;line-height:1.1}
.reg-pack-price span{font-size:13.5px;font-weight:500;color:#5d5266}
.reg-pack-line{font-size:14px;margin-top:5px}
.reg-pack-line b{color:var(--acc)}
.reg-pack-note{font-size:12.5px;color:#5d5266;line-height:1.5;margin-top:5px}
.reg-pack-total{margin-top:14px;padding-top:12px;border-top:1px solid #efe9f2;font-size:13px;color:#5d5266;line-height:1.55}
.reg-pack-total b{color:var(--ink);font-size:14.5px}
.reg-pack-btn{margin-top:14px;display:block;text-align:center;padding:10px 12px;border-radius:9px;font-size:14.5px;font-weight:600;border:1px solid var(--acc);color:var(--acc);background:#fff}
.reg-pack.sel .reg-pack-btn{background:var(--acc);color:#fff}
.reg-actions{margin-top:22px}
.reg-summary{border:1px solid #E7DEF0;background:#F6F1FA;border-radius:12px;padding:13px 15px;margin-bottom:18px;display:flex;gap:12px;align-items:flex-start;justify-content:space-between;flex-wrap:wrap}
.reg-change{border:none;background:none;padding:0;cursor:pointer;font:inherit}
@media (max-width:480px){
  .reg-grid{grid-template-columns:1fr}
  .reg-step{font-size:13px;gap:7px}
  .reg-steps{gap:8px}
}
@media (max-width:900px){
  .auth-brand{display:none}
  .auth-side{padding:18px}
}

/* ---------- dark theme ---------- */
:root[data-theme="dark"]{
  --bg:#16101f; --card:#211831; --line:#3a2c50; --ink:#f0eaf8; --mut:#a894c4; --chip:#2e2145;
  --donut-track:#2e2145;
  --acc-fill:#5b2a86; --acc-ink:#c9a7eb; --field-bg:#241839; --field-line:#3a2c50;
  --tgl-bg:#2e2145; --tgl-ink:#d9cdee; --sel-bg:#2a1e40;
  --note-bg:#352a12; --note-line:#7a5a17; --note-ink:#f2b25c;
  --mut-ink:#a894c4; --faint-ink:#8d7ab0; --code-bg:#241839; --code-line:#3a2c50;
  --track-bg:#241839; --track-line:#3a2c50; --card-line:#3a2c50; --dash-line:#4a3566;
  --lock-ink:#f2b25c; --pg-ink:#d9cdee; --fld-line:#3a2c50; --lock-line:#7a5a17;
  --head-ink:#f0eaf8; --sf-line:#3a2c50;
}
:root[data-theme="dark"] .sb{background:#1d1430;border-color:var(--line)}
:root[data-theme="dark"] .topbar{background:#1d1430;border-color:var(--line)}
:root[data-theme="dark"] .sb-search{background:#241839;border-color:var(--line)}
:root[data-theme="dark"] .sb-search kbd{background:#2e2145}
:root[data-theme="dark"] .nav-item{color:#d9cdee}
:root[data-theme="dark"] .nav-item.act{color:#e9defc}
:root[data-theme="dark"] .tb-item{color:#d9cdee}
:root[data-theme="dark"] .icon-btn{color:#d9cdee}
:root[data-theme="dark"] .btn{background:#241839;color:var(--ink)}
:root[data-theme="dark"] .btn.pri{background:var(--acc2);border-color:var(--acc2);color:#fff}
:root[data-theme="dark"] .inp{background:#241839;color:var(--ink);border-color:var(--line)}
:root[data-theme="dark"] label.fl{color:#c4b2e2}
:root[data-theme="dark"] table.tbl th{background:#241839}
:root[data-theme="dark"] table.tbl td{border-color:#2e2145}
:root[data-theme="dark"] .set-menu{background:var(--card)}
:root[data-theme="dark"] .switch{background:#453266}
:root[data-theme="dark"] .switch.on{background:var(--acc2)}
:root[data-theme="dark"] .stat-box{background:#2e2145}
:root[data-theme="dark"] .note-box{background:#2a1e40}
:root[data-theme="dark"] .ask-answer{background:#2a1e40}
:root[data-theme="dark"] .topic-chip{background:#241839;color:#d9cdee}
:root[data-theme="dark"] .notif-item{border-color:#2e2145}
:root[data-theme="dark"] .notif-item:hover{background:#241839}
:root[data-theme="dark"] .notif-item.unread{background:#2a1e40}
:root[data-theme="dark"] .user-menu-item:hover{background:#241839}
:root[data-theme="dark"] .search-item{color:#d9cdee}
:root[data-theme="dark"] .check-row,.conn-row{border-color:#2e2145}
:root[data-theme="dark"] .empty-box{border-color:var(--line)}
:root[data-theme="dark"] .ask-btn{color:#e9defc;border-color:#7a4bb3}
:root[data-theme="dark"] .pill{color:#d9c8f5}
:root[data-theme="dark"] .pill.green{color:#5fd3a5}
:root[data-theme="dark"] .pill.amber{color:#f2b25c}
:root[data-theme="dark"] .pill.red{color:#ff9c9c}
:root[data-theme="dark"] .pill.blue{color:#9db9ff}

/* ---------- dark theme: page sections ----------
   Each page module was ported with its own scoped rules and hardcoded light
   surfaces (#fff cards, #F8F7FB fields, slate text). The shell block above
   never reached them, so in dark mode whole pages stayed white. The rules
   below give every scoped section the same dark surfaces as the shell:
   cards var(--card), fields #241839, tints #2a1e40 / #2e2145, borders
   var(--line), muted text #a894c4, labels #c4b2e2, accent text #c9a7eb,
   primary fills var(--acc2). Light rules are untouched. */
:root[data-theme="dark"] .modal{background:var(--card)}
:root[data-theme="dark"] .prod-cell{background:#241839}
:root[data-theme="dark"] .prod-cell:hover{background:#2a1e40}
:root[data-theme="dark"] .cc-card{background:var(--card)}
:root[data-theme="dark"] .cc-card.sel{background:#2a1e40}
:root[data-theme="dark"] .fld{background:#241839;border-color:var(--line)}
:root[data-theme="dark"] .ptab.act{color:#c9a7eb;border-color:#8d35bd}
:root[data-theme="dark"] .kv{border-color:#2e2145}
:root[data-theme="dark"] .tl-row{border-color:#2e2145}
:root[data-theme="dark"] .alert-red{background:#3a1620;border-color:#6e2434;color:#ff9c9c}

/* dashboard */
:root[data-theme="dark"] .dash-pg .seg-light{background:#241839}
:root[data-theme="dark"] .dash-pg .seg-light button{color:#a894c4}
:root[data-theme="dark"] .dash-pg .seg-light button.on{background:#2a1e40;color:#e9defc}
:root[data-theme="dark"] .dash-pg .seg{background:#241839}
:root[data-theme="dark"] .dash-pg .seg button{color:#a894c4}
:root[data-theme="dark"] .dash-pg .seg button.on{color:#e9defc}
:root[data-theme="dark"] .dash-pg .bar-track{background:#2e2145}
:root[data-theme="dark"] .dash-pg .hm-cell{background:#241839}
:root[data-theme="dark"] .dash-pg .hm-cell.h1{background:#3a2566;color:#d9cdee}
:root[data-theme="dark"] .dash-pg .hm-cell.h2{background:#6a4bc4;color:#fff}
:root[data-theme="dark"] .dash-pg .legend-big.on{background:#2a1e40;border-color:var(--line)}
:root[data-theme="dark"] .dash-pg .dhaka-clock{color:#c9a7eb}
:root[data-theme="dark"] .dash-pg .dhaka-box{border-color:var(--line)}
:root[data-theme="dark"] .dash-pg .today-pill{color:var(--ink);border-color:var(--line)}
:root[data-theme="dark"] .dash-pg .kpi-lbl{color:#a894c4}
:root[data-theme="dark"] .dash-pg .basis-sel{color:var(--ink);border-color:var(--line)}
:root[data-theme="dark"] .dash-pg .funnel-btn{color:#a894c4;border-color:var(--line)}
:root[data-theme="dark"] .dash-pg .ctl-btn{border-color:var(--line)}
:root[data-theme="dark"] .dash-pg .ctl-btn:hover{border-color:#4a3566}
:root[data-theme="dark"] .dash-pg .stuck:hover{border-color:#4a3566}
:root[data-theme="dark"] .dash-pg .pill.grey{background:#2e2145;color:#a894c4}

/* new order form */
:root[data-theme="dark"] .ord-form .card{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .ord-form .seg{background:#241839;border-color:var(--line)}
:root[data-theme="dark"] .ord-form .seg button{color:#a894c4}
:root[data-theme="dark"] .ord-form .seg button.on{background:var(--acc2);color:#fff}
:root[data-theme="dark"] .ord-form .fld{background:#241839;border-color:var(--line)}
:root[data-theme="dark"] .ord-form .fld-l{color:#c4b2e2}
:root[data-theme="dark"] .ord-form .ctl-btn{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .ord-form .ctl-btn:hover{border-color:#4a3566}
:root[data-theme="dark"] .ord-form .opt-tag{color:#8d7ab0}
:root[data-theme="dark"] .ord-form .muted-sm{color:#a894c4}
:root[data-theme="dark"] .ord-form .pop-panel{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .ord-form .tag-cloud span{background:#2e2145;color:var(--ink)}
:root[data-theme="dark"] .ord-form .tag-cloud span:hover{background:#3a2c50}
:root[data-theme="dark"] .ord-form .tag-cloud span.on{background:var(--acc2);color:#fff}
:root[data-theme="dark"] .ord-form .dashed-empty{border-color:#4a3566;color:#a894c4}
:root[data-theme="dark"] .ord-form .sum-row{border-color:#2e2145}
:root[data-theme="dark"] .ord-form .sum-row.total{background:#2a1e40}
:root[data-theme="dark"] .ord-form .sum-row.total span,:root[data-theme="dark"] .ord-form .sum-row.total b{color:#e9defc}
:root[data-theme="dark"] .ord-form .prod-card{background:var(--card);border-color:#2e2145}
:root[data-theme="dark"] .ord-form .prod-card:hover{background:#241839}
:root[data-theme="dark"] .ord-form .pc-name{color:var(--ink)}
:root[data-theme="dark"] .ord-form .prod-card::before{background:#241839;border-color:var(--line);color:#8d7ab0}
:root[data-theme="dark"] .ord-form .qty button{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .ord-form .fav-btn.off{background:#241839;color:#8d7ab0;border-color:var(--line)}
:root[data-theme="dark"] .ord-form .pick-btn{background:#241839;border-color:#4a3566;color:var(--ink)}
:root[data-theme="dark"] .ord-form .ord-row{border-color:#2e2145}
:root[data-theme="dark"] .ord-form .empty-note{color:#a894c4}
:root[data-theme="dark"] .ord-form #ordEmpty{border-color:#4a3566}
:root[data-theme="dark"] .ord-form .btn-primary{background:var(--acc2)}

/* order list */
:root[data-theme="dark"] .ord-list .list-card{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .ord-list .view-tabs{background:#241839;border-color:var(--line)}
:root[data-theme="dark"] .ord-list .view-tabs button{color:#a894c4}
:root[data-theme="dark"] .ord-list .view-tabs button.active{background:var(--acc2);color:#fff}
:root[data-theme="dark"] .ord-list .view-tabs button .cnt{background:#2e2145;color:#a894c4}
:root[data-theme="dark"] .ord-list .view-tabs button.active .cnt{background:rgba(255,255,255,.28);color:#fff}
:root[data-theme="dark"] .ord-list .wol-search{background:#241839;border-color:var(--line);color:#a894c4}
:root[data-theme="dark"] .ord-list .wol-search input{color:var(--ink)}
:root[data-theme="dark"] .ord-list .wol-search input::-moz-placeholder{color:#8d7ab0}
:root[data-theme="dark"] .ord-list .wol-search input::placeholder{color:#8d7ab0}
:root[data-theme="dark"] .ord-list .page-head p{color:#a894c4}
:root[data-theme="dark"] .ord-list .mini-btn{background:#241839;border-color:var(--line);color:#d9cdee}
:root[data-theme="dark"] .ord-list .open-btn{background:#241839;border-color:var(--line);color:#d9cdee}
:root[data-theme="dark"] .ord-list .tag-plus{background:#241839;border-color:var(--line);color:#d9cdee}
:root[data-theme="dark"] .ord-list .ord-tbl th{background:#241839;color:#d9cdee}
:root[data-theme="dark"] .ord-list .ord-tbl th:last-child{background:#241839;border-color:var(--line)}
:root[data-theme="dark"] .ord-list .ord-tbl td{color:var(--ink)}
:root[data-theme="dark"] .ord-list .ord-tbl td:last-child{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .ord-list .ord-tbl tr:hover td{background:#241839}
:root[data-theme="dark"] .ord-list .ord-tbl tr:hover td:last-child{background:#241839}
:root[data-theme="dark"] .ord-list .thumb{background:#2e2145}
:root[data-theme="dark"] .ord-list .open-next{background:var(--acc2)}

/* order detail */
:root[data-theme="dark"] .ord-detail .card{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .ord-detail .fld{background:#241839;border-color:var(--line)}
:root[data-theme="dark"] .ord-detail .fld-l{color:#c4b2e2}
:root[data-theme="dark"] .ord-detail .ctl-btn{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .ord-detail .page-head p{color:#a894c4}
:root[data-theme="dark"] .ord-detail .muted-sm{color:#a894c4}
:root[data-theme="dark"] .ord-detail .sum-row{border-color:#2e2145}
:root[data-theme="dark"] .ord-detail .sum-row span{color:#a894c4}
:root[data-theme="dark"] .ord-detail .sum-row.total{background:#2a1e40}
:root[data-theme="dark"] .ord-detail .sum-row.total span,:root[data-theme="dark"] .ord-detail .sum-row.total b{color:#e9defc}
:root[data-theme="dark"] .ord-detail table.plain th{background:#241839;color:#d9cdee}
:root[data-theme="dark"] .ord-detail table.plain td{border-color:#2e2145}
:root[data-theme="dark"] .ord-detail .btn-primary{background:var(--acc2)}

/* delivery: scan, courier management, ledger, invoice upload */
:root[data-theme="dark"] .scan-pg .ctl-btn,:root[data-theme="dark"] .cm-pg .ctl-btn,:root[data-theme="dark"] .inv-pg .ctl-btn{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .scan-pg .fld,:root[data-theme="dark"] .cm-pg .fld,:root[data-theme="dark"] .inv-pg .fld{background:#241839;border-color:var(--line)}
:root[data-theme="dark"] .scan-pg .fld-l,:root[data-theme="dark"] .cm-pg .fld-l,:root[data-theme="dark"] .inv-pg .fld-l{color:#c4b2e2}
:root[data-theme="dark"] .scan-pg .seg{background:#241839}
:root[data-theme="dark"] .scan-pg .seg button{color:#a894c4}
:root[data-theme="dark"] .scan-pg .seg button.on{background:var(--acc2);color:#fff}
:root[data-theme="dark"] .scan-pg .stat{background:var(--card)}
:root[data-theme="dark"] .scan-pg .stat-l{color:#a894c4}
:root[data-theme="dark"] .scan-pg .stat-ic{background:#2e2145}
:root[data-theme="dark"] .scan-pg .pill-box{background:var(--card);border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .scan-pg .btn-primary,:root[data-theme="dark"] .cm-pg .btn-primary,:root[data-theme="dark"] .inv-pg .btn-primary{background:var(--acc2)}
:root[data-theme="dark"] .cm-pg table.cm-tbl th{background:#241839;color:#d9cdee}
:root[data-theme="dark"] .cm-pg table.cm-tbl td{color:var(--ink);border-color:#2e2145}
:root[data-theme="dark"] .cm-pg table.cm-tbl tr:hover td{background:#241839}
:root[data-theme="dark"] .cm-pg table.cm-tbl th:last-child{background:#241839}
:root[data-theme="dark"] .cm-pg table.cm-tbl td:last-child{background:var(--card)}
:root[data-theme="dark"] .cm-pg table.cm-tbl tr:hover td:last-child{background:#241839}
:root[data-theme="dark"] .cm-pg .mini-btn{background:#241839;border-color:var(--line);color:#d9cdee}
:root[data-theme="dark"] .led-pg .kpi .val{color:var(--ink)}
:root[data-theme="dark"] .led-pg .empty-note{background:#2a1e40}

/* messages */
:root[data-theme="dark"] .msg-pg .ctl-btn{background:#241839;color:#e9defc;border-color:var(--line)}
:root[data-theme="dark"] .msg-pg .ctl-btn.pri{background:var(--acc2);color:#fff;border-color:var(--acc2)}
:root[data-theme="dark"] .msg-pg .kpi .val{color:var(--ink)}

/* finance, hrm, reports: the shared x-* language */
:root[data-theme="dark"] .fin .x-head h3,:root[data-theme="dark"] .hrm .x-head h3,:root[data-theme="dark"] .rep .x-head h3{color:var(--ink)}
:root[data-theme="dark"] .fin .x-head p,:root[data-theme="dark"] .hrm .x-head p,:root[data-theme="dark"] .rep .x-head p{color:#a894c4}
:root[data-theme="dark"] .fin .x-kpi,:root[data-theme="dark"] .hrm .x-kpi,:root[data-theme="dark"] .rep .x-kpi{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .fin .x-kpi b,:root[data-theme="dark"] .hrm .x-kpi b,:root[data-theme="dark"] .rep .x-kpi b{color:var(--ink)}
:root[data-theme="dark"] .fin .x-kpi span,:root[data-theme="dark"] .hrm .x-kpi span,:root[data-theme="dark"] .rep .x-kpi span{color:#a894c4}
:root[data-theme="dark"] .fin .x-kpi.purple b,:root[data-theme="dark"] .hrm .x-kpi.purple b,:root[data-theme="dark"] .rep .x-kpi.purple b{color:#c9a7eb}
:root[data-theme="dark"] .fin .x-card,:root[data-theme="dark"] .hrm .x-card{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .fin .x-card h4,:root[data-theme="dark"] .hrm .x-card h4{color:var(--ink)}
:root[data-theme="dark"] .fin .x-table,:root[data-theme="dark"] .hrm .x-table,:root[data-theme="dark"] .rep .x-table{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .fin .x-table th,:root[data-theme="dark"] .hrm .x-table th,:root[data-theme="dark"] .rep .x-table th{background:#241839;color:#a894c4;border-color:#2e2145}
:root[data-theme="dark"] .fin .x-table td,:root[data-theme="dark"] .hrm .x-table td,:root[data-theme="dark"] .rep .x-table td{border-color:#2e2145}
:root[data-theme="dark"] .fin .x-note,:root[data-theme="dark"] .hrm .x-note,:root[data-theme="dark"] .rep .x-note{color:#8d7ab0}
:root[data-theme="dark"] .fin .bridge .bstep{background:#241839;border-color:var(--line)}
:root[data-theme="dark"] .fin .bridge .bstep b{color:var(--ink)}
:root[data-theme="dark"] .fin .bridge .bstep span{color:#a894c4}
:root[data-theme="dark"] .fin .bridge .barrow{color:#8d7ab0}
:root[data-theme="dark"] .fin .fin-actions{background:rgba(33,24,49,.88)}
:root[data-theme="dark"] .fin .cat-chips button{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .fin .cat-chips button.on{background:var(--acc2);color:#fff;border-color:var(--acc2)}
:root[data-theme="dark"] .hrm .tabs a,:root[data-theme="dark"] .hrm .tabs button{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .hrm .tabs a.on,:root[data-theme="dark"] .hrm .tabs button.on{background:var(--acc2);color:#fff;border-color:var(--acc2)}
:root[data-theme="dark"] .hrm .daycard .nums b{color:var(--ink)}
:root[data-theme="dark"] .hrm .daycard .nums span{color:#a894c4}
:root[data-theme="dark"] .hrm .btn-mini{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .hrm .btn-mini:hover{border-color:#8d35bd;color:#c9a7eb}
:root[data-theme="dark"] .hrm .btn-g{background:#241839;color:var(--ink);border-color:var(--line)}
:root[data-theme="dark"] .hrm .btn-g:hover{border-color:#8d35bd;color:#c9a7eb}
:root[data-theme="dark"] .hrm .btn-p{background:var(--acc2)}
:root[data-theme="dark"] .fin .btn-p{background:var(--acc2)}
:root[data-theme="dark"] .fin .btn-s{background:#241839;color:#e9defc;border-color:var(--line)}
:root[data-theme="dark"] .hrm .switch-row{border-color:#2e2145}
:root[data-theme="dark"] .rep .btn-s{background:#241839;color:#e9defc;border-color:var(--line)}

/* marketing + sales growth */
:root[data-theme="dark"] .mkt .mk-kpi{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .mkt .mk-kpi b{color:var(--ink)}
:root[data-theme="dark"] .mkt .mk-kpi span{color:#a894c4}
:root[data-theme="dark"] .mkt .mk-group{color:#c9a7eb}
:root[data-theme="dark"] .mkt .flow-card{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .mkt .flow-title{color:var(--ink)}
:root[data-theme="dark"] .mkt .flow-when{color:#a894c4}
:root[data-theme="dark"] .mkt .flow-tpl{color:#c4b2e2;background:#241839;border-color:#4a3566}
:root[data-theme="dark"] .mkt .flow-time{color:#a894c4}
:root[data-theme="dark"] .mkt .flow-time .ft-in{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .mkt .flow-time .ft-lab{color:#c9a7eb}
:root[data-theme="dark"] .mkt .flow-runs{color:#8d7ab0}
:root[data-theme="dark"] .mkt .tpl-row{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .mkt .tpl-name{color:var(--ink)}
:root[data-theme="dark"] .mkt .tpl-text{color:#c4b2e2}
:root[data-theme="dark"] .mkt .tpl-used{color:#8d7ab0}
:root[data-theme="dark"] .mkt .step-card{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .mkt .step-title{color:#c9a7eb}
:root[data-theme="dark"] .mkt .aud-chip{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .mkt .aud-chip.sel{border-color:#8d35bd;background:#2a1e40;color:#e9defc}
:root[data-theme="dark"] .mkt .mk-modal-box{background:var(--card)}
:root[data-theme="dark"] .mkt .mk-modal-box textarea,:root[data-theme="dark"] .mkt .mk-modal-box input[type=text]{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .mkt table.mk-table{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .mkt table.mk-table th{background:#241839;color:#a894c4;border-color:#2e2145}
:root[data-theme="dark"] .mkt table.mk-table td{border-color:#2e2145}
:root[data-theme="dark"] .mkt .btn-s{background:#241839;color:#e9defc;border-color:var(--line)}
:root[data-theme="dark"] .mkt .btn-p{background:var(--acc2)}
:root[data-theme="dark"] .mkt .gw-card{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .mkt .gw-h{color:var(--ink)}
:root[data-theme="dark"] .mkt .gw-sub{color:#a894c4}
:root[data-theme="dark"] .mkt .gw-prev{color:#8d7ab0}
:root[data-theme="dark"] .mkt .gw-note{background:#352a12;color:#f2b25c;border-color:#7a5a17}
:root[data-theme="dark"] .mkt .gw-stage:hover{background:#241839}
:root[data-theme="dark"] .mkt .gw-stage.on{border-color:#8d35bd;background:#2a1e40}
:root[data-theme="dark"] .mkt .gw-stage-name b{color:var(--ink)}
:root[data-theme="dark"] .mkt .gw-stage-name small{color:#a894c4}
:root[data-theme="dark"] .mkt .gw-bar{background:var(--acc2)}
:root[data-theme="dark"] .mkt .gw-def{background:#241839;color:#c4b2e2}
:root[data-theme="dark"] .mkt .gw-task{border-color:var(--line)}
:root[data-theme="dark"] .mkt .gw-pill{background:#2e2145;color:#a894c4}
:root[data-theme="dark"] .mkt .gw-done-row{border-color:var(--line)}
:root[data-theme="dark"] .mkt .gw-stuckbar{background:#2e2145}
:root[data-theme="dark"] .mkt .gw-legend{color:#c4b2e2}
:root[data-theme="dark"] .mkt .gw-drawer{background:#1d1430}
:root[data-theme="dark"] .mkt .gw-cu{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .mkt .gw-why{background:#241839;color:#a894c4}
:root[data-theme="dark"] .gw-toast{background:#3a2c50}

/* work inbox */
:root[data-theme="dark"] .wi .wi-kpi{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .wi .wi-kpi b{color:var(--ink)}
:root[data-theme="dark"] .wi .wi-kpi span{color:#a894c4}
:root[data-theme="dark"] .wi .wi-tools input[type=text],:root[data-theme="dark"] .wi .wi-tools select{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .wi .tk{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .wi .tk-title{color:var(--ink)}
:root[data-theme="dark"] .wi .tk-meta{color:#a894c4}
:root[data-theme="dark"] .wi .tk-cap{color:#8d7ab0}
:root[data-theme="dark"] .wi .btn-p{background:var(--acc2)}
:root[data-theme="dark"] .wi .btn-s{background:#241839;color:#e9defc;border-color:var(--line)}
:root[data-theme="dark"] .wi .rule-group{color:#c9a7eb}
:root[data-theme="dark"] .wi .rule-row{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .wi .rule-name{color:var(--ink)}
:root[data-theme="dark"] .wi .rule-desc{color:#8d7ab0}
:root[data-theme="dark"] .wi .rule-fld{color:#a894c4}
:root[data-theme="dark"] .wi .rule-fld input,:root[data-theme="dark"] .wi .rule-fld select{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .wi .wi-modal-box{background:var(--card)}
:root[data-theme="dark"] .wi .wi-modal-box textarea,:root[data-theme="dark"] .wi .wi-modal-box input[type=text],:root[data-theme="dark"] .wi .wi-modal-box select{background:#241839;border-color:var(--line);color:var(--ink)}
:root[data-theme="dark"] .wi table.wi-table{background:var(--card);border-color:var(--line)}
:root[data-theme="dark"] .wi table.wi-table th{background:#241839;color:#a894c4;border-color:#2e2145}
:root[data-theme="dark"] .wi table.wi-table td{border-color:#2e2145}
:root[data-theme="dark"] .wi .pool-box{background:#352a12;border-color:#7a5a17}

/* purchase */
:root[data-theme="dark"] .pur .seg{background:#241839}
:root[data-theme="dark"] .pur .seg button.on{background:var(--card);color:#e9defc}
:root[data-theme="dark"] .pur .pick-row{border-color:#2e2145}
:root[data-theme="dark"] .pur .pick-row:hover{background:#241839}
:root[data-theme="dark"] .pur .pick-img{background:#2e2145}
:root[data-theme="dark"] .pur .ava{background:#2e2145;color:#c9a7eb}

/* inventory (.invx): remap its own v2 variables + the gray/primary utilities */
:root[data-theme="dark"] .invx{--v2-accent:#8d35bd;--v2-accent-hover:#a04fd6;--v2-accent-bg:#2a1e40;--v2-accent-bg-strong:#33234d;--v2-accent-border:#4a3566;--v2-page-bg:#16101f;--v2-card-bg:#211831;--v2-card-border:#3a2c50;--v2-text:#f0eaf8;--v2-text-muted:#a894c4;--v2-text-section:#8d7ab0;--v2-sidebar-bg:#1d1430;--v2-sidebar-border:#3a2c50;--v2-hover-bg:#241839;--v2-menu-open-bg:#2a1e40;--v2-sidebar-upgrade-bg:linear-gradient(135deg,#241839 0%,#2a1e40 100%);--v2-sidebar-upgrade-border:#3a2c50}
:root[data-theme="dark"] .invx .bg-white{background-color:var(--card)}
:root[data-theme="dark"] .invx .bg-gray-50{background-color:#241839}
:root[data-theme="dark"] .invx .bg-gray-100{background-color:#2a1e40}
:root[data-theme="dark"] .invx .text-primary{color:#c9a7eb}
:root[data-theme="dark"] .invx .text-gray-900{color:var(--ink)}
:root[data-theme="dark"] .invx .text-gray-800{color:var(--ink)}
:root[data-theme="dark"] .invx .text-gray-700{color:#d9cdee}
:root[data-theme="dark"] .invx .text-gray-600{color:#a894c4}
:root[data-theme="dark"] .invx .text-gray-500{color:#a894c4}
:root[data-theme="dark"] .invx .text-gray-400{color:#8d7ab0}
:root[data-theme="dark"] .invx .border-gray-200{border-color:var(--line)}
:root[data-theme="dark"] .invx .border-gray-100{border-color:#2e2145}
:root[data-theme="dark"] .invx .border-gray-300{border-color:#4a3566}
:root[data-theme="dark"] .invx .hover\:bg-white:hover{background-color:#241839}

/* storefront page builder editor (.ed-*): its embedded styles hardcode
   white rows, fields and popovers, so the whole workspace stayed white
   in dark mode. Same surfaces as the shell: fields #241839, hover tint
   #2a1e40, borders var(--line), warning via the --note-* vars, error via
   the .alert-red tints, ok via the dark green pill text on a deep tint.
   The preview iframe is NOT remapped: it renders the public page, which
   is a light page by design. Light rules are untouched. */
:root[data-theme="dark"] .ed-ib{background:#241839;color:var(--ink)}
:root[data-theme="dark"] .ed-row{background:#241839}
:root[data-theme="dark"] .ed-row.sel{background:var(--chip)}
:root[data-theme="dark"] .ed-eye:hover{background:#2a1e40}
:root[data-theme="dark"] .ed-add{border-color:#4a3566;color:#c9a7eb}
:root[data-theme="dark"] .ed-pop{background:#241839}
:root[data-theme="dark"] .ed-tabs button.on{color:#c9a7eb;border-color:#8d35bd}
:root[data-theme="dark"] .ed-fld{background:#241839;border-color:var(--line)}
:root[data-theme="dark"] .ed-colorpick{background:#241839}
:root[data-theme="dark"] .ed-qa{background:#241839}
:root[data-theme="dark"] .ed-ck.w{background:var(--note-bg);color:var(--note-ink)}
:root[data-theme="dark"] .ed-ck.e{background:#3a1620;color:#ff9c9c}
:root[data-theme="dark"] .ed-ck.ok{background:#173527;color:#5fd3a5}
:root[data-theme="dark"] .ed-locknote{background:#173527;color:#5fd3a5}
:root[data-theme="dark"] .ed-qa-rm,:root[data-theme="dark"] .ed-rm{color:#ff9c9c;border-color:#6e2434}
:root[data-theme="dark"] .ed-frame{background:var(--card)}
:root[data-theme="dark"] .ed-chrome{background:#241839}
:root[data-theme="dark"] .ed-url{background:var(--card);color:#a894c4}
:root[data-theme="dark"] .ed-bottombar{background:var(--card)}
:root[data-theme="dark"] .ed-bottombar button{background:#241839;color:var(--ink)}

/* ---------- orders ---------- */
.tbl-wrap{overflow-x:auto}
.ord-tbl td{vertical-align:top}
.mini-link{font-size:12.5px;font-weight:600;color:var(--acc2);cursor:pointer;background:none;border:none;padding:0}
.mini-link:hover{text-decoration:underline}
.ord-grid{display:grid;grid-template-columns:380px 1fr;gap:16px;align-items:start}
.kv{display:flex;justify-content:space-between;gap:14px;padding:7px 0;border-bottom:1px solid #f0eaf7;font-size:13.5px}
.kv:last-child{border-bottom:none}
.kv span{color:var(--mut)}
.kv.big{font-size:15px}
.totals{margin-top:12px;border-top:1px solid var(--line);padding-top:6px}
.alert-red{background:#fdeaea;border:1px solid #f0caca;color:#8c1d1d;border-radius:var(--rad);padding:14px 16px;margin-bottom:16px}
.timeline{margin-top:6px}
.tl-row{display:flex;gap:10px;align-items:flex-start;padding:8px 0;border-bottom:1px solid #f0eaf7;font-size:13.5px}
.tl-row:last-child{border-bottom:none}
.tl-dot{width:9px;height:9px;border-radius:50%;background:var(--acc2);margin-top:5px;flex-shrink:0}
.tl-dot.sms{background:var(--ok)}
.tl-dot.note{background:var(--warn)}
.modal{background:#fff;border-radius:16px;padding:22px;max-width:480px;width:calc(100% - 32px);max-height:88vh;overflow-y:auto}
.prod-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin-top:12px}
.ord-grid.layout-full,.ord-grid.layout-classic{grid-template-columns:1fr}
.layout-classic .calc-card .band-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:0 20px}
.prod-cell{border:1px solid var(--line);border-radius:11px;padding:10px 12px;text-align:left;background:#fff}
.prod-cell:hover{border-color:var(--acc2);background:#fbf9fd}
.invoice-page{max-width:820px;margin:0 auto;padding:26px 18px 50px}
.invoice-sheet{background:#fff;border:1px solid var(--line);border-radius:14px;padding:30px 34px}
.invoice-sheet.a5{max-width:560px;margin:0 auto}
.inv-head{display:flex;justify-content:space-between;gap:16px;border-bottom:2px solid var(--acc);padding-bottom:14px;margin-bottom:16px}
.inv-sec{margin-bottom:16px}
@media print{
  body{background:#fff}
  .no-print{display:none !important}
  .invoice-page{padding:0}
  .invoice-sheet{border:none;border-radius:0}
}

/* ---------- mobile (responsive shell — design unchanged, layout adapts) ---------- */
.burger{display:none}
@media (max-width:1024px){
  .burger{display:flex}
  .sb{position:fixed;left:0;top:0;z-index:80;height:100dvh;transform:translateX(-106%);transition:transform .22s ease;box-shadow:0 0 44px rgba(34,16,60,.25)}
  .sb.open{transform:none}
  .sb-overlay{position:fixed;inset:0;background:rgba(24,10,38,.42);z-index:70}
  .content{padding:16px 14px 34px}
  .ord-grid{grid-template-columns:1fr}
  .set-wrap{flex-direction:column}
  .set-menu{width:100%;position:static}
  /* definite width stops wide inner content (staff table, permission matrix)
     from stretching the settings body past the phone; it scrolls in its card */
  .set-body{flex:none;width:100%;min-width:0}
  .topbar{padding:0 10px}
  .ask-btn{padding:6px 10px}
}
@media (max-width:640px){
  .page-head{flex-direction:column;align-items:stretch}
  .page-head .flex{flex-wrap:wrap}
  .flex .flex{flex-wrap:wrap}

  .tb-hide-sm{display:none}
  /* topbar compaction so the right cluster fits small screens */
  .topbar{padding:0 8px;gap:4px}
  .tb-right{gap:4px;min-width:0}
  /* wide desktop rows stack/wrap so nothing pushes the page sideways */
  .conn-row{flex-wrap:wrap}
  .conn-row>div{flex:1 1 100% !important}
  .fld-grid2{grid-template-columns:1fr !important}
  .fld-grid3{grid-template-columns:1fr !important}
  .parcels-filter-row>.fld-l{flex:1 1 150px !important}
  .set-home-grid{grid-template-columns:1fr !important}
  .tb-right > a.icon-btn{display:none}
  /* the Ask pill leaves the phone topbar entirely (Hunt W W12): its
     Bangla label is long, and the full right cluster (language switch,
     Ask, notifications, theme, avatar) overflowed a 390px screen by
     40px, pushing the avatar off-canvas. Ask stays on wider screens. */
  .ask-btn{display:none}
  /* 36px thumb height (was 26px) */
  .lang-switch button{padding:4px 8px;font-size:12px;min-height:36px}
  /* inventory tab strip: wrap into rows instead of slicing the third tab
     mid-word at the card edge; product codes never break mid-token */
  .invx div[role="tablist"]{flex-wrap:wrap;overflow-x:visible}
  .invx .inv-sku{white-space:nowrap}
  /* storefront My Pages: the empty-state text is centred across the 720px
     table, off-screen on a phone; pin it to the visible left edge */
  .sf-pages-empty{text-align:left !important}
  /* purchase PageHead: title takes its own full row, actions wrap under it
     instead of squeezing the title into ~40% and staggering beside it */
  .pur-head{flex-wrap:wrap}
  .pur-head .page-h{flex:1 1 100%}
  .icon-btn{width:32px;height:32px}
  .kpis{grid-template-columns:1fr 1fr}
  /* the bell is not the last topbar item, so right:0 anchoring pushed the
     panel off the left edge; pin it to the viewport instead */
  .notif-panel{position:fixed;top:60px;right:10px;width:min(360px,calc(100vw - 20px))}
  .page-h{font-size:20px}
  .modal{padding:18px}
  .inv-head{flex-direction:column}
  .invoice-sheet{padding:20px 16px}
}
@media (max-width:860px){
  .auth-wrap{flex-direction:column}
  .auth-brand{width:100%;max-width:none;padding:26px 24px}
  .auth-brand h1{font-size:24px;margin:22px 0 10px}
}

/* ---- M3 Delivery ---- */
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.grid3{display:grid;grid-template-columns:repeat(3,1fr);gap:16px}
.cc-grid{display:grid;gap:10px;margin-top:6px}
.cc-card{display:flex;flex-direction:column;align-items:flex-start;gap:3px;text-align:left;border:1.5px solid var(--line);border-radius:12px;padding:13px 15px;background:#fff;cursor:pointer;width:100%}
.cc-card:hover{border-color:var(--acc)}
.cc-card.sel{border-color:var(--acc);background:#f6f1fb;box-shadow:0 0 0 1px var(--acc)}
.cc-card.off{cursor:default;opacity:.8}
.cc-card.off:hover{border-color:var(--line)}
.cc-name{font-weight:700;font-size:15px;display:flex;align-items:center}
.slip-page{max-width:640px;margin:0 auto;padding:26px 18px 50px}
.slip-sheet{background:#fff;border:1.5px solid var(--line);border-radius:14px;padding:26px}
.slip-cn{font-size:30px;font-weight:800;letter-spacing:.06em}
.slip-cod{font-size:24px;font-weight:800;color:var(--acc)}
.slip-bars{display:flex;gap:2px;align-items:flex-end;height:44px;margin:10px 0}
.slip-bars i{display:block;background:var(--ink);width:3px}
@media print{
  .slip-page{padding:0}
  .slip-sheet{border:none}
}

/* ---------- print paper sizes (owner 2026-12-10) ----------
   One invoice does not fit every printer: A4/A5 lasers, small
   thermal labels and 80/58mm rolls all need their own page size.
   Named @page rules do that - the sheet's sz-* class picks the
   page, so the browser hands the printer the real paper size,
   and the sheet itself is laid out at that width on screen too. */
@page pg-a4{size:A4;margin:10mm}
@page pg-a5{size:A5;margin:8mm}
@page pg-thermal{size:114mm 89mm;margin:4mm}
@page pg-label{size:100mm 150mm;margin:4mm}
@page pg-t80{size:80mm 297mm;margin:3mm}
@page pg-t58{size:58mm 297mm;margin:2mm}
.invoice-sheet.sz-a4{page:pg-a4}
.invoice-sheet.sz-a5{page:pg-a5;max-width:560px;margin:0 auto}
.invoice-sheet.sz-thermal{page:pg-thermal;max-width:104mm;margin:0 auto;padding:14px 12px;font-size:12.5px}
.invoice-sheet.sz-t80{page:pg-t80;max-width:74mm;margin:0 auto;padding:12px 10px;font-size:12.5px}
.invoice-sheet.sz-t58{page:pg-t58;max-width:54mm;margin:0 auto;padding:10px 8px;font-size:11.5px}
.invoice-sheet.sz-thermal .inv-head,.invoice-sheet.sz-t80 .inv-head,.invoice-sheet.sz-t58 .inv-head{flex-direction:column;gap:6px}
.invoice-sheet.sz-t58 .tbl th,.invoice-sheet.sz-t58 .tbl td{padding:4px 3px;font-size:11px}
.slip-sheet.sz-a4{page:pg-a4}
.slip-sheet.sz-a5{page:pg-a5;max-width:560px;margin:0 auto}
.slip-sheet.sz-label{page:pg-label;max-width:92mm;margin:0 auto;padding:16px 14px}
.slip-sheet.sz-t80{page:pg-t80;max-width:74mm;margin:0 auto;padding:12px 10px;font-size:12.5px}
.slip-sheet.sz-t80 .grid2{grid-template-columns:1fr}
.slip-sheet.sz-t80 .slip-cn{font-size:22px}
@media print{
  .invoice-page,.slip-page{max-width:none}
}
@media (max-width:1024px){
  .grid2,.grid3{grid-template-columns:1fr}
}

/* ===== New Order form — the prototype's page, class for class =====
   Values copied from the prototype orders.html #page-new-order block so the
   built page is the prototype's page; scoped under .ord-form. */
.ord-form{max-width:1400px;margin-left:auto;margin-right:auto}
.ord-form .ord-grid{display:grid;grid-template-columns:minmax(0,1fr) clamp(16rem,25%,28rem);gap:16px;align-items:start}
.ord-form .ord-grid.layout-full,.ord-form .ord-grid.layout-classic{grid-template-columns:1fr}
.ord-form .pick-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.4fr);gap:16px;margin-top:16px}
.ord-form .pay-grid{display:grid;grid-template-columns:1fr 2fr;gap:16px;margin-top:16px}
.ord-form .pick-search{display:grid;grid-template-columns:1fr 1fr auto;gap:10px;margin:12px 0;align-items:end}
.ord-form .card{background:#fff;border:1px solid #EEF2F7;border-radius:16px;padding:20px;box-shadow:0 1px 2px rgba(17,24,39,.04),0 1px 3px rgba(17,24,39,.06)}
.ord-form .seg{display:inline-flex;background:#F8F7FB;border:1px solid #EEF2F7;border-radius:8px;padding:4px;gap:2px}
.ord-form .seg button{padding:6px 12px;font-size:12px;font-weight:500;border-radius:6px;color:#64748B;background:transparent;border:none;cursor:pointer;font-family:inherit}
.ord-form .seg button.on{background:#411550;color:#fff;box-shadow:0 1px 2px rgba(17,24,39,.15)}
.ord-form .fld-l{display:block;font-size:12px;font-weight:600;color:#64748B}
.ord-form .fld{display:block;width:100%;height:40px;border-radius:6px;font-size:14px;border:1px solid #ECE8F0;background:#F8F7FB;padding:0 12px;margin-top:6px;font-family:inherit;color:var(--ink)}
.ord-form textarea.fld{height:auto;padding:8px 12px}
.ord-form .fld:disabled{opacity:.55}
.ord-form .ctl-btn{background:#fff;border:1px solid #E5E7EB;border-radius:8px;padding:7px 12px;font-size:13px;font-weight:600;color:#374151;cursor:pointer;display:inline-flex;align-items:center;gap:6px;font-family:inherit}
.ord-form .ctl-btn:hover{border-color:#D8CFE4}
.ord-form .opt-tag{font-size:10px;letter-spacing:.08em;color:#94A3B8;font-weight:700}
.ord-form .muted-sm{font-size:12px;color:#64748B}
.ord-form .pop-panel{border:1px solid #e8e3f1;border-radius:14px;padding:18px;margin-top:14px;background:#fff;box-shadow:0 6px 18px rgba(61,10,87,.05)}
.ord-form .tag-cloud{display:flex;gap:6px;flex-wrap:wrap}
.ord-form .tag-cloud span{background:#F1F5F9;border-radius:99px;padding:4px 10px;font-size:12px;cursor:pointer}
.ord-form .tag-cloud span:hover{background:#F4EDF7}
.ord-form .tag-cloud span.on{background:#411550;color:#fff}
.ord-form .dashed-empty{border:1.5px dashed #d9d3e6;border-radius:14px;padding:38px 20px;text-align:center;color:#64748B;cursor:pointer}
.ord-form .sum-row{display:flex;justify-content:space-between;align-items:center;font-size:13.5px;padding:7px 0;border-bottom:1px solid #f3f4f6;gap:14px}
.ord-form .sum-row .grn{color:#009966;font-weight:600}
.ord-form .sum-row.grand span{font-weight:600}
.ord-form .sum-row.grand b{font-weight:700}
.ord-form .sum-row.total{background:#F4EDF7;border-radius:8px;padding:10px 12px;border-bottom:none;margin-top:4px}
.ord-form .sum-row.total span{color:#411550;font-weight:600}
.ord-form .sum-row.total b{color:#411550;font-size:16px;font-weight:700}
.ord-form .btn-primary{background:#411550;color:#fff;border:none;border-radius:8px;padding:11px 20px;font-size:14px;font-weight:600;cursor:pointer;font-family:inherit}
.ord-form .btn-primary:disabled{opacity:.55;cursor:not-allowed}
.ord-form .empty-note{font-size:12.5px;color:#64748B;background:transparent;border-radius:8px;padding:10px 12px}
.ord-form #ordEmpty{border:1.5px dashed #D8CFE4;border-radius:10px;padding:18px;text-align:center}
.ord-form .prod-list{display:grid;grid-template-columns:1fr;gap:0}
.ord-form .prod-card{display:block;width:100%;text-align:left;background:#fff;border:none;border-bottom:1px solid #EEF2F7;padding:22px 30px 22px 104px;cursor:pointer;position:relative;border-radius:0;font-family:inherit}
.ord-form .prod-card:hover{background:#F8F7FB}
.ord-form .prod-card:disabled{opacity:.45;cursor:not-allowed}
.ord-form .pc-name{font-size:13.5px;font-weight:500;color:#111827;display:block}
.ord-form .prod-card .muted-sm{display:block;font-size:12px}
.ord-form .prod-card::before{content:'No Image';position:absolute;left:4px;top:50%;transform:translateY(-50%);width:85px;height:85px;border:1px solid #EEF2F7;border-radius:8px;color:#94A3B8;font-size:11px;display:flex;align-items:center;justify-content:center;background:#F8F7FB}
.ord-form .prod-card .pc-photo{position:absolute;left:4px;top:50%;transform:translateY(-50%);width:85px;height:85px;border:1px solid #EEF2F7;border-radius:8px;-o-object-fit:cover;object-fit:cover;background:#F8F7FB}
.ord-form .prod-card::after{content:'';position:absolute;right:8px;top:16px;width:20px;height:20px;background:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%23FFB900' stroke='none' stroke-width='2'%3E%3Cpolygon points='12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26'/%3E%3C/svg%3E") no-repeat center/contain}
.ord-form .pc-fav{font-size:11px;color:#94A3B8;display:block;background:none;border:none;padding:0;cursor:pointer;font-family:inherit;text-align:left}
.ord-form .ord-row{display:flex;align-items:center;gap:16px;padding:11px 0;border-bottom:1px solid #f3f4f6;flex-wrap:wrap}
.ord-form .qty{display:inline-flex;align-items:center;gap:9px;margin-left:auto;font-size:13px}
.ord-form .qty button{width:26px;height:26px;border-radius:7px;border:1px solid #E5E7EB;background:#fff;cursor:pointer;font-size:15px;line-height:1}
.ord-form .fav-btn{width:40px;height:40px;border-radius:8px;background:#FFB900;border:1px solid #FFB900;color:#FFFBEB;font-size:17px;cursor:pointer;flex-shrink:0}
.ord-form .fav-btn.off{background:#fff;color:#94A3B8;border-color:#E5E7EB}
.ord-form .pick-btn{background:#F8F7FB;border:1px solid #E8D8EF;border-radius:8px;padding:7px 12px;font-size:13px;font-weight:600;color:#374151;cursor:pointer;display:inline-flex;align-items:center;gap:5px;font-family:inherit}
@media (max-width:1024px){
  .ord-form .ord-grid{grid-template-columns:1fr}
}
@media (max-width:900px){
  /* picker and ordered panels stack full-width like the New Purchase picker */
  .ord-form .pick-grid{grid-template-columns:1fr}
}
@media (max-width:640px){
  .ord-form .pay-grid{grid-template-columns:1fr}
  /* Code field full row, Name field shares its row with the star button */
  .ord-form .pick-search{display:flex;flex-wrap:wrap}
  .ord-form .pick-search .fld-l{flex:1 1 100%}
  .ord-form .pick-search .fld-l + .fld-l{flex:1 1 calc(100% - 50px)}
}

/* ===== Order List — the prototype's page, copied from orders.html ===== */
.ord-list .page-head{display:flex;align-items:flex-start;gap:14px;margin-bottom:16px;flex-wrap:wrap}
.ord-list .page-head h1{font-size:24px;font-weight:700}
.ord-list .page-head p{color:#64748B;font-size:13px;margin-top:3px}
.ord-list .wol-search{display:inline-flex;align-items:center;gap:8px;background:#F8F7FB;border:1px solid #E5E7EB;border-radius:8px;height:44px;padding:0 10px;width:300px;color:#64748B}
.ord-list .wol-search input{background:transparent;border:none;outline:none;font-size:14px;width:100%;color:#111827;font-family:inherit}
.ord-list .wol-search input::-moz-placeholder{color:#64748B}
.ord-list .wol-search input::placeholder{color:#64748B}
.ord-list .open-next{background:#411550;color:#fff;border:none;padding:12px 22px;font-size:14.5px;border-radius:12px;font-weight:600;cursor:pointer;font-family:inherit}
.ord-list .open-next:disabled{opacity:.55;cursor:not-allowed}
.ord-list .view-tabs{display:flex;gap:6px;background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:5px;width:-moz-max-content;width:max-content;max-width:100%;margin-bottom:20px;flex-wrap:wrap}
.ord-list .view-tabs button{border:none;background:transparent;padding:8px 16px;border-radius:8px;font-size:13.5px;font-weight:600;color:#64748B;cursor:pointer;font-family:inherit}
.ord-list .view-tabs button.active{background:#411550;color:#fff}
.ord-list .view-tabs button .cnt{background:#F1F5F9;color:#64748B;border-radius:999px;padding:0 7px;font-size:11.5px;font-weight:700;margin-left:3px;display:inline-flex;align-items:center;height:18px}
.ord-list .view-tabs button.active .cnt{background:rgba(255,255,255,.28);color:#fff}
.ord-list .mini-btn{width:24px;height:24px;border:1px solid #E5E7EB;background:#fff;border-radius:6px;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;color:#42174F;padding:0;flex-shrink:0}
.ord-list .open-btn{background:#fff;border:1px solid #E5E7EB;border-radius:999px;height:26px;width:85px;justify-content:center;padding:0 8px;font-size:13px;font-weight:500;color:#42174F;display:inline-flex;align-items:center;gap:5px;cursor:pointer;white-space:nowrap;text-decoration:none}
.ord-list .icon-btns{display:inline-flex;gap:4px;vertical-align:middle;margin-left:6px}
.ord-list .list-card{background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:6px 10px 10px;box-shadow:0 1px 2px rgba(17,24,39,.03)}
.ord-list table.ord-tbl{table-layout:fixed;width:100%;min-width:1060px}
.ord-list .ord-tbl th{background:#E8E3EA;color:#411550;text-transform:none;letter-spacing:0;font-size:13px;font-weight:600;padding:13px 8px;white-space:normal;text-align:left}
.ord-list .ord-tbl td{padding:14px 8px;vertical-align:top;font-size:12.5px;color:#111827}
.ord-list .ord-tbl .addr{display:block;max-width:230px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ord-list .ord-tbl .site-cell{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;line-height:1.35;font-size:11.5px;overflow-wrap:break-word}
.ord-list .ord-tbl td{padding:9px 6px}
.status-select{font-size:12px;font-weight:700;border:1px solid transparent;border-radius:20px;padding:3px 22px 3px 10px;background:var(--chip);color:var(--acc);cursor:pointer;max-width:100%}
.status-select.green{background:#e2f4ec;color:var(--ok)}
.status-select.amber{background:#fdf0dc;color:var(--warn)}
.status-select.red{background:#fdeaea;color:var(--bad)}
.status-select.blue{background:#e3ecfd;color:#2b50c8}
.status-select:disabled{cursor:default;opacity:.85}
.ord-list .ord-tbl th{padding:9px 6px}
.ord-list .ord-tbl .iname{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.ord-list .ord-tbl th:last-child,.ord-list .ord-tbl td:last-child{position:sticky;right:0;z-index:2}
.ord-list .ord-tbl th:last-child{background:#E8E3EA;border-left:1px solid #D9D2E0;box-shadow:-8px 0 10px -8px rgba(65,21,80,.35)}
.ord-list .ord-tbl td:last-child{background:#fff;border-left:1px solid #EDE8F2;box-shadow:-8px 0 10px -8px rgba(65,21,80,.22)}
.ord-list .ord-tbl tr:hover td:last-child{background:#F7F2F8}
.ord-list .ord-m-total{display:none}
@media (max-width:640px){
  /* phone: EVERY column stays (owner rule 2026-12-02 - hiding the
     Auto Call column read as "the column is missing"). The table
     keeps its desktop min-width and scrolls sideways inside
     .tbl-wrap; Actions stays sticky on the right. */
  .ord-list .ord-tbl th,.ord-list .ord-tbl td{padding:10px 6px}
  .ord-list .ord-m-total{display:block;font-weight:700;font-size:12.5px;margin-top:2px}
  .ord-list .ord-tbl .pill{font-size:11px;padding:2px 7px}
  .ord-list .ord-tbl td:last-child .mini-btn{display:none}
  .ord-list .ord-tbl .open-btn{width:auto;padding:0 10px}
  .ord-list .ord-tbl th:last-child,.ord-list .ord-tbl td:last-child{box-shadow:none}
}
@media (max-width:820px){
  /* phone/tablet: NO sticky edge columns on the orders table - the
     sticky Actions column sat on top of the Customer column and hid
     phone numbers mid-digit, which read as a broken table (owner
     report 2026-12-10). Every column scrolls naturally instead;
     no column is hidden, and the fade on .tbl-wrap signals the swipe. */
  .ord-list .ord-tbl th:first-child,.ord-list .ord-tbl td:first-child,
  .ord-list .ord-tbl th:last-child,.ord-list .ord-tbl td:last-child{position:static;box-shadow:none}
}
.ord-list .thumb{width:32px;height:32px;border-radius:6px;background:#F4EDF7;flex-shrink:0;display:inline-block}
.ord-list .tag-plus{width:22px;height:22px;border-radius:6px;border:1px solid #E5E7EB;background:#fff;color:#42174F;cursor:pointer;font-size:14px;line-height:1;display:inline-flex;align-items:center;justify-content:center;text-decoration:none}

/* ----- Order List toolbar + Call Center chips + PBX cell (v5) ----- */
.ord-list .ord-toolbar{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:14px}
.ord-list .ord-toolbar .wol-search{flex:0 1 300px}
.ord-list input[type="checkbox"]{width:16px;height:16px;accent-color:#411550;cursor:pointer;vertical-align:middle}
.ord-list .call-chips{display:inline-flex;gap:6px;flex-wrap:wrap}
.ord-list .chip-btn{border:1px solid transparent;border-radius:999px;padding:5px 12px;font-size:12.5px;font-weight:600;cursor:pointer;font-family:inherit;background:#F1F5F9;color:#475569}
.ord-list .chip-btn.not_called{background:#FDECEC;color:#B42318}
.ord-list .chip-btn.tried1,.ord-list .chip-btn.tried2,.ord-list .chip-btn.tried3{background:#FEF3C7;color:#92400E}
.ord-list .chip-btn.talked{background:#DCFCE7;color:#15803D}
.ord-list .chip-btn.on{background:#411550;color:#fff}
.ord-list .note-ago{display:block;font-size:11px;color:#94A3B8;margin-bottom:2px}
.pbx-cell{display:inline-flex;flex-direction:column;gap:3px;align-items:flex-start}
.pbx-none{font-size:12px;color:#64748B}
.pbx-talked{font-size:12.5px;font-weight:700;color:#16A34A}
.pbx-missed{display:inline-block;background:#FDECEC;color:#B42318;font-weight:700;font-size:12.5px;border-radius:6px;padding:1px 7px;line-height:1.45}
.pbx-pend{font-size:11px;color:#B42318}
.pbx-call{display:inline-flex;align-items:center;gap:5px;border-radius:7px;padding:4px 10px;font-size:12.5px;font-weight:600;cursor:pointer;font-family:inherit;margin-top:2px}
.pbx-call.light{background:#fff;border:1px solid #E5E7EB;color:#42174F}
.pbx-call.dark{background:#411550;border:1px solid #411550;color:#fff}
.pbx-setup-link{background:#F1F5F9;border:1px solid #E5E7EB;border-radius:7px;color:#64748B;font-size:11.5px;line-height:1.5;padding:4px 9px;cursor:pointer;font-family:inherit;text-align:left}
.pbx-setup-link span{color:#411550;font-weight:600}
.pbx-pop{position:absolute;top:calc(100% + 6px);left:0;z-index:40;width:230px;background:#fff;border:1px solid #E5E7EB;border-radius:10px;box-shadow:0 12px 32px rgba(65,21,80,.18);padding:12px 14px;display:flex;flex-direction:column;gap:5px;text-align:left}
.pbx-pop b{font-size:13.5px;color:#42174F}
.pbx-pop span{font-size:12.5px;color:#64748B;line-height:1.45}
.pbx-pop-link{font-size:12.5px;font-weight:700;color:#411550;text-decoration:none}
.pbx-pop-link:hover{text-decoration:underline}

/* ----- PBX call panel (CallPanel component) ----- */
.ccp-overlay{position:fixed;inset:0;background:rgba(30,10,40,.45);z-index:90;display:flex;align-items:flex-end;justify-content:flex-end;padding:18px}
.ccp-panel{background:#fff;border-radius:16px;width:340px;max-width:calc(100vw - 36px);padding:20px;box-shadow:0 24px 60px rgba(30,10,40,.35)}
.ccp-head{display:flex;gap:10px;align-items:center}
.ccp-avatar{width:42px;height:42px;border-radius:50%;background:#411550;color:#fff;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0}
.ccp-live{margin-left:auto;display:inline-flex;align-items:center;gap:6px;font-size:11.5px;font-weight:700;color:#16A34A;flex-shrink:0}
.ccp-dot{width:8px;height:8px;border-radius:50%;background:#16A34A;animation:ccpPulse 1.2s infinite}
@keyframes ccpPulse{0%{opacity:1}50%{opacity:.3}100%{opacity:1}}
.ccp-timer{font-size:40px;font-weight:700;text-align:center;color:#42174F;margin:16px 0 2px;font-variant-numeric:tabular-nums}
.ccp-sub{text-align:center;font-size:12.5px;color:#64748B}
.ccp-dial{display:block;text-align:center;margin:12px auto 2px;font-size:12.5px;font-weight:600;color:#411550}
.ccp-outcomes{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:14px}
.ccp-out{border:1px solid #E5E7EB;background:#F8F7FB;border-radius:9px;padding:9px 6px;font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;color:#374151}
.ccp-out.ok{background:#DCFCE7;border-color:#BBF7D0;color:#15803D}
.ccp-out.bad{background:#FDECEC;border-color:#FECACA;color:#B42318}
.ccp-out:disabled{opacity:.55;cursor:wait}
.ccp-end{width:100%;margin-top:12px;background:#411550;color:#fff;border:none;border-radius:9px;padding:10px;font-size:13.5px;font-weight:600;cursor:pointer;font-family:inherit}
.ccp-end:disabled{opacity:.55}
.ccp-row{display:flex;gap:8px;margin-top:10px}
.ccp-mini{flex:1;border:1px solid #E5E7EB;background:#fff;border-radius:9px;padding:9px 6px;font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;color:#374151}
.ccp-mini.on{background:#F4EDF7;border-color:#D8C6E8;color:#411550}
.ccp-mini.red{background:#B42318;border-color:#B42318;color:#fff}
.ccp-keys{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin-top:10px}
.ccp-keys button{border:1px solid #E5E7EB;background:#F8F7FB;border-radius:8px;padding:7px 0;font-size:14px;font-weight:600;cursor:pointer;font-family:inherit;color:#374151}
.ccp-note{margin-top:12px;background:#F8F7FB;border:1px solid #ECE8F0;border-radius:9px;padding:10px 12px;font-size:13px;color:#374151;text-align:center}

/* ===== Browser phone (Call Center engine): dial pad, incoming popup, live bar ===== */
.phn-fab{position:fixed;right:18px;bottom:18px;z-index:80;width:54px;height:54px;border-radius:50%;background:#411550;color:#fff;border:none;box-shadow:0 10px 26px rgba(30,10,40,.35);cursor:pointer;display:flex;align-items:center;justify-content:center}
.phn-fab.off{opacity:.45}
.phn-pad{position:fixed;right:18px;bottom:84px;z-index:80;width:300px;max-width:calc(100vw - 36px);background:#fff;border-radius:16px;box-shadow:0 24px 60px rgba(30,10,40,.35);padding:16px}
.phn-pad h4{font-size:14px;font-weight:700;color:#42174F;margin:0 0 10px}
.phn-num{width:100%;border:1px solid #ECE8F0;background:#F8F7FB;border-radius:9px;padding:10px 12px;font-size:17px;font-weight:600;letter-spacing:.04em;font-family:inherit;color:var(--ink);margin-bottom:10px}
.phn-keys{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin-bottom:12px}
.phn-keys button{border:1px solid #E5E7EB;background:#fff;border-radius:9px;padding:9px 0;font-size:15px;font-weight:600;cursor:pointer;font-family:inherit;color:#374151}
.phn-call{width:100%;background:#16A34A;color:#fff;border:none;border-radius:9px;padding:11px;font-size:14px;font-weight:700;cursor:pointer;font-family:inherit}
.phn-call:disabled{opacity:.5;cursor:not-allowed}
.phn-pop{position:fixed;right:18px;bottom:18px;z-index:95;width:350px;max-width:calc(100vw - 36px);background:#fff;border-radius:16px;box-shadow:0 24px 60px rgba(30,10,40,.4);padding:18px;border-top:4px solid #16A34A}
.phn-pop h4{font-size:12px;font-weight:700;letter-spacing:.05em;color:#16A34A;margin:0 0 8px;text-transform:uppercase}
.phn-pop .who{font-size:16px;font-weight:700;color:#1F2937}
.phn-pop .num{font-size:13px;color:#64748B;margin-bottom:8px}
.phn-pop .stats{display:flex;gap:12px;font-size:12.5px;color:#374151;background:#F8F7FB;border:1px solid #ECE8F0;border-radius:9px;padding:8px 10px;margin-bottom:8px;flex-wrap:wrap}
.phn-pop .ord{font-size:12.5px;color:#374151;padding:5px 0;border-bottom:1px solid #F3F4F6;display:flex;justify-content:space-between;gap:10px}
.phn-pop .row{display:flex;gap:8px;margin-top:12px}
.phn-pop .ans{flex:1;background:#16A34A;color:#fff;border:none;border-radius:9px;padding:11px;font-size:14px;font-weight:700;cursor:pointer;font-family:inherit}
.phn-pop .rej{flex:1;background:#B42318;color:#fff;border:none;border-radius:9px;padding:11px;font-size:14px;font-weight:700;cursor:pointer;font-family:inherit}
.phn-bar{position:fixed;left:50%;transform:translateX(-50%);bottom:18px;z-index:85;background:#2A0E38;color:#fff;border-radius:999px;padding:9px 10px 9px 18px;display:flex;align-items:center;gap:14px;box-shadow:0 16px 40px rgba(30,10,40,.4);max-width:calc(100vw - 24px)}
.phn-bar .who{min-width:0}
.phn-bar .who b{display:block;font-size:13.5px;white-space:nowrap;overflow:hidden;textOverflow:ellipsis}
.phn-bar .who span{font-size:11.5px;color:#CBB8DC}
.phn-bar .tm{font-variant-numeric:tabular-nums;font-weight:700;font-size:14px}
.phn-bar button{border:none;border-radius:999px;width:38px;height:38px;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;background:rgba(255,255,255,.14);color:#fff;flex-shrink:0}
.phn-bar button.on{background:#fff;color:#411550}
.phn-bar button.end{background:#B42318}

/* ===== Order Detail — the prototype's page, copied from orders.html ===== */
.ord-detail .page-head{display:flex;align-items:flex-start;gap:14px;margin-bottom:16px;flex-wrap:wrap}
.ord-detail .page-head h1{font-size:24px;font-weight:700}
.ord-detail .page-head p{color:#64748B;font-size:13px;margin-top:3px}
.ord-detail .grid-21{display:grid;grid-template-columns:minmax(0,1fr) clamp(16rem,25%,28rem);gap:16px;align-items:start}
.ord-detail .card{background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:24px;box-shadow:0 1px 2px rgba(17,24,39,.03);margin-bottom:16px}
.ord-detail .fld-l{display:block;font-size:12px;font-weight:600;color:#64748B}
.ord-detail .fld{display:block;width:100%;height:40px;border-radius:6px;font-size:14px;border:1px solid #ECE8F0;background:#F8F7FB;padding:0 12px;margin-top:6px;font-family:inherit;color:var(--ink)}
.ord-detail textarea.fld{height:auto;padding:8px 12px}
.ord-detail .ctl-btn{background:#fff;border:1px solid #E5E7EB;border-radius:8px;padding:7px 12px;font-size:13px;font-weight:600;color:#374151;cursor:pointer;display:inline-flex;align-items:center;gap:6px;font-family:inherit;text-decoration:none}
.ord-detail .ctl-btn.w100{width:100%;justify-content:center}
.ord-detail .btn-primary{background:#411550;color:#fff;border:none;border-radius:10px;padding:11px 20px;font-size:14px;font-weight:600;cursor:pointer;font-family:inherit}
.ord-detail .sum-row{display:flex;justify-content:space-between;align-items:center;font-size:13.5px;padding:7px 0;border-bottom:1px solid #f3f4f6;gap:14px}
.ord-detail .sum-row span{color:#64748B}
.ord-detail .sum-row.total{background:#F4EDF7;border-radius:8px;padding:10px 12px;border-bottom:none;margin-top:4px}
.ord-detail .sum-row.total span{color:#411550;font-weight:600}
.ord-detail .sum-row.total b{color:#411550;font-size:16px;font-weight:700}
.ord-detail .muted-sm{font-size:12px;color:#64748B}
.ord-detail table.plain{width:100%;border-collapse:collapse}
.ord-detail table.plain th{background:#F4EFF7;color:#42174F;font-size:12px;text-align:left;padding:9px 10px;text-transform:uppercase;letter-spacing:.03em}
.ord-detail table.plain td{padding:11px 10px;border-bottom:1px solid #f3f4f6;font-size:13.5px}
@media (max-width:1024px){
  .ord-detail .grid-21{grid-template-columns:1fr}
}

/* ===== Order Detail v2 — the mhtml page (odx-) ===== */
.odx-topbar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:10px 14px;margin-bottom:16px}
.odx-back{width:32px;height:32px;border-radius:50%;border:1px solid #E5E7EB;background:#fff;color:#42174F;display:inline-flex;align-items:center;justify-content:center;text-decoration:none;flex-shrink:0}
.odx-src{background:#DCFCE7;color:#15803D;border-radius:999px;padding:3px 11px;font-size:12px;font-weight:700}
.odx-chip{background:#F8F7FB;border:1px solid #ECE8F0;border-radius:999px;padding:4px 12px;font-size:12.5px;color:#64748B}
.odx-chip b{color:#42174F}
.odx-gear{margin-left:auto;display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:600;color:#42174F;text-decoration:none;border:1px solid #E5E7EB;border-radius:999px;padding:5px 13px;background:#fff}
.odx-grid{display:grid;grid-template-columns:minmax(0,1fr) 302px;gap:16px;align-items:start}
.odx-main{min-width:0}
.odx-rail{display:flex;flex-direction:column;gap:14px;min-width:0}
.odx-sec{font-size:12px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#64748B;margin:18px 0 8px;display:flex;align-items:center;gap:8px}
.odx-sec:first-child{margin-top:0}
.odx-card{background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:18px;box-shadow:0 1px 2px rgba(17,24,39,.03)}
.odx-cards{display:flex;gap:12px;overflow-x:auto;padding-bottom:4px;margin-bottom:6px}
.odx-fcard{flex:1 1 0;min-width:208px;background:#fff;border:1px solid #E5E7EB;border-radius:12px;overflow:hidden}
.odx-fcard-head{color:#fff;font-weight:700;font-size:13.5px;padding:9px 14px}
.odx-fcard-body{padding:12px 14px}
.odx-frow{display:flex;justify-content:space-between;align-items:center;font-size:13px;padding:3px 0;gap:10px}
.odx-frow span{color:#64748B}
.odx-frow b{color:#111827}
.odx-fbar{height:6px;border-radius:99px;background:#F1F5F9;margin-top:8px;overflow:hidden}
.odx-fbar span{display:block;height:100%;background:#22C55E;border-radius:99px}
.odx-cust-chip{background:#F4EDF7;color:#411550;border-radius:999px;padding:3px 10px;font-size:12px;font-weight:700}
.odx-lbl{display:block;font-size:13px;font-weight:600;color:#374151}
.odx-inp{display:block;width:100%;height:40px;border-radius:8px;font-size:14px;border:1px solid #ECE8F0;background:#F8F7FB;padding:0 12px;margin-top:6px;font-family:inherit;color:var(--ink)}
textarea.odx-inp{height:auto;padding:9px 12px;resize:vertical}
.odx-inp[readonly]{color:#475569}
.odx-cust-grid{display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px}
.odx-ship-grid{display:grid;grid-template-columns:1.2fr 1fr 1fr;gap:16px;align-items:start}
.odx-input-icons{position:relative;display:block}
.odx-input-icons input{padding-right:74px}
.odx-input-icons a{position:absolute;top:50%;transform:translateY(-50%);display:inline-flex;padding:4px}
.odx-input-icons a:first-of-type{right:38px}
.odx-input-icons a:last-of-type{right:8px}
.odx-toggle-row{display:inline-flex;align-items:center;gap:8px;font-size:13px;font-weight:500}
.odx-toggle{width:36px;height:20px;border-radius:99px;background:#E5E7EB;display:inline-block;position:relative;flex-shrink:0}
.odx-toggle::after{content:'';position:absolute;top:2px;left:2px;width:16px;height:16px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25)}
.odx-toggle.on{background:#411550}
.odx-toggle.on::after{left:18px}
.odx-prod-results{position:absolute;top:calc(100% + 6px);left:18px;right:18px;background:#fff;border:1px solid #E5E7EB;border-radius:10px;box-shadow:0 14px 34px rgba(65,21,80,.16);z-index:30;overflow:hidden}
.odx-prod-results button{display:flex;justify-content:space-between;gap:12px;width:100%;padding:10px 14px;background:#fff;border:none;border-bottom:1px solid #F3F4F6;font-size:13.5px;cursor:pointer;font-family:inherit;text-align:left;color:var(--ink)}
.odx-prod-results button:hover{background:#F8F7FB}
.odx-count-badge{background:#E8E3EA;color:#411550;border-radius:50%;width:22px;height:22px;display:inline-flex;align-items:center;justify-content:center;font-size:12px;font-weight:700}
.odx-item{border:1px solid #ECE8F0;border-radius:12px;padding:14px}
.odx-item-top{display:flex;gap:12px;align-items:flex-start}
.odx-item-img{width:56px;height:56px;border-radius:9px;-o-object-fit:cover;object-fit:cover;flex-shrink:0;background:#F4EDF7}
.odx-item-noimg{display:inline-flex;align-items:center;justify-content:center}
.odx-item-del{margin-left:auto;background:none;border:none;color:#DC2626;cursor:pointer;padding:4px;flex-shrink:0}
.odx-item-nums{display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px;margin-top:12px}
.odx-item-nums label{font-size:12.5px;font-weight:600;color:#64748B;display:flex;flex-direction:column;gap:6px}
.odx-stepper{display:inline-flex;align-items:center;border:1px solid #ECE8F0;border-radius:8px;background:#F8F7FB;overflow:hidden;max-width:170px}
.odx-stepper button{width:32px;height:36px;border:none;background:transparent;font-size:16px;cursor:pointer;color:#42174F;font-family:inherit;flex-shrink:0}
.odx-stepper button:disabled{opacity:.4;cursor:default}
.odx-stepper input{flex:1;min-width:0;height:36px;border:none;background:transparent;text-align:center;font-size:14px;font-family:inherit;color:var(--ink)}
.odx-item-total{height:38px;display:inline-flex;align-items:center;background:#F8F7FB;border:1px solid #ECE8F0;border-radius:8px;padding:0 14px;font-size:14px;color:var(--ink);max-width:170px}
.odx-total-grid{display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px}
.odx-grand{border-color:#FECACA !important;color:#DC2626 !important;font-weight:700}
.odx-approve{width:100%;margin-top:16px;background:#22C55E;color:#fff;border:none;border-radius:10px;padding:14px;font-size:15px;font-weight:700;cursor:pointer;font-family:inherit}
.odx-approve:hover{background:#16A34A}
.odx-rail-head{display:flex;justify-content:space-between;align-items:center;font-size:12px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#64748B;margin-bottom:10px}
.odx-rail-head b{color:#411550;letter-spacing:0}
.odx-sum-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px 14px}
.odx-sum-grid span{font-size:11px;color:#94A3B8;text-transform:uppercase;letter-spacing:.04em}
.odx-sum-grid b{display:block;font-size:13.5px;color:#111827;text-transform:none;letter-spacing:0;margin-top:1px}
.odx-ip-head{display:flex;gap:10px;align-items:center;margin-bottom:10px}
.odx-ip-ic{width:34px;height:34px;border-radius:9px;background:#F4EDF7;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0}
.odx-ip-row{display:flex;justify-content:space-between;align-items:center;gap:10px;font-size:13px;padding:6px 0;border-top:1px solid #F3F4F6}
.odx-block{display:inline-flex;align-items:center;gap:4px;background:#FDECEC;color:#B42318;border:1px solid #FECACA;border-radius:999px;padding:2px 9px;font-size:11.5px;font-weight:600;cursor:pointer;font-family:inherit;flex-shrink:0}
.odx-mini-item{display:flex;gap:9px;align-items:center;padding:6px 0;border-bottom:1px solid #F3F4F6}
.odx-mini-item:last-child{border-bottom:none}
.odx-mini-item img,.odx-mini-noimg{width:34px;height:34px;border-radius:7px;-o-object-fit:cover;object-fit:cover;background:#F4EDF7;flex-shrink:0}
.odx-update{background:#22C55E;color:#fff;border:none;border-radius:8px;padding:0 18px;height:40px;margin-top:6px;font-size:13.5px;font-weight:700;cursor:pointer;font-family:inherit;flex-shrink:0}
.odx-update:disabled{opacity:.6}
.odx-act{display:flex;gap:10px;padding:8px 0;border-bottom:1px solid #F3F4F6;align-items:flex-start}
.odx-act:last-child{border-bottom:none}
.odx-act-av{width:26px;height:26px;border-radius:50%;background:#E8E3EA;color:#411550;font-size:11.5px;font-weight:700;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0}
@media (max-width:1100px){
  .odx-grid{grid-template-columns:1fr}
  .odx-cust-grid,.odx-ship-grid{grid-template-columns:1fr}
  .odx-total-grid{grid-template-columns:1fr 1fr}
}
@media (max-width:640px){
  .odx-item-nums{grid-template-columns:1fr}
  .odx-total-grid{grid-template-columns:1fr}
}

/* ===== Call Center module (ccx-) — prototype v5 pages ===== */
.ccx-head{display:flex;align-items:flex-start;gap:14px;flex-wrap:wrap;margin-bottom:16px}
.ccx-head h1{font-size:22px;font-weight:700;color:var(--ink)}
.ccx-head p{color:#64748B;font-size:13px;margin-top:3px}
.ccx-head .sp{margin-left:auto}
.ccx-alert{background:#FFF7ED;border:1px solid #FED7AA;color:#9A3412;border-radius:12px;padding:13px 16px;font-size:13.5px;margin-bottom:16px;display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.ccx-alert a{font-weight:700;color:#411550}
.ccx-stats{display:grid;grid-template-columns:repeat(5,1fr);gap:12px;margin-bottom:16px}
.ccx-stat{background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:14px 16px}
.ccx-stat span{font-size:12.5px;color:#64748B;display:block}
.ccx-stat b{font-size:22px;font-weight:700;color:var(--ink);display:block;margin-top:2px}
.ccx-grid2{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(0,1fr);gap:16px;align-items:start}
.ccx-card{background:#fff;border:1px solid #E5E7EB;border-radius:12px;padding:18px;box-shadow:0 1px 2px rgba(17,24,39,.03);margin-bottom:16px}
.ccx-card h3{font-size:15px;font-weight:700;color:var(--ink);margin-bottom:12px}
.ccx-bars{display:flex;align-items:flex-end;gap:8px;height:130px;padding-top:8px}
.ccx-bar{flex:1;display:flex;flex-direction:column;align-items:center;gap:6px;height:100%;justify-content:flex-end}
.ccx-bar i{display:block;width:100%;max-width:44px;border-radius:6px 6px 0 0;background:#6D4C7D}
.ccx-bar.peak i{background:#E05252}
.ccx-bar span{font-size:11px;color:#94A3B8}
.ccx-attn{display:flex;align-items:center;gap:12px;padding:11px 0;border-bottom:1px solid #F3F4F6}
.ccx-attn:last-child{border-bottom:none}
.ccx-attn b{font-size:13.5px;display:block}
.ccx-attn span{font-size:12.5px;color:#64748B}
.ccx-attn .btn{margin-left:auto;flex-shrink:0}
.ccx-tbl-wrap{overflow-x:auto;background:#fff;border:1px solid #E5E7EB;border-radius:12px}
.ccx-tbl{width:100%;border-collapse:collapse;min-width:640px}
.ccx-tbl th{background:#E8E3EA;color:#411550;font-size:12.5px;font-weight:600;text-align:left;padding:11px 14px;white-space:nowrap}
.ccx-tbl td{padding:12px 14px;font-size:13.5px;border-top:1px solid #F3F4F6;vertical-align:middle;color:var(--ink)}
.ccx-tbl .sub{display:block;font-size:12px;color:#94A3B8}
.ccx-pill{display:inline-block;border-radius:999px;padding:2px 10px;font-size:12px;font-weight:600}
.ccx-pill.green{background:#DCFCE7;color:#15803D}
.ccx-pill.red{background:#FDECEC;color:#B42318}
.ccx-pill.grey{background:#F1F5F9;color:#475569}
.ccx-icon-btn{width:32px;height:32px;border:1px solid #E5E7EB;background:#fff;border-radius:8px;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;color:#42174F;text-decoration:none}
.ccx-tabs{display:flex;gap:4px;background:#F4EDF7;border-radius:10px;padding:4px;margin-bottom:16px;flex-wrap:wrap}
.ccx-tabs button{border:none;background:transparent;border-radius:8px;padding:7px 16px;font-size:13.5px;font-weight:600;cursor:pointer;font-family:inherit;color:#64748B}
.ccx-tabs button.on{background:#411550;color:#fff}
.ccx-toggle{width:40px;height:22px;border-radius:99px;background:#E5E7EB;display:inline-block;position:relative;flex-shrink:0;cursor:pointer;border:none;padding:0}
.ccx-toggle::after{content:'';position:absolute;top:2px;left:2px;width:18px;height:18px;border-radius:50%;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.25);transition:left .15s}
.ccx-toggle.on{background:#411550}
.ccx-toggle.on::after{left:20px}
.ccx-rule-row{display:flex;align-items:center;gap:12px;padding:11px 0;border-bottom:1px solid #F3F4F6;font-size:13.5px}
.ccx-rule-row:last-child{border-bottom:none}
.ccx-step{display:flex;align-items:center;gap:11px;padding:12px 0;border-bottom:1px solid #F3F4F6;font-size:14px}
.ccx-step:last-child{border-bottom:none}
.ccx-step .mk{width:22px;height:22px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-size:12px;font-weight:700;flex-shrink:0}
.ccx-step .mk.done{background:#DCFCE7;color:#15803D}
.ccx-step .mk.todo{border:2px solid #E5E7EB;color:#CBD5E1}
.ccx-pkg{display:flex;justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid #F3F4F6;font-size:13.5px}
.ccx-pkg:last-child{border-bottom:none}
.ccx-best{background:#DCFCE7;color:#15803D;border-radius:999px;font-size:11px;font-weight:700;padding:2px 8px;margin-left:8px}
.ccx-chipbtn{border:1px solid #E5E7EB;background:#fff;border-radius:999px;padding:5px 12px;font-size:12.5px;font-weight:600;cursor:pointer;font-family:inherit;color:#374151}
.ccx-chipbtn.on{background:#411550;border-color:#411550;color:#fff}
.ccx-fld{display:block;width:100%;height:40px;border-radius:8px;font-size:14px;border:1px solid #ECE8F0;background:#F8F7FB;padding:0 12px;font-family:inherit;color:var(--ink)}
textarea.ccx-fld{height:auto;padding:9px 12px}
.ccx-lbl{display:block;font-size:13px;font-weight:600;color:#374151;margin-bottom:10px}
.ccx-board{display:grid;grid-template-columns:repeat(6,1fr);gap:12px;margin-bottom:16px}
@media (max-width:1100px){
  .ccx-stats{grid-template-columns:repeat(2,1fr)}
  .ccx-board{grid-template-columns:repeat(3,1fr)}
  .ccx-grid2{grid-template-columns:1fr}
}
@media (max-width:640px){
  .ccx-board{grid-template-columns:repeat(2,1fr)}
}

/* ===== Scan — the prototype's Logistics Scanner Console, copied from delivery.html ===== */
.scan-pg .page-head{display:flex;align-items:flex-start;gap:14px;margin-bottom:16px}
.scan-pg .page-head p{color:var(--mut);font-size:13px;margin-top:3px}
.scan-pg .ctl-btn{background:#fff;border:1px solid #E5E7EB;border-radius:8px;padding:7px 12px;font-size:13px;font-weight:600;color:#374151;cursor:pointer;display:inline-flex;align-items:center;gap:6px;font-family:inherit}
.scan-pg .btn-primary{background:var(--acc);color:#fff;border:none;border-radius:10px;padding:11px 20px;font-size:14px;font-weight:600;cursor:pointer;font-family:inherit;display:inline-flex;align-items:center;gap:6px}
.scan-pg .seg{display:inline-flex;background:#efeaf8;border-radius:12px;padding:4px;gap:3px}
.scan-pg .seg button{border:none;background:transparent;padding:8px 18px;border-radius:9px;font-size:13px;font-weight:600;color:#57506e;cursor:pointer;font-family:inherit}
.scan-pg .seg button.on{background:var(--acc);color:#fff;box-shadow:0 2px 6px rgba(61,10,87,.25)}
.scan-pg .fld{width:100%;border:1px solid #d9d3e6;border-radius:10px;padding:12px 14px;font-size:14px;background:#fff;color:var(--ink);font-family:inherit}
.scan-pg .fld-l{display:block;font-size:13px;font-weight:600;color:#45405c}
.scan-pg .muted-sm{font-size:12px;color:var(--mut)}
.scan-pg .scan-grid{display:grid;grid-template-columns:minmax(0,1fr) 460px;gap:60px;margin-top:16px;align-items:start}
.scan-pg .scan-h{font-size:13px;font-weight:700;letter-spacing:.05em}
.scan-pg .stat{border:1px solid var(--line);border-radius:10px;padding:14px 16px;background:#fff}
.scan-pg .stat-l{font-size:11.5px;font-weight:600;letter-spacing:.05em;color:#64748B}
.scan-pg .stat-ic{margin-left:auto;display:inline-flex;width:44px;height:44px;border-radius:10px;background:#F3F4F6;align-items:center;justify-content:center}
.scan-pg .stat b{font-size:24px;display:block;margin-top:6px}
.scan-pg .pill-box{display:inline-flex;align-items:center;gap:8px;background:#fff;border:1px solid var(--line);border-radius:99px;padding:8px 14px;font-size:13px;font-weight:600;color:#45405c}
.scan-pg .pill-box .seg button{padding:5px 12px}
@media (max-width:1100px){
  .scan-pg .scan-grid{grid-template-columns:1fr;gap:20px}
}

/* ===== Courier Management — the prototype's page, copied from delivery.html ===== */
.cm-pg .page-head{display:flex;align-items:flex-start;gap:14px;margin-bottom:16px}
.cm-pg .page-head p{color:var(--mut);font-size:13px;margin-top:3px}
.cm-pg .ctl-btn{background:#fff;border:1px solid #E5E7EB;border-radius:8px;padding:7px 12px;font-size:13px;font-weight:600;color:#374151;cursor:pointer;display:inline-flex;align-items:center;gap:6px;font-family:inherit}
.cm-pg .btn-primary{background:var(--acc);color:#fff;border:none;border-radius:10px;padding:11px 20px;font-size:14px;font-weight:600;cursor:pointer;font-family:inherit}
.cm-pg .fld{width:100%;border:1px solid #d9d3e6;border-radius:10px;padding:12px 14px;font-size:14px;background:#fff;color:var(--ink);font-family:inherit;margin-top:6px}
.cm-pg .fld-l{display:block;font-size:13px;font-weight:600;color:#45405c}
.cm-pg .muted-sm{font-size:12px;color:var(--mut)}
.cm-pg .mini-btn{width:24px;height:24px;border:1px solid #E5E7EB;background:#fff;border-radius:6px;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;color:#42174F;padding:0;flex-shrink:0}
.cm-pg table.cm-tbl{border-collapse:collapse;width:100%}
.cm-pg table.cm-tbl th{background:#E8E3EA;color:#411550;font-size:13px;font-weight:600;padding:13px 8px;text-align:left;text-transform:none;letter-spacing:0;white-space:nowrap}
.cm-pg table.cm-tbl td{font-size:12.5px;padding:14px 8px;color:#111827;border-top:1px solid #f1eef5;vertical-align:top}
.cm-pg table.cm-tbl tr:hover td{background:#F7F2F8}
/* Parcels table is wider than the screen — keep Actions reachable instead of clipped at the scroll edge */
.cm-pg table.cm-tbl th:last-child{position:sticky;right:0;background:#E8E3EA;box-shadow:-6px 0 8px -6px rgba(65,21,80,.25)}
.cm-pg table.cm-tbl td:last-child{position:sticky;right:0;background:#fff;box-shadow:-6px 0 8px -6px rgba(65,21,80,.18)}
.cm-pg table.cm-tbl tr:hover td:last-child{background:#F7F2F8}

/* ===== Courier Ledger + Update Courier Payment — copied from delivery.html ===== */
.led-pg .page-head p,.inv-pg .page-head p{color:var(--mut);font-size:13px;margin-top:3px}
.led-pg .kpi-grid{display:grid;gap:18px;margin-bottom:18px}
@media (max-width:700px){.led-pg .kpi-grid{grid-template-columns:1fr 1fr !important}.led-pg .kpi{min-width:0}}
.led-pg .kpi .lbl{font-size:13px;color:var(--mut);font-weight:500}
.led-pg .kpi .val{font-size:30px;font-weight:700;color:#111827;line-height:34px}
.led-pg .kpi .sub{font-size:12.5px;color:var(--mut);margin-top:2px}
.led-pg .empty-note{font-size:12.5px;color:var(--mut);background:#F7F4FA;border-radius:8px;padding:10px 12px}
.led-pg .muted-sm,.inv-pg .muted-sm{font-size:12px;color:var(--mut)}
.inv-pg .page-head{display:flex;align-items:flex-start;gap:14px;margin-bottom:16px}
.inv-pg .ctl-btn{background:#fff;border:1px solid #E5E7EB;border-radius:8px;padding:7px 12px;font-size:13px;font-weight:600;color:#374151;cursor:pointer;display:inline-flex;align-items:center;gap:6px;font-family:inherit}
.inv-pg .btn-primary{background:var(--acc);color:#fff;border:none;border-radius:10px;padding:11px 20px;font-size:14px;font-weight:600;cursor:pointer;font-family:inherit;display:inline-flex;align-items:center;gap:6px}
.inv-pg .fld{width:100%;border:1px solid #d9d3e6;border-radius:10px;padding:12px 14px;font-size:14px;background:#fff;color:var(--ink);font-family:inherit}
.inv-pg .fld-l{display:block;font-size:13px;font-weight:600;color:#45405c}
.inv-pg .card h3.big{font-size:20px;font-weight:600;margin-bottom:14px;border-bottom:1px solid var(--line);padding-bottom:12px}

/* ===== Dashboard — My Dashboard panel copied from prototype index.html ===== */
.dash-pg .dash-head{display:flex;align-items:flex-start;gap:14px;flex-wrap:wrap;margin-bottom:6px}
.dash-pg .dash-tools{display:flex;gap:8px;align-items:center;margin-bottom:18px}
.dash-pg .dhaka-box{text-align:right;background:var(--card);border:1px solid #E5E7EB;border-radius:10px;padding:0 12px;height:34px;display:flex;flex-direction:column;justify-content:center;align-items:flex-end}
.dash-pg .ctl-btn:disabled{opacity:.6;cursor:default}
@keyframes dash-spin{to{transform:rotate(360deg)}}
.dash-pg .ctl-btn .spin{animation:dash-spin .8s linear infinite}
.dash-pg .dhaka-lbl{font-size:10px;letter-spacing:.14em;color:var(--mut2);font-weight:700}
.dash-pg .dhaka-clock{font-size:13px;font-weight:600;color:var(--acc)}
.dash-pg .ctl-btn{height:34px;padding:0 12px;border:1px solid #E5E7EB;background:var(--card);border-radius:9px;font-size:12.5px;font-weight:600;color:var(--ink);cursor:pointer;display:inline-flex;align-items:center;justify-content:center}
.dash-pg .ctl-btn:hover{border-color:#D8CFE3}
.dash-pg .kpi-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:18px;margin-bottom:18px}
.dash-pg .kpi{padding:14px 20px 12px 16px}
.dash-pg .kpi-top{display:flex;align-items:center;gap:10px;margin-bottom:6px}
.dash-pg .kpi-lbl{font-size:13px;font-weight:500;color:#64748B;white-space:nowrap}
.dash-pg .kpi-controls{display:flex;gap:6px;margin-left:auto}
.dash-pg .kpi .val{font-size:30px;font-weight:700;color:var(--ink);line-height:34px}
.dash-pg .kpi .sub{font-size:12.5px;color:var(--mut);margin-top:2px}
.dash-pg .up{color:#1CA477;font-weight:600}
.dash-pg .down{color:#DC2626;font-weight:700}
.dash-pg .funnel-btn{width:auto;padding:0 6px;gap:2px;height:24px;border:1px solid #E5E7EB;background:var(--card);border-radius:6px;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;color:#64748B;flex-shrink:0}
.dash-pg .today-pill{height:23px;padding:0 10px;border:1px solid #E5E7EB;background:var(--card);border-radius:999px;font-size:11.5px;font-weight:600;color:#374151;cursor:pointer;display:inline-flex;align-items:center}
.dash-pg .dashed-empty{border:1.5px dashed #d9d3e6;border-radius:14px;padding:38px 20px;text-align:center;color:var(--mut)}
.dash-pg .seg-light{display:inline-flex;background:#F3F4F6;border-radius:10px;padding:3px;gap:2px}
.dash-pg .seg-light button{border:none;background:transparent;padding:6px 12px;border-radius:8px;font-size:12.5px;font-weight:600;color:#64748B;cursor:pointer}
.dash-pg .seg-light button.on{background:#F4EDF7;color:#411550}
.dash-pg .seg{display:inline-flex;background:#F3F4F6;border-radius:10px;padding:3px;gap:2px}
.dash-pg .seg button{border:none;background:transparent;padding:6px 12px;border-radius:8px;font-size:12.5px;font-weight:600;color:#64748B;cursor:pointer}
.dash-pg .seg button.on{background:var(--card);color:#411550;box-shadow:0 1px 3px rgba(16,24,40,.12)}
.dash-pg .legend-big{display:inline-flex;flex-direction:column;align-items:flex-start;gap:5px;border:1px solid #E5E7EB;background:var(--card);border-radius:10px;padding:14px;width:118px;min-height:111px}
.dash-pg .legend-big.on{background:#ECE7ED;border-color:#E3DCE5}
.dash-pg .lb-lbl{font-size:11.5px;font-weight:600;color:#64748B;line-height:1.3}
.dash-pg .lb-num{font-size:30px;font-weight:700;color:var(--ink);line-height:1.1}
.dash-pg .pill.grey{background:#F1F5F9;color:#64748B}
.dash-pg .dash-2col{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:18px}
@media (max-width:1100px){.dash-pg .kpi-grid{grid-template-columns:repeat(2,1fr)}}
.dash-pg .hour-labels span{min-width:0}
@media (max-width:700px){.dash-pg .dash-2col{grid-template-columns:1fr}.dash-pg .dash-2col>.card{min-width:0}.dash-pg table.tbl th{padding-left:5px;padding-right:5px}.dash-pg table.tbl td{padding-left:5px;padding-right:5px}.dash-pg .kpi-grid{grid-template-columns:1fr}.dash-pg .kpi{min-width:0}.dash-pg .hour-labels span:nth-child(even){display:none}.dash-pg .ptabs{min-width:0 !important}.dash-pg .dash-head{flex-direction:column;align-items:stretch}.dash-pg .dash-tools{flex-wrap:wrap}.dash-pg .seg-light{flex-wrap:wrap}.dash-pg .seg-light button{min-height:36px}}
.dash-pg span.today-pill{cursor:default}
.dash-pg .basis-sel{height:24px;border:1px solid #E5E7EB;background:var(--card);border-radius:6px;font-size:11.5px;font-weight:600;color:#374151;padding:0 4px;cursor:pointer;flex-shrink:0}
.dash-pg input.date-pick{height:34px;cursor:pointer;font:inherit}
.dash-pg .decision-box{text-align:center;padding:34px 20px}
.dash-pg .conf-wrap{position:relative;width:150px;margin:14px auto 4px}
.dash-pg .conf-num{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:30px;font-weight:700;color:var(--ink)}
.dash-pg .conf-lbl{font-size:12.5px;color:var(--mut);letter-spacing:.08em;font-weight:700}
.dash-pg .verdict{font-size:17px;font-weight:700;margin:12px 0 4px}
.dash-pg .stuck-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:12px;margin-top:14px}
.dash-pg .stuck{display:flex;flex-direction:column;gap:2px;border:1px solid var(--line);border-radius:12px;padding:14px;text-decoration:none;color:var(--ink)}
.dash-pg .stuck:hover{border-color:#D8CFE3}
.dash-pg .stuck-n{font-size:24px;font-weight:700;line-height:1.1}
.dash-pg .stuck-l{font-size:12.5px;color:var(--mut)}
@media (max-width:700px){.dash-pg .stuck-grid{grid-template-columns:1fr 1fr}}
.dash-pg .bar-row{display:flex;align-items:center;gap:10px;margin:9px 0;font-size:13.5px}
.dash-pg .bar-l{width:150px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;flex-shrink:0}
.dash-pg .bar-track{flex:1;height:12px;background:#F1F5F9;border-radius:6px;overflow:hidden}
.dash-pg .bar-fill{display:block;height:100%;background:#5b2a86;border-radius:6px}
.dash-pg .hm-grid{display:grid;grid-template-columns:repeat(6,1fr);gap:6px;margin-top:12px}
.dash-pg .hm-cell{border-radius:8px;padding:8px 6px;font-size:11.5px;text-align:center;background:#F8FAFC;color:var(--mut);border:1px solid var(--line)}
.dash-pg .hm-cell.h1{background:#EDE9FE;color:#4C1D95}
.dash-pg .hm-cell.h2{background:#C4B5FD;color:#2E1065}
.dash-pg .hm-cell.h3{background:#5b2a86;color:#fff}
.dash-pg .feed-it{padding:10px 0;border-bottom:1px solid var(--line);font-size:13.5px}
.dash-pg .feed-it:last-child{border-bottom:none}
.dash-pg .feed-when{font-size:12px;color:var(--mut);margin-top:2px}

/* ===== M4 Inventory: imported inventory views, scoped under .invx (copied from prototype inventory.html) ===== */
/* imported inventory views (user-provided file), scoped under .invx */
.invx{--tw-border-spacing-x:0;--tw-border-spacing-y:0;--tw-translate-x:0;--tw-translate-y:0;--tw-translate-z:0;--tw-scale-x:1;--tw-scale-y:1;--tw-scale-z:1;--tw-rotate-x:initial;--tw-rotate-y:initial;--tw-rotate-z:initial;--tw-skew-x:initial;--tw-skew-y:initial;--tw-scrollbar-thumb:#0000;--tw-scrollbar-track:#0000;--tw-space-y-reverse:0;--tw-space-x-reverse:0;--tw-divide-x-reverse:0;--tw-border-style:solid;--tw-divide-y-reverse:0;--tw-gradient-position:initial;--tw-gradient-from:#0000;--tw-gradient-via:#0000;--tw-gradient-to:#0000;--tw-gradient-stops:initial;--tw-gradient-via-stops:initial;--tw-gradient-from-position:0%;--tw-gradient-via-position:50%;--tw-gradient-to-position:100%;--tw-leading:initial;--tw-font-weight:initial;--tw-tracking:initial;--tw-ordinal:initial;--tw-slashed-zero:initial;--tw-numeric-figure:initial;--tw-numeric-spacing:initial;--tw-numeric-fraction:initial;--tw-shadow:0 0 #0000;--tw-shadow-color:initial;--tw-shadow-alpha:100%;--tw-inset-shadow:0 0 #0000;--tw-inset-shadow-color:initial;--tw-inset-shadow-alpha:100%;--tw-ring-color:initial;--tw-ring-shadow:0 0 #0000;--tw-inset-ring-color:initial;--tw-inset-ring-shadow:0 0 #0000;--tw-ring-inset:initial;--tw-ring-offset-width:0px;--tw-ring-offset-color:#fff;--tw-ring-offset-shadow:0 0 #0000;--tw-outline-style:solid;--tw-blur:initial;--tw-brightness:initial;--tw-contrast:initial;--tw-grayscale:initial;--tw-hue-rotate:initial;--tw-invert:initial;--tw-opacity:initial;--tw-saturate:initial;--tw-sepia:initial;--tw-drop-shadow:initial;--tw-drop-shadow-color:initial;--tw-drop-shadow-alpha:100%;--tw-drop-shadow-size:initial;--tw-backdrop-blur:initial;--tw-backdrop-brightness:initial;--tw-backdrop-contrast:initial;--tw-backdrop-grayscale:initial;--tw-backdrop-hue-rotate:initial;--tw-backdrop-invert:initial;--tw-backdrop-opacity:initial;--tw-backdrop-saturate:initial;--tw-backdrop-sepia:initial;--tw-duration:initial;--tw-ease:initial;--tw-content:"";--tw-animation-delay:0s;--tw-animation-direction:normal;--tw-animation-duration:initial;--tw-animation-fill-mode:none;--tw-animation-iteration-count:1;--tw-enter-blur:0;--tw-enter-opacity:1;--tw-enter-rotate:0;--tw-enter-scale:1;--tw-enter-translate-x:0;--tw-enter-translate-y:0;--tw-exit-blur:0;--tw-exit-opacity:1;--tw-exit-rotate:0;--tw-exit-scale:1;--tw-exit-translate-x:0;--tw-exit-translate-y:0;--font-sans:-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", "Noto Sans", Arial, sans-serif, "Apple Color Emoji", "Segoe UI Emoji", "Segoe UI Symbol", "Noto Color Emoji";--font-mono:ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace;--color-red-50:lab(96.5005% 4.18508 1.52328);--color-red-100:lab(92.243% 10.2865 3.83865);--color-red-200:lab(86.017% 19.8815 7.75869);--color-red-300:lab(76.5514% 36.422 15.5335);--color-red-400:lab(63.7053% 60.745 31.3109);--color-red-500:lab(55.4814% 75.0732 48.8528);--color-red-600:lab(48.4493% 77.4328 61.5452);--color-red-700:lab(40.4273% 67.2623 53.7441);--color-red-800:lab(33.7174% 55.8993 41.0293);--color-red-900:lab(28.5139% 44.5539 29.0463);--color-red-950:lab(13.003% 29.04 16.7519);--color-orange-50:lab(97.7008% 1.53735 5.90649);--color-orange-100:lab(94.7127% 3.58394 14.3151);--color-orange-200:lab(88.4871% 9.94918 28.8378);--color-orange-300:lab(80.8059% 21.7313 50.4455);--color-orange-400:lab(70.0429% 42.5156 75.8207);--color-orange-500:lab(64.272% 57.1788 90.3583);--color-orange-600:lab(57.1026% 64.2584 89.8886);--color-orange-700:lab(46.4615% 57.7275 70.8507);--color-orange-800:lab(37.1566% 46.6433 50.5562);--color-orange-900:lab(30.2951% 36.0434 37.671);--color-orange-950:lab(14.1747% 23.4515 19.4461);--color-amber-50:lab(98.6252% -.635922 8.42309);--color-amber-100:lab(95.916% -1.21653 23.111);--color-amber-200:lab(91.7203% -.505269 49.9084);--color-amber-300:lab(86.4156% 6.13147 78.3961);--color-amber-400:lab(80.1641% 16.6016 99.2089);--color-amber-500:lab(72.7183% 31.8672 97.9407);--color-amber-600:lab(60.3514% 40.5624 87.1228);--color-amber-700:lab(47.2709% 42.9082 69.2966);--color-amber-800:lab(37.8822% 37.1699 52.2718);--color-amber-900:lab(31.2288% 30.2627 40.0378);--color-amber-950:lab(15.8111% 20.9107 23.3752);--color-yellow-50:lab(98.6846% -1.79055 9.7766);--color-yellow-100:lab(97.3564% -4.51407 27.344);--color-yellow-200:lab(94.3433% -5.00429 52.9663);--color-yellow-300:lab(89.7033% -.480294 84.4917);--color-yellow-400:lab(83.2664% 8.65132 106.895);--color-yellow-500:lab(76.3898% 14.5258 98.4589);--color-yellow-600:lab(62.7799% 22.4197 86.1544);--color-yellow-700:lab(47.8202% 25.2426 66.5015);--color-yellow-800:lab(38.7484% 23.5833 51.4916);--color-yellow-900:lab(32.3865% 21.1273 38.5959);--color-yellow-950:lab(16.8146% 15.7422 23.1133);--color-lime-50:lab(98.7039% -5.32573 10.2149);--color-lime-100:lab(96.8662% -11.7133 22.0854);--color-lime-200:lab(94.0718% -22.5338 42.5238);--color-lime-800:lab(37.7655% -25.1694 43.0683);--color-lime-900:lab(31.9931% -20.7654 33.7379);--color-green-50:lab(98.1563% -5.60117 2.75915);--color-green-100:lab(96.1861% -13.8464 6.52365);--color-green-200:lab(92.4222% -26.4702 12.9427);--color-green-300:lab(86.9953% -47.2691 25.0054);--color-green-400:lab(78.503% -64.9265 39.7492);--color-green-500:lab(70.5521% -66.5147 45.8073);--color-green-600:lab(59.0978% -58.6621 41.2579);--color-green-700:lab(47.0329% -47.0239 31.4788);--color-green-800:lab(37.4616% -36.7971 22.9692);--color-green-900:lab(30.797% -29.6927 17.382);--color-green-950:lab(15.6845% -20.4225 11.7249);--color-emerald-50:lab(97.8462% -6.94966 1.85487);--color-emerald-100:lab(94.9004% -17.0769 5.63836);--color-emerald-200:lab(90.2247% -31.039 9.47084);--color-emerald-300:lab(83.9203% -48.7124 13.8849);--color-emerald-400:lab(75.0771% -60.7313 19.4147);--color-emerald-500:lab(66.9756% -58.27 19.5419);--color-emerald-600:lab(55.0481% -49.9246 15.93);--color-emerald-700:lab(44.4871% -41.0396 11.0361);--color-emerald-800:lab(35.3675% -33.1188 8.04002);--color-emerald-900:lab(28.8637% -26.9249 5.45986);--color-emerald-950:lab(15.0582% -17.9507 2.38369);--color-teal-50:lab(98.3189% -4.74921 -.111711);--color-teal-100:lab(95.1845% -17.4212 -.425422);--color-teal-200:lab(90.7612% -33.1343 -.542295);--color-teal-300:lab(84.8977% -48.1516 -1.3321);--color-teal-400:lab(76.0109% -53.3483 -2.27906);--color-teal-500:lab(67.3859% -49.0983 -2.63511);--color-teal-600:lab(55.0223% -41.0774 -3.90277);--color-teal-700:lab(44.4134% -33.1436 -4.22149);--color-teal-800:lab(35.5975% -26.6648 -4.34487);--color-teal-900:lab(29.506% -21.4706 -3.59886);--color-teal-950:lab(16.6371% -15.3183 -3.81732);--color-cyan-50:lab(98.3304% -5.97432 -2.62108);--color-cyan-100:lab(95.3146% -13.8285 -6.84732);--color-cyan-200:lab(91.0821% -24.0435 -12.8306);--color-cyan-300:lab(85.3886% -36.7636 -21.5716);--color-cyan-400:lab(76.6045% -40.9406 -29.6231);--color-cyan-500:lab(67.805% -35.3952 -30.2018);--color-cyan-600:lab(55.1767% -26.7496 -30.5139);--color-cyan-700:lab(44.7267% -21.5987 -26.118);--color-cyan-800:lab(36.5114% -17.1989 -21.6292);--color-cyan-900:lab(30.372% -13.1853 -18.7887);--color-cyan-950:lab(19.1528% -9.68757 -15.5267);--color-sky-50:lab(97.3623% -2.33802 -4.13098);--color-sky-100:lab(94.3709% -4.56053 -8.23453);--color-sky-200:lab(88.6983% -11.3978 -16.8488);--color-sky-300:lab(80.3307% -20.2945 -31.385);--color-sky-400:lab(70.687% -23.6078 -45.9483);--color-sky-500:lab(63.3038% -18.433 -51.0407);--color-sky-600:lab(51.7754% -11.4712 -49.8349);--color-sky-700:lab(41.6013% -9.10804 -42.5647);--color-sky-800:lab(35.164% -9.57692 -34.4068);--color-sky-900:lab(29.1959% -8.34689 -28.2453);--color-sky-950:lab(17.8299% -5.31271 -21.1584);--color-blue-50:lab(96.492% -1.14644 -5.11479);--color-blue-100:lab(92.0301% -2.24757 -11.6453);--color-blue-200:lab(86.15% -4.04379 -21.0797);--color-blue-300:lab(77.5052% -6.4629 -36.42);--color-blue-400:lab(65.0361% -1.42065 -56.9802);--color-blue-500:lab(54.1736% 13.3369 -74.6839);--color-blue-600:lab(44.0605% 29.0279 -86.0352);--color-blue-700:lab(36.9089% 35.0961 -85.6872);--color-blue-800:lab(30.2514% 27.7853 -70.2699);--color-blue-900:lab(26.1542% 15.7545 -51.5504);--color-blue-950:lab(15.6723% 8.86232 -32.2945);--color-indigo-50:lab(95.4818% .411302 -6.78529);--color-indigo-100:lab(91.6577% 1.04591 -12.7199);--color-indigo-200:lab(84.4329% 3.18977 -23.9688);--color-indigo-300:lab(74.0235% 8.54138 -41.6075);--color-indigo-400:lab(59.866% 22.4834 -64.4485);--color-indigo-500:lab(48.295% 38.3129 -81.9673);--color-indigo-600:lab(38.4009% 52.6132 -92.3857);--color-indigo-700:lab(32.4486% 49.2217 -84.6695);--color-indigo-800:lab(26.6645% 37.9804 -68.6402);--color-indigo-900:lab(23.3911% 24.6978 -50.4718);--color-indigo-950:lab(12.4853% 14.9672 -31.3418);--color-violet-50:lab(96.2416% 2.28849 -5.51657);--color-violet-100:lab(93.0838% 4.35197 -9.88284);--color-violet-200:lab(87.0888% 8.53688 -19.4189);--color-violet-300:lab(76.7419% 18.3911 -37.0706);--color-violet-400:lab(62.8239% 34.9159 -60.0512);--color-violet-500:lab(49.9355% 55.1776 -81.8963);--color-violet-600:lab(41.088% 68.9966 -91.995);--color-violet-700:lab(35.2783% 67.9912 -88.793);--color-violet-800:lab(29.3188% 57.7986 -76.1493);--color-violet-900:lab(24.3783% 45.7525 -61.4902);--color-violet-950:lab(14.0706% 33.3353 -46.7553);--color-purple-50:lab(97.1627% 2.99937 -4.13398);--color-purple-100:lab(93.3333% 6.97437 -9.83434);--color-purple-200:lab(87.8405% 13.4282 -18.7159);--color-purple-300:lab(78.3298% 26.2195 -34.9499);--color-purple-400:lab(63.6946% 47.6127 -59.2066);--color-purple-500:lab(52.0183% 66.11 -78.2316);--color-purple-600:lab(43.0295% 75.21 -86.5669);--color-purple-700:lab(36.1758% 69.8525 -80.0381);--color-purple-800:lab(30.6017% 56.7637 -64.4751);--color-purple-900:lab(24.9401% 45.2703 -51.2728);--color-purple-950:lab(14.8253% 38.9005 -44.5861);--color-fuchsia-50:lab(97.1083% 4.46233 -4.09334);--color-fuchsia-100:lab(93.9419% 9.57647 -9.08735);--color-fuchsia-200:lab(87.7108% 19.9958 -18.2054);--color-fuchsia-300:lab(78.5378% 39.3533 -32.9615);--color-fuchsia-400:lab(66.1178% 66.0652 -52.4733);--color-fuchsia-500:lab(56.4256% 83.132 -64.639);--color-fuchsia-600:lab(47.5131% 83.4271 -63.0363);--color-fuchsia-700:lab(39.787% 72.2653 -53.1244);--color-fuchsia-800:lab(32.904% 60.2883 -43.6569);--color-fuchsia-900:lab(27.755% 48.6174 -34.3553);--color-fuchsia-950:lab(15.7348% 39.0235 -27.4073);--color-pink-50:lab(96.4459% 4.53997 -1.49434);--color-pink-100:lab(93.5864% 9.01193 -3.15079);--color-pink-200:lab(87.4504% 19.6 -6.46662);--color-pink-300:lab(77.8308% 38.525 -10.5394);--color-pink-400:lab(64.5597% 64.3615 -12.7988);--color-pink-500:lab(56.9303% 76.8162 -8.07021);--color-pink-600:lab(49.5493% 79.8381 2.31768);--color-pink-700:lab(42.1737% 71.8009 7.42233);--color-pink-800:lab(34.9559% 60.2885 5.99639);--color-pink-900:lab(29.4367% 49.3962 3.35757);--color-pink-950:lab(15.6116% 35.2166 3.53979);--color-rose-50:lab(96.2369% 4.94155 1.28011);--color-rose-100:lab(92.8221% 9.86832 2.60075);--color-rose-200:lab(86.806% 19.1909 4.07754);--color-rose-300:lab(76.6339% 38.3549 9.68835);--color-rose-400:lab(64.4125% 63.0291 19.2068);--color-rose-500:lab(56.101% 79.4328 31.4532);--color-rose-600:lab(49.1882% 81.577 36.0311);--color-rose-700:lab(41.1651% 71.6251 30.3087);--color-rose-800:lab(34.6481% 60.802 20.1957);--color-rose-900:lab(29.7104% 51.514 12.6253);--color-rose-950:lab(14.2323% 34.0086 9.80922);--color-slate-50:lab(98.1434% -.369519 -1.05966);--color-slate-100:lab(96.286% -.852436 -2.46847);--color-slate-200:lab(91.7353% -.998765 -4.76968);--color-slate-300:lab(84.7652% -1.94535 -7.93337);--color-slate-400:lab(65.5349% -2.25151 -14.5072);--color-slate-500:lab(48.0876% -2.03595 -16.5814);--color-slate-600:lab(35.5623% -1.74978 -15.4316);--color-slate-700:lab(26.9569% -1.47016 -15.6993);--color-slate-800:lab(16.132% -.318035 -14.6672);--color-slate-900:lab(7.78673% 1.82345 -15.0537);--color-slate-950:lab(1.76974% 1.32743 -9.28855);--color-gray-50:lab(98.2596% -.247031 -.706708);--color-gray-100:lab(96.1596% -.0823438 -1.13575);--color-gray-200:lab(91.6229% -.159115 -2.26791);--color-gray-300:lab(85.1236% -.612259 -3.7138);--color-gray-400:lab(65.9269% -.832707 -8.17473);--color-gray-500:lab(47.7841% -.393182 -10.0268);--color-gray-600:lab(35.6337% -1.58697 -10.8425);--color-gray-700:lab(27.1134% -.956401 -12.3224);--color-gray-800:lab(16.1051% -1.18239 -11.7533);--color-gray-900:lab(8.11897% .811279 -12.254);--color-gray-950:lab(1.90334% .278696 -5.48866);--color-zinc-50:lab(98.26% 0 0);--color-zinc-100:lab(96.1634% .0993311 -.364041);--color-zinc-200:lab(90.6853% .399232 -1.45452);--color-zinc-300:lab(84.9837% .601262 -2.17986);--color-zinc-400:lab(65.6464% 1.53497 -5.42429);--color-zinc-500:lab(47.8878% 1.65477 -5.77283);--color-zinc-600:lab(35.1166% 1.78212 -6.1173);--color-zinc-700:lab(26.8019% 1.35387 -4.68303);--color-zinc-800:lab(15.7305% .613764 -2.16959);--color-zinc-900:lab(8.30603% .618205 -2.16572);--color-zinc-950:lab(2.51107% .242703 -.886115);--color-neutral-50:lab(98.26% 0 0);--color-neutral-100:lab(96.52% -.0000298023 .0000119209);--color-neutral-200:lab(90.952% 0 -.0000119209);--color-neutral-300:lab(84.92% 0 -.0000119209);--color-neutral-400:lab(66.128% -.0000298023 .0000119209);--color-neutral-500:lab(48.496% 0 0);--color-neutral-600:lab(34.924% 0 0);--color-neutral-700:lab(27.036% 0 0);--color-neutral-800:lab(15.204% 0 -.00000596046);--color-neutral-900:lab(7.78201% -.0000149012 0);--color-neutral-950:lab(2.75381% 0 0);--color-stone-100:lab(96.5286% -.0991821 .364268);--color-stone-200:lab(91.055% .663072 .865579);--color-stone-300:lab(84.7909% .928015 1.59738);--color-stone-400:lab(66.2166% 1.88044 3.20326);--color-stone-500:lab(48.1164% 2.35701 4.26852);--color-stone-600:lab(35.5168% 1.08604 4.07829);--color-stone-700:lab(27.3812% 1.32917 3.57789);--color-stone-800:lab(15.0353% 1.96067 1.53427);--color-black:#000;--color-white:#fff;--spacing:.25rem;--breakpoint-2xl:96rem;--container-xs:20rem;--container-sm:24rem;--container-md:28rem;--container-lg:32rem;--container-xl:36rem;--container-2xl:42rem;--container-3xl:48rem;--container-4xl:56rem;--container-5xl:64rem;--container-6xl:72rem;--container-7xl:80rem;--text-xs:.75rem;--text-xs--line-height:calc(1 / .75);--text-sm:.875rem;--text-sm--line-height:calc(1.25 / .875);--text-base:1rem;--text-base--line-height:calc(1.5 / 1);--text-lg:1.125rem;--text-lg--line-height:calc(1.75 / 1.125);--text-xl:1.25rem;--text-xl--line-height:calc(1.75 / 1.25);--text-2xl:1.5rem;--text-2xl--line-height:calc(2 / 1.5);--text-3xl:1.875rem;--text-3xl--line-height:calc(2.25 / 1.875);--text-4xl:2.25rem;--text-4xl--line-height:calc(2.5 / 2.25);--text-5xl:3rem;--text-5xl--line-height:1;--text-6xl:3.75rem;--text-6xl--line-height:1;--text-7xl:4.5rem;--text-7xl--line-height:1;--font-weight-normal:400;--font-weight-medium:500;--font-weight-semibold:600;--font-weight-bold:700;--font-weight-extrabold:800;--font-weight-black:900;--radius-sm:calc(var(--radius) - 4px);--shadow-sm:0 1px 3px 0 #0000001a, 0 1px 2px -1px #0000001a;--ease-out:cubic-bezier(0, 0, .2, 1);--ease-in-out:cubic-bezier(.4, 0, .2, 1);--animate-spin:spin 1s linear infinite;--animate-ping:ping 1s cubic-bezier(0, 0, .2, 1) infinite;--animate-pulse:pulse 2s cubic-bezier(.4, 0, .6, 1) infinite;--animate-bounce:bounce 1s infinite;--blur-sm:8px;--blur-md:12px;--blur-xl:24px;--blur-2xl:40px;--blur-3xl:64px;--default-transition-duration:.15s;--default-transition-timing-function:cubic-bezier(.4, 0, .2, 1);--default-font-family:var(--font-sans);--default-mono-font-family:var(--font-mono);--color-border:var(--border);--color-chart-6:hsl(var(--chart-6));--background:lab(100% 0 0);--foreground:lab(2.75381% 0 0);--card:lab(100% 0 0);--card-foreground:lab(2.75381% 0 0);--popover:lab(100% 0 0);--popover-foreground:lab(2.75381% 0 0);--primary:#2a9d90;--primary-foreground:lab(98.26% 0 0);--secondary:lab(96.52% -.0000298023 .0000119209);--secondary-foreground:lab(7.78201% -.0000149012 0);--muted:lab(96.52% -.0000298023 .0000119209);--muted-foreground:lab(48.496% 0 0);--accent:lab(96.52% -.0000298023 .0000119209);--accent-foreground:lab(7.78201% -.0000149012 0);--destructive:lab(48.4493% 77.4328 61.5452);--border:lab(90.952% 0 -.0000119209);--input:lab(90.952% 0 -.0000119209);--ring:lab(66.128% -.0000298023 .0000119209);--chart-1:173 58% 39%;--chart-2:12 76% 61%;--chart-3:197 37% 24%;--chart-4:43 74% 66%;--chart-5:27 87% 67%;--chart-6:262 52% 50%;--chart-7:142 55% 42%;--chart-8:320 60% 55%;--sidebar:lab(98.26% 0 0);--sidebar-foreground:lab(2.75381% 0 0);--sidebar-primary:lab(7.78201% -.0000149012 0);--sidebar-primary-foreground:lab(98.26% 0 0);--sidebar-accent:lab(96.52% -.0000298023 .0000119209);--sidebar-accent-foreground:lab(7.78201% -.0000149012 0);--sidebar-border:lab(90.952% 0 -.0000119209);--sidebar-ring:lab(66.128% -.0000298023 .0000119209);--color-currentWebOrders:hsl(var(--chart-1));--color-currentIncompleteOrders:hsl(var(--chart-2));--color-previousWebOrders:hsl(var(--chart-3));--color-previousIncompleteOrders:hsl(var(--chart-5));}.invx *,.invx *::after,.invx *::before{ box-sizing: border-box; border: 0px solid; margin: 0px; padding: 0px; }.invx *::file-selector-button{ box-sizing: border-box; border: 0px solid; margin: 0px; padding: 0px; }.invx,.invx{ -webkit-text-size-adjust: 100%; -moz-text-size-adjust: 100%; text-size-adjust: 100%; -moz-tab-size: 4; -o-tab-size: 4; tab-size: 4; line-height: 1.5; font-family: var(--default-font-family,-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", "Noto Sans", Arial, sans-serif, "Apple Color Emoji", "Segoe UI Emoji", "Segoe UI Symbol", "Noto Color Emoji"); font-feature-settings: var(--default-font-feature-settings,normal); font-variation-settings: var(--default-font-variation-settings,normal); -webkit-tap-highlight-color: transparent; }.invx hr{ height: 0px; color: inherit; border-top-width: 1px; }.invx abbr:where([title]){ -webkit-text-decoration: underline dotted; text-decoration: underline dotted; }.invx h1,.invx h2,.invx h3,.invx h4,.invx h5,.invx h6{ font-size: inherit; font-weight: inherit; }.invx a{ color: inherit; text-decoration: inherit; }.invx b,.invx strong{ font-weight: bolder; }.invx code,.invx kbd,.invx samp,.invx pre{ font-family: var(--default-mono-font-family,ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", "Courier New", monospace); font-feature-settings: var(--default-mono-font-feature-settings,normal); font-variation-settings: var(--default-mono-font-variation-settings,normal); font-size: 1em; }.invx small{ font-size: 80%; }.invx sub,.invx sup{ vertical-align: baseline; font-size: 75%; line-height: 0; position: relative; }.invx sub{ bottom: -0.25em; }.invx sup{ top: -0.5em; }.invx table{ text-indent: 0px; border-color: inherit; border-collapse: collapse; }.invx progress{ vertical-align: baseline; }.invx summary{ display: list-item; }.invx ol,.invx ul,.invx menu{ list-style: none; }.invx img,.invx svg,.invx video,.invx canvas,.invx audio,.invx iframe,.invx embed,.invx object{ vertical-align: middle; display: block; }.invx img,.invx video{ max-width: 100%; height: auto; }.invx button,.invx input,.invx select,.invx optgroup,.invx textarea{ font: inherit; letter-spacing: inherit; color: inherit; opacity: 1; background-color: rgba(0, 0, 0, 0); border-radius: 0px; }.invx *::file-selector-button{ font: inherit; letter-spacing: inherit; color: inherit; opacity: 1; background-color: rgba(0, 0, 0, 0); border-radius: 0px; }.invx :where(select:is([multiple], [size])) optgroup{ font-weight: bolder; }.invx :where(select:is([multiple], [size])) optgroup option{ padding-inline-start: 20px; }.invx *::file-selector-button{ margin-inline-end: 4px; }.invx *::-moz-placeholder{ opacity: 1; }.invx *::placeholder{ opacity: 1; }@supports (not (-webkit-appearance:-apple-pay-button)) or (contain-intrinsic-size:1px){.invx *::-moz-placeholder{ color: currentcolor; }.invx *::placeholder{ color: currentcolor; }@supports (color:color-mix(in lab, red, red)){.invx *::-moz-placeholder{ color: color-mix(currentcolor, transparent); }.invx *::placeholder{ color: color-mix(currentcolor, transparent); }}}.invx textarea{ resize: vertical; }.invx *::-webkit-search-decoration{ -webkit-appearance: none; appearance: none; }.invx *::-webkit-date-and-time-value{ min-height: 1lh; text-align: inherit; }.invx *::-webkit-datetime-edit{ display: inline-flex; }.invx *::-webkit-datetime-edit-fields-wrapper{ padding: 0px; }.invx *::-webkit-datetime-edit{ padding-block: 0px; }.invx *::-webkit-datetime-edit-year-field{ padding-block: 0px; }.invx *::-webkit-datetime-edit-month-field{ padding-block: 0px; }.invx *::-webkit-datetime-edit-day-field{ padding-block: 0px; }.invx *::-webkit-datetime-edit-hour-field{ padding-block: 0px; }.invx *::-webkit-datetime-edit-minute-field{ padding-block: 0px; }.invx *::-webkit-datetime-edit-second-field{ padding-block: 0px; }.invx *::-webkit-datetime-edit-millisecond-field{ padding-block: 0px; }.invx *::-webkit-datetime-edit-meridiem-field{ padding-block: 0px; }.invx *::-webkit-calendar-picker-indicator{ line-height: 1; }.invx button,.invx input:where([type="button"], [type="reset"], [type="submit"]){ -webkit-appearance: button; -moz-appearance: button; appearance: button; }.invx *::file-selector-button{ -webkit-appearance: button; -moz-appearance: button; appearance: button; }.invx *::-webkit-inner-spin-button{ height: auto; }.invx *::-webkit-outer-spin-button{ height: auto; }.invx [hidden]:where(:not([hidden="until-found"])){ display: none !important; }.invx *{ border-color: var(--border); outline-color: var(--ring); }@supports (color:color-mix(in lab, red, red)){.invx *{ outline-color: color-mix(in oklab, var(--ring) 50%, transparent); }}.invx *::after,.invx *::before{ border-color: var(--border,currentColor); }.invx *::file-selector-button{ border-color: var(--border,currentColor); }.invx{ background-color: var(--background); color: var(--foreground); --heatmap-zero: #ddd; --heatmap-1: #ccfbf1; --heatmap-2: #99f6e4; --heatmap-3: #14b8a6; --heatmap-4: #0f766e; }.invx .v2-theme{ --heatmap-1: #f3e8ff; --heatmap-2: #d8b4fe; --heatmap-3: #a855f7; --heatmap-4: #6b21a8; }@keyframes swipe-out-left{ 
  0% { transform: var(--y) translateX(var(--swipe-amount-x)); opacity: 1; }
  100% { transform: var(--y) translateX(calc(var(--swipe-amount-x) - 100%)); opacity: 0; }
}@keyframes swipe-out-right{ 
  0% { transform: var(--y) translateX(var(--swipe-amount-x)); opacity: 1; }
  100% { transform: var(--y) translateX(calc(var(--swipe-amount-x) + 100%)); opacity: 0; }
}@keyframes swipe-out-up{ 
  0% { transform: var(--y) translateY(var(--swipe-amount-y)); opacity: 1; }
  100% { transform: var(--y) translateY(calc(var(--swipe-amount-y) - 100%)); opacity: 0; }
}@keyframes swipe-out-down{ 
  0% { transform: var(--y) translateY(var(--swipe-amount-y)); opacity: 1; }
  100% { transform: var(--y) translateY(calc(var(--swipe-amount-y) + 100%)); opacity: 0; }
}@keyframes sonner-fade-in{ 
  0% { opacity: 0; transform: scale(0.8); }
  100% { opacity: 1; transform: scale(1); }
}@keyframes sonner-fade-out{ 
  0% { opacity: 1; transform: scale(1); }
  100% { opacity: 0; transform: scale(0.8); }
}@keyframes sonner-spin{ 
  0% { opacity: 1; }
  100% { opacity: 0.15; }
}@keyframes steam-1{ 
  0%, 100% { opacity: 0; transform: translateY(0px) scale(1); }
  50% { opacity: 1; transform: translateY(-8px) scale(1.1); }
}@keyframes steam-2{ 
  0%, 100% { opacity: 0; transform: translateY(0px) scale(1); }
  50% { opacity: 1; transform: translateY(-12px) scale(1.2); }
}@keyframes steam-3{ 
  0%, 100% { opacity: 0; transform: translateY(0px) scale(1); }
  50% { opacity: 1; transform: translateY(-8px) scale(1.1); }
}@keyframes fadeIn{ 
  0% { opacity: 0; }
  100% { opacity: 1; }
}@keyframes fadeOut{ 
  100% { opacity: 0; }
}@keyframes slideFromBottom{ 
  0% { transform: translate3d(0,var(--initial-transform,100%),0); }
  100% { transform: translate3d(0px, 0px, 0px); }
}@keyframes slideToBottom{ 
  100% { transform: translate3d(0,var(--initial-transform,100%),0); }
}@keyframes slideFromTop{ 
  0% { transform: translate3d(0,calc(var(--initial-transform,100%) * -1),0); }
  100% { transform: translate3d(0px, 0px, 0px); }
}@keyframes slideToTop{ 
  100% { transform: translate3d(0,calc(var(--initial-transform,100%) * -1),0); }
}@keyframes slideFromLeft{ 
  0% { transform: translate3d(calc(var(--initial-transform,100%) * -1),0,0); }
  100% { transform: translate3d(0px, 0px, 0px); }
}@keyframes slideToLeft{ 
  100% { transform: translate3d(calc(var(--initial-transform,100%) * -1),0,0); }
}@keyframes slideFromRight{ 
  0% { transform: translate3d(var(--initial-transform,100%),0,0); }
  100% { transform: translate3d(0px, 0px, 0px); }
}@keyframes slideToRight{ 
  100% { transform: translate3d(var(--initial-transform,100%),0,0); }
}.invx .pointer-events-auto{ pointer-events: auto; }.invx .pointer-events-none{ pointer-events: none; }.invx .sr-only{ clip-path: inset(50%); white-space: nowrap; border-width: 0px; width: 1px; height: 1px; margin: -1px; padding: 0px; position: absolute; overflow: hidden; }.invx .absolute{ position: absolute; }.invx .relative{ position: relative; }.invx .sticky{ position: sticky; }.invx .inset-y-0{ inset-block: 0px; }.invx .top-0{ top: 0px; }.invx .top-1\/2{ top: 50%; }.invx .top-1\/3{ top: 33.3333%; }.invx .top-20{ top: calc(var(--spacing) * 20); }.invx .right-0{ right: 0px; }.invx .right-3{ right: calc(var(--spacing) * 3); }.invx .left-0{ left: 0px; }.invx .left-2\.5{ left: calc(var(--spacing) * 2.5); }.invx .left-3{ left: calc(var(--spacing) * 3); }.invx .z-10{ z-index: 10; }.invx .z-20{ z-index: 20; }.invx .z-30{ z-index: 30; }.invx .z-\[1\]{ z-index: 1; }.invx .col-span-2{ grid-column: span 2 / span 2; }.invx .container{ width: 100%; }@media (min-width: 40rem){.invx .container{ max-width: 40rem; }}@media (min-width: 48rem){.invx .container{ max-width: 48rem; }}@media (min-width: 64rem){.invx .container{ max-width: 64rem; }}@media (min-width: 80rem){.invx .container{ max-width: 80rem; }}@media (min-width: 96rem){.invx .container{ max-width: 96rem; }}.invx .mx-2{ margin-inline: calc(var(--spacing) * 2); }.invx .mx-3{ margin-inline: calc(var(--spacing) * 3); }.invx .mx-auto{ margin-inline: auto; }.invx .-mt-1{ margin-top: calc(var(--spacing) * -1); }.invx .mt-0\.5{ margin-top: calc(var(--spacing) * .5); }.invx .mt-1{ margin-top: var(--spacing); }.invx .mt-1\.5{ margin-top: calc(var(--spacing) * 1.5); }.invx .mt-2{ margin-top: calc(var(--spacing) * 2); }.invx .mt-4{ margin-top: calc(var(--spacing) * 4); }.invx .mr-1{ margin-right: var(--spacing); }.invx .mr-1\.5{ margin-right: calc(var(--spacing) * 1.5); }.invx .mr-2{ margin-right: calc(var(--spacing) * 2); }.invx .mb-0\.5{ margin-bottom: calc(var(--spacing) * .5); }.invx .mb-1{ margin-bottom: var(--spacing); }.invx .mb-2{ margin-bottom: calc(var(--spacing) * 2); }.invx .mb-4{ margin-bottom: calc(var(--spacing) * 4); }.invx .mb-8{ margin-bottom: calc(var(--spacing) * 8); }.invx .-ml-3{ margin-left: calc(var(--spacing) * -3); }.invx .ml-1{ margin-left: var(--spacing); }.invx .ml-2{ margin-left: calc(var(--spacing) * 2); }.invx .ml-auto{ margin-left: auto; }.invx .line-clamp-2{ -webkit-line-clamp: 2; -webkit-box-orient: vertical; display: -webkit-box; overflow: hidden; }.invx .block{ display: block; }.invx .flex{ display: flex; }.invx .grid{ display: grid; }.invx .hidden{ display: none; }.invx .inline-flex{ display: inline-flex; }.invx .size-3{ width: calc(var(--spacing) * 3); height: calc(var(--spacing) * 3); }.invx .h-0{ height: 0px; }.invx .h-2\.5{ height: calc(var(--spacing) * 2.5); }.invx .h-3{ height: calc(var(--spacing) * 3); }.invx .h-3\.5{ height: calc(var(--spacing) * 3.5); }.invx .h-4{ height: calc(var(--spacing) * 4); }.invx .h-4\.5{ height: calc(var(--spacing) * 4.5); }.invx .h-5{ height: calc(var(--spacing) * 5); }.invx .h-6{ height: calc(var(--spacing) * 6); }.invx .h-7{ height: calc(var(--spacing) * 7); }.invx .h-8{ height: calc(var(--spacing) * 8); }.invx .h-8\.5{ height: calc(var(--spacing) * 8.5); }.invx .h-9{ height: calc(var(--spacing) * 9); }.invx .h-10{ height: calc(var(--spacing) * 10); }.invx .h-12{ height: calc(var(--spacing) * 12); }.invx .h-20{ height: calc(var(--spacing) * 20); }.invx .h-\[24px\]{ height: 24px; }.invx .h-auto{ height: auto; }.invx .h-full{ height: 100%; }.invx .min-h-\[80px\]{ min-height: 80px; }.invx .w-2\.5{ width: calc(var(--spacing) * 2.5); }.invx .w-3{ width: calc(var(--spacing) * 3); }.invx .w-3\.5{ width: calc(var(--spacing) * 3.5); }.invx .w-4{ width: calc(var(--spacing) * 4); }.invx .w-4\.5{ width: calc(var(--spacing) * 4.5); }.invx .w-5{ width: calc(var(--spacing) * 5); }.invx .w-6{ width: calc(var(--spacing) * 6); }.invx .w-7{ width: calc(var(--spacing) * 7); }.invx .w-8{ width: calc(var(--spacing) * 8); }.invx .w-9{ width: calc(var(--spacing) * 9); }.invx .w-10{ width: calc(var(--spacing) * 10); }.invx .w-20{ width: calc(var(--spacing) * 20); }.invx .w-\[44px\]{ width: 44px; }.invx .w-\[70px\]{ width: 70px; }.invx .w-\[140px\]{ width: 140px; }.invx .w-fit{ width: -moz-fit-content; width: fit-content; }.invx .w-full{ width: 100%; }.invx .w-px{ width: 1px; }.invx .max-w-5xl{ max-width: var(--container-5xl); }.invx .max-w-6xl{ max-width: var(--container-6xl); }.invx .max-w-\[55\%\]{ max-width: 55%; }.invx .max-w-\[100px\]{ max-width: 100px; }.invx .max-w-\[160px\]{ max-width: 160px; }.invx .max-w-\[180px\]{ max-width: 180px; }.invx .max-w-\[200px\]{ max-width: 200px; }.invx .max-w-\[250px\]{ max-width: 250px; }.invx .max-w-\[260px\]{ max-width: 260px; }.invx .max-w-full{ max-width: 100%; }.invx .min-w-0{ min-width: 0px; }.invx .min-w-8{ min-width: calc(var(--spacing) * 8); }.invx .min-w-\[120px\]{ min-width: 120px; }.invx .min-w-\[140px\]{ min-width: 140px; }.invx .min-w-\[160px\]{ min-width: 160px; }.invx .min-w-max{ min-width: -moz-max-content; min-width: max-content; }.invx .flex-1{ flex: 1 1 0%; }.invx .shrink-0{ flex-shrink: 0; }.invx .caption-bottom{ caption-side: bottom; }.invx .-translate-y-1\/2{ --tw-translate-y: calc(calc(1 / 2 * 100%) * -1); translate: var(--tw-translate-x) var(--tw-translate-y); }.invx .transform{ transform: var(--tw-rotate-x,) var(--tw-rotate-y,) var(--tw-rotate-z,) var(--tw-skew-x,) var(--tw-skew-y,); }.invx .animate-ping{ animation: var(--animate-ping); }.invx .cursor-pointer{ cursor: pointer; }.invx .\[scrollbar-width\:none\]{ scrollbar-width: none; }.invx .\[appearance\:textfield\]{ -webkit-appearance: textfield; -moz-appearance: textfield; appearance: textfield; }.invx .grid-cols-1{ grid-template-columns: repeat(1, minmax(0px, 1fr)); }.invx .grid-cols-2{ grid-template-columns: repeat(2, minmax(0px, 1fr)); }.invx .grid-cols-3{ grid-template-columns: repeat(3, minmax(0px, 1fr)); }.invx .flex-col{ flex-direction: column; }.invx .flex-col-reverse{ flex-direction: column-reverse; }.invx .flex-row{ flex-direction: row; }.invx .flex-wrap{ flex-wrap: wrap; }.invx .items-baseline{ align-items: baseline; }.invx .items-center{ align-items: center; }.invx .items-start{ align-items: flex-start; }.invx .justify-between{ justify-content: space-between; }.invx .justify-center{ justify-content: center; }.invx .justify-end{ justify-content: flex-end; }.invx .justify-start{ justify-content: flex-start; }.invx .gap-0{ gap: 0px; }.invx .gap-0\.5{ gap: calc(var(--spacing) * .5); }.invx .gap-1{ gap: var(--spacing); }.invx .gap-1\.5{ gap: calc(var(--spacing) * 1.5); }.invx .gap-2{ gap: calc(var(--spacing) * 2); }.invx .gap-2\.5{ gap: calc(var(--spacing) * 2.5); }.invx .gap-3{ gap: calc(var(--spacing) * 3); }.invx .gap-4{ gap: calc(var(--spacing) * 4); }.invx :where(.space-y-0 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block: 0px; }.invx :where(.space-y-0\.5 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block-start: calc(calc(var(--spacing) * .5) * var(--tw-space-y-reverse)); margin-block-end: calc(calc(var(--spacing) * .5) * calc(1 - var(--tw-space-y-reverse))); }.invx :where(.space-y-1 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block-start: calc(var(--spacing) * var(--tw-space-y-reverse)); margin-block-end: calc(var(--spacing) * calc(1 - var(--tw-space-y-reverse))); }.invx :where(.space-y-1\.5 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block-start: calc(calc(var(--spacing) * 1.5) * var(--tw-space-y-reverse)); margin-block-end: calc(calc(var(--spacing) * 1.5) * calc(1 - var(--tw-space-y-reverse))); }.invx :where(.space-y-2 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block-start: calc(calc(var(--spacing) * 2) * var(--tw-space-y-reverse)); margin-block-end: calc(calc(var(--spacing) * 2) * calc(1 - var(--tw-space-y-reverse))); }.invx :where(.space-y-3 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block-start: calc(calc(var(--spacing) * 3) * var(--tw-space-y-reverse)); margin-block-end: calc(calc(var(--spacing) * 3) * calc(1 - var(--tw-space-y-reverse))); }.invx :where(.space-y-4 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block-start: calc(calc(var(--spacing) * 4) * var(--tw-space-y-reverse)); margin-block-end: calc(calc(var(--spacing) * 4) * calc(1 - var(--tw-space-y-reverse))); }.invx :where(.space-y-5 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block-start: calc(calc(var(--spacing) * 5) * var(--tw-space-y-reverse)); margin-block-end: calc(calc(var(--spacing) * 5) * calc(1 - var(--tw-space-y-reverse))); }.invx :where(.space-y-6 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block-start: calc(calc(var(--spacing) * 6) * var(--tw-space-y-reverse)); margin-block-end: calc(calc(var(--spacing) * 6) * calc(1 - var(--tw-space-y-reverse))); }.invx :where(.space-y-8 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block-start: calc(calc(var(--spacing) * 8) * var(--tw-space-y-reverse)); margin-block-end: calc(calc(var(--spacing) * 8) * calc(1 - var(--tw-space-y-reverse))); }.invx :where(.space-x-2 > :not(:last-child)){ --tw-space-x-reverse: 0; margin-inline-start: calc(calc(var(--spacing) * 2) * var(--tw-space-x-reverse)); margin-inline-end: calc(calc(var(--spacing) * 2) * calc(1 - var(--tw-space-x-reverse))); }.invx :where(.space-x-6 > :not(:last-child)){ --tw-space-x-reverse: 0; margin-inline-start: calc(calc(var(--spacing) * 6) * var(--tw-space-x-reverse)); margin-inline-end: calc(calc(var(--spacing) * 6) * calc(1 - var(--tw-space-x-reverse))); }.invx :where(.divide-y > :not(:last-child)){ --tw-divide-y-reverse: 0; border-bottom-style: var(--tw-border-style); border-top-style: var(--tw-border-style); border-top-width: calc(1px * var(--tw-divide-y-reverse)); border-bottom-width: calc(1px * calc(1 - var(--tw-divide-y-reverse))); }.invx :where(.divide-border > :not(:last-child)){ border-color: var(--border); }.invx .truncate{ text-overflow: ellipsis; white-space: nowrap; overflow: hidden; }.invx .overflow-auto{ overflow: auto; }.invx .overflow-hidden{ overflow: hidden; }.invx .overflow-x-auto{ overflow-x: auto; }.invx .overflow-y-visible{ overflow-y: visible; }.invx .rounded{ border-radius: 0.5rem; }.invx .rounded-2xl{ border-radius: calc(var(--radius) * 2); }.invx .rounded-full{ border-radius: 3.40282e+38px; }.invx .rounded-lg{ border-radius: var(--radius); }.invx .rounded-md{ border-radius: calc(var(--radius) - 2px); }.invx .rounded-none{ border-radius: 0px; }.invx .rounded-sm{ border-radius: calc(var(--radius) - 4px); }.invx .rounded-xl{ border-radius: calc(var(--radius) + 4px); }.invx .border{ border-style: var(--tw-border-style); border-width: 1px; }.invx .border-2{ border-style: var(--tw-border-style); border-width: 2px; }.invx .border-t{ border-top-style: var(--tw-border-style); border-top-width: 1px; }.invx .border-b{ border-bottom-style: var(--tw-border-style); border-bottom-width: 1px; }.invx .border-l-4{ border-left-style: var(--tw-border-style); border-left-width: 4px; }.invx .border-dashed{ --tw-border-style: dashed; border-style: dashed; }.invx .border-amber-100{ border-color: var(--color-amber-100); }.invx .border-amber-200\/60{ border-color: rgba(254, 230, 133, 0.6); border-color: color-mix(in oklab, var(--color-amber-200) 60%, transparent); }.invx .border-blue-100{ border-color: var(--color-blue-100); }.invx .border-border{ border-color: var(--border); }.invx .border-border\/40{ border-color: var(--border); border-color: color-mix(in oklab, var(--border) 40%, transparent); }.invx .border-border\/50{ border-color: var(--border); border-color: color-mix(in oklab, var(--border) 50%, transparent); }.invx .border-border\/60{ border-color: var(--border); border-color: color-mix(in oklab, var(--border) 60%, transparent); }.invx .border-border\/70{ border-color: var(--border); border-color: color-mix(in oklab, var(--border) 70%, transparent); }.invx .border-border\/80{ border-color: var(--border); border-color: color-mix(in oklab, var(--border) 80%, transparent); }.invx .border-emerald-200{ border-color: var(--color-emerald-200); }.invx .border-gray-200{ border-color: var(--color-gray-200); }.invx .border-green-200{ border-color: var(--color-green-200); }.invx .border-input{ border-color: var(--input); }.invx .border-neutral-100{ border-color: var(--color-neutral-100); }.invx .border-primary{ border-color: var(--primary); }.invx .border-primary\/20{ border-color: var(--primary); border-color: color-mix(in oklab, var(--primary) 20%, transparent); }.invx .border-primary\/40{ border-color: var(--primary); border-color: color-mix(in oklab, var(--primary) 40%, transparent); }.invx .border-purple-100{ border-color: var(--color-purple-100); }.invx .border-red-200\/60{ border-color: rgba(255, 202, 202, 0.6); border-color: color-mix(in oklab, var(--color-red-200) 60%, transparent); }.invx .border-slate-200{ border-color: var(--color-slate-200); }.invx .border-transparent{ border-color: rgba(0, 0, 0, 0); }.invx .border-violet-100{ border-color: var(--color-violet-100); }.invx .border-yellow-100\/50{ border-color: rgba(254, 249, 194, 0.5); border-color: color-mix(in oklab, var(--color-yellow-100) 50%, transparent); }.invx .border-l-amber-500{ border-left-color: var(--color-amber-500); }.invx .border-l-green-500{ border-left-color: var(--color-green-500); }.invx .border-l-purple-500{ border-left-color: var(--color-purple-500); }.invx .border-l-red-500{ border-left-color: var(--color-red-500); }.invx .border-l-yellow-400{ border-left-color: var(--color-yellow-400); }.invx .bg-amber-50{ background-color: var(--color-amber-50); }.invx .bg-amber-100{ background-color: var(--color-amber-100); }.invx .bg-background{ background-color: var(--background); }.invx .bg-background\/80{ background-color: var(--background); background-color: color-mix(in oklab, var(--background) 80%, transparent); }.invx .bg-blue-50{ background-color: var(--color-blue-50); }.invx .bg-border\/60{ background-color: var(--border); background-color: color-mix(in oklab, var(--border) 60%, transparent); }.invx .bg-card{ background-color: var(--card); }.invx .bg-destructive{ background-color: var(--destructive); }.invx .bg-green-50{ background-color: var(--color-green-50); }.invx .bg-green-100{ background-color: var(--color-green-100); }.invx .bg-muted{ background-color: var(--muted); }.invx .bg-muted\/20{ background-color: var(--muted); background-color: color-mix(in oklab, var(--muted) 20%, transparent); }.invx .bg-muted\/40{ background-color: var(--muted); background-color: color-mix(in oklab, var(--muted) 40%, transparent); }.invx .bg-neutral-50{ background-color: var(--color-neutral-50); }.invx .bg-neutral-100{ background-color: var(--color-neutral-100); }.invx .bg-orange-100{ background-color: var(--color-orange-100); }.invx .bg-primary{ background-color: var(--primary); }.invx .bg-primary\/5{ background-color: var(--primary); background-color: color-mix(in oklab, var(--primary) 5%, transparent); }.invx .bg-primary\/8{ background-color: var(--primary); background-color: color-mix(in oklab, var(--primary) 8%, transparent); }.invx .bg-primary\/10{ background-color: var(--primary); background-color: color-mix(in oklab, var(--primary) 10%, transparent); }.invx .bg-purple-50{ background-color: var(--color-purple-50); }.invx .bg-purple-100{ background-color: var(--color-purple-100); }.invx .bg-red-50{ background-color: var(--color-red-50); }.invx .bg-red-100{ background-color: var(--color-red-100); }.invx .bg-red-400{ background-color: var(--color-red-400); }.invx .bg-red-500{ background-color: var(--color-red-500); }.invx .bg-secondary,.invx .bg-secondary\/30{ background-color: var(--secondary); }.invx .bg-secondary\/30{ background-color: color-mix(in oklab, var(--secondary) 30%, transparent); }.invx .bg-slate-100{ background-color: var(--color-slate-100); }.invx .bg-transparent{ background-color: rgba(0, 0, 0, 0); }.invx .bg-violet-50{ background-color: var(--color-violet-50); }.invx .bg-white{ background-color: var(--color-white); }.invx .bg-white\/70{ background-color: rgba(255, 255, 255, 0.7); background-color: color-mix(in oklab, var(--color-white) 70%, transparent); }.invx .bg-yellow-50{ background-color: var(--color-yellow-50); }.invx .bg-linear-to-br{ --tw-gradient-position: to bottom right; --tw-gradient-position: to bottom right in oklab; background-image: linear-gradient(var(--tw-gradient-stops)); }.invx .bg-linear-to-l{ --tw-gradient-position: to left; --tw-gradient-position: to left in oklab; background-image: linear-gradient(var(--tw-gradient-stops)); }.invx .bg-linear-to-r{ --tw-gradient-position: to right; --tw-gradient-position: to right in oklab; background-image: linear-gradient(var(--tw-gradient-stops)); }.invx .bg-gradient-to-br{ --tw-gradient-position: to bottom right in oklab; background-image: linear-gradient(var(--tw-gradient-stops)); }.invx .from-background{ --tw-gradient-from: var(--background); --tw-gradient-stops: var(--tw-gradient-via-stops,var(--tw-gradient-position), var(--tw-gradient-from) var(--tw-gradient-from-position), var(--tw-gradient-to) var(--tw-gradient-to-position)); }.invx .from-gray-50{ --tw-gradient-from: var(--color-gray-50); --tw-gradient-stops: var(--tw-gradient-via-stops,var(--tw-gradient-position), var(--tw-gradient-from) var(--tw-gradient-from-position), var(--tw-gradient-to) var(--tw-gradient-to-position)); }.invx .from-purple-50\/70{ --tw-gradient-from: #faf5ffb3; --tw-gradient-from: color-mix(in oklab, var(--color-purple-50) 70%, transparent); --tw-gradient-stops: var(--tw-gradient-via-stops,var(--tw-gradient-position), var(--tw-gradient-from) var(--tw-gradient-from-position), var(--tw-gradient-to) var(--tw-gradient-to-position)); }.invx .to-gray-100{ --tw-gradient-to: var(--color-gray-100); --tw-gradient-stops: var(--tw-gradient-via-stops,var(--tw-gradient-position), var(--tw-gradient-from) var(--tw-gradient-from-position), var(--tw-gradient-to) var(--tw-gradient-to-position)); }.invx .to-transparent{ --tw-gradient-to: transparent; --tw-gradient-stops: var(--tw-gradient-via-stops,var(--tw-gradient-position), var(--tw-gradient-from) var(--tw-gradient-from-position), var(--tw-gradient-to) var(--tw-gradient-to-position)); }.invx .to-white{ --tw-gradient-to: var(--color-white); --tw-gradient-stops: var(--tw-gradient-via-stops,var(--tw-gradient-position), var(--tw-gradient-from) var(--tw-gradient-from-position), var(--tw-gradient-to) var(--tw-gradient-to-position)); }.invx .fill-amber-500{ fill: var(--color-amber-500); }.invx .p-0{ padding: 0px; }.invx .p-0\.5{ padding: calc(var(--spacing) * .5); }.invx .p-1{ padding: var(--spacing); }.invx .p-2{ padding: calc(var(--spacing) * 2); }.invx .p-2\.5{ padding: calc(var(--spacing) * 2.5); }.invx .p-3{ padding: calc(var(--spacing) * 3); }.invx .p-3\.5{ padding: calc(var(--spacing) * 3.5); }.invx .p-4{ padding: calc(var(--spacing) * 4); }.invx .p-5{ padding: calc(var(--spacing) * 5); }.invx .p-6{ padding: calc(var(--spacing) * 6); }.invx .px-0{ padding-inline: 0px; }.invx .px-0\.5{ padding-inline: calc(var(--spacing) * .5); }.invx .px-1\.5{ padding-inline: calc(var(--spacing) * 1.5); }.invx .px-2{ padding-inline: calc(var(--spacing) * 2); }.invx .px-2\!{ padding-inline: calc(var(--spacing) * 2) !important; }.invx .px-2\.5{ padding-inline: calc(var(--spacing) * 2.5); }.invx .px-3{ padding-inline: calc(var(--spacing) * 3); }.invx .px-3\.5{ padding-inline: calc(var(--spacing) * 3.5); }.invx .px-4{ padding-inline: calc(var(--spacing) * 4); }.invx .px-6{ padding-inline: calc(var(--spacing) * 6); }.invx .py-0{ padding-block: 0px; }.invx .py-0\.5{ padding-block: calc(var(--spacing) * .5); }.invx .py-1{ padding-block: var(--spacing); }.invx .py-1\.5{ padding-block: calc(var(--spacing) * 1.5); }.invx .py-2{ padding-block: calc(var(--spacing) * 2); }.invx .py-3{ padding-block: calc(var(--spacing) * 3); }.invx .py-4{ padding-block: calc(var(--spacing) * 4); }.invx .py-6{ padding-block: calc(var(--spacing) * 6); }.invx .py-8{ padding-block: calc(var(--spacing) * 8); }.invx .pt-0{ padding-top: 0px; }.invx .pt-0\.5{ padding-top: calc(var(--spacing) * .5); }.invx .pt-4{ padding-top: calc(var(--spacing) * 4); }.invx .pt-6{ padding-top: calc(var(--spacing) * 6); }.invx .pr-0\.5{ padding-right: calc(var(--spacing) * .5); }.invx .pr-2{ padding-right: calc(var(--spacing) * 2); }.invx .pr-7{ padding-right: calc(var(--spacing) * 7); }.invx .pr-8{ padding-right: calc(var(--spacing) * 8); }.invx .pr-12{ padding-right: calc(var(--spacing) * 12); }.invx .pb-1{ padding-bottom: var(--spacing); }.invx .pb-2{ padding-bottom: calc(var(--spacing) * 2); }.invx .pb-3{ padding-bottom: calc(var(--spacing) * 3); }.invx .pb-4{ padding-bottom: calc(var(--spacing) * 4); }.invx .pb-6{ padding-bottom: calc(var(--spacing) * 6); }.invx .pb-28{ padding-bottom: calc(var(--spacing) * 28); }.invx .pl-3{ padding-left: calc(var(--spacing) * 3); }.invx .pl-7{ padding-left: calc(var(--spacing) * 7); }.invx .pl-8{ padding-left: calc(var(--spacing) * 8); }.invx .text-center{ text-align: center; }.invx .text-left{ text-align: left; }.invx .text-right{ text-align: right; }.invx .align-middle{ vertical-align: middle; }.invx .font-mono{ font-family: var(--font-mono); }.invx .text-2xl{ font-size: var(--text-2xl); line-height: var(--tw-leading,var(--text-2xl--line-height)); }.invx .text-3xl{ font-size: var(--text-3xl); line-height: var(--tw-leading,var(--text-3xl--line-height)); }.invx .text-base{ font-size: var(--text-base); line-height: var(--tw-leading,var(--text-base--line-height)); }.invx .text-lg{ font-size: var(--text-lg); line-height: var(--tw-leading,var(--text-lg--line-height)); }.invx .text-sm{ font-size: var(--text-sm); line-height: var(--tw-leading,var(--text-sm--line-height)); }.invx .text-xl{ font-size: var(--text-xl); line-height: var(--tw-leading,var(--text-xl--line-height)); }.invx .text-xs{ font-size: var(--text-xs); line-height: var(--tw-leading,var(--text-xs--line-height)); }.invx .text-\[9px\]{ font-size: 9px; }.invx .text-\[10px\]{ font-size: 10px; }.invx .text-\[11px\]{ font-size: 11px; }.invx .leading-none{ --tw-leading: 1; line-height: 1; }.invx .leading-relaxed{ --tw-leading: var(--leading-relaxed); line-height: var(--leading-relaxed); }.invx .font-bold{ --tw-font-weight: var(--font-weight-bold); font-weight: var(--font-weight-bold); }.invx .font-extrabold{ --tw-font-weight: var(--font-weight-extrabold); font-weight: var(--font-weight-extrabold); }.invx .font-medium{ --tw-font-weight: var(--font-weight-medium); font-weight: var(--font-weight-medium); }.invx .font-normal{ --tw-font-weight: var(--font-weight-normal); font-weight: var(--font-weight-normal); }.invx .font-semibold{ --tw-font-weight: var(--font-weight-semibold); font-weight: var(--font-weight-semibold); }.invx .tracking-tight{ --tw-tracking: var(--tracking-tight); letter-spacing: var(--tracking-tight); }.invx .tracking-wider{ --tw-tracking: var(--tracking-wider); letter-spacing: var(--tracking-wider); }.invx .whitespace-nowrap{ white-space: nowrap; }.invx .text-amber-500{ color: var(--color-amber-500); }.invx .text-amber-600{ color: var(--color-amber-600); }.invx .text-amber-800{ color: var(--color-amber-800); }.invx .text-blue-600{ color: var(--color-blue-600); }.invx .text-blue-700{ color: var(--color-blue-700); }.invx .text-card-foreground{ color: var(--card-foreground); }.invx .text-destructive{ color: var(--destructive); }.invx .text-destructive-foreground{ color: var(--destructive-foreground); }.invx .text-emerald-600{ color: var(--color-emerald-600); }.invx .text-emerald-700{ color: var(--color-emerald-700); }.invx .text-foreground{ color: var(--foreground); }.invx .text-gray-400{ color: var(--color-gray-400); }.invx .text-green-500{ color: var(--color-green-500); }.invx .text-green-600{ color: var(--color-green-600); }.invx .text-green-700{ color: var(--color-green-700); }.invx .text-muted-foreground{ color: var(--muted-foreground); }.invx .text-muted-foreground\/60{ color: var(--muted-foreground); color: color-mix(in oklab, var(--muted-foreground) 60%, transparent); }.invx .text-neutral-600{ color: var(--color-neutral-600); }.invx .text-neutral-700{ color: var(--color-neutral-700); }.invx .text-neutral-800{ color: var(--color-neutral-800); }.invx .text-neutral-900{ color: var(--color-neutral-900); }.invx .text-orange-600{ color: var(--color-orange-600); }.invx .text-primary{ color: var(--primary); }.invx .text-primary-foreground{ color: var(--primary-foreground); }.invx .text-primary\/70{ color: var(--primary); color: color-mix(in oklab, var(--primary) 70%, transparent); }.invx .text-purple-500{ color: var(--color-purple-500); }.invx .text-purple-600{ color: var(--color-purple-600); }.invx .text-red-500{ color: var(--color-red-500); }.invx .text-red-600{ color: var(--color-red-600); }.invx .text-red-800{ color: var(--color-red-800); }.invx .text-secondary-foreground{ color: var(--secondary-foreground); }.invx .text-slate-600{ color: var(--color-slate-600); }.invx .text-slate-700{ color: var(--color-slate-700); }.invx .text-violet-600{ color: var(--color-violet-600); }.invx .text-violet-700{ color: var(--color-violet-700); }.invx .text-yellow-800{ color: var(--color-yellow-800); }.invx .uppercase{ text-transform: uppercase; }.invx .tabular-nums{ --tw-numeric-spacing: tabular-nums; font-variant-numeric: var(--tw-ordinal,) var(--tw-slashed-zero,) var(--tw-numeric-figure,) var(--tw-numeric-spacing,) var(--tw-numeric-fraction,); }.invx .underline{ text-decoration-line: underline; }.invx .underline-offset-2{ text-underline-offset: 2px; }.invx .opacity-0{ opacity: 0; }.invx .opacity-50{ opacity: 0.5; }.invx .opacity-60{ opacity: 0.6; }.invx .opacity-75{ opacity: 0.75; }.invx .shadow-2xs{ --tw-shadow: 0 1px var(--tw-shadow-color,#0000000d); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .shadow-\[-6px_0_8px_-6px_rgb\(0_0_0\/0\.15\)\]{ --tw-shadow: -6px 0 8px -6px var(--tw-shadow-color,#00000026); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .shadow-lg{ --tw-shadow: 0 10px 15px -3px var(--tw-shadow-color,#0000001a), 0 4px 6px -4px var(--tw-shadow-color,#0000001a); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .shadow-md{ --tw-shadow: 0 4px 6px -1px var(--tw-shadow-color,#0000001a), 0 2px 4px -2px var(--tw-shadow-color,#0000001a); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .shadow-sm{ --tw-shadow: 0 1px 3px 0 var(--tw-shadow-color,#0000001a), 0 1px 2px -1px var(--tw-shadow-color,#0000001a); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .shadow-xs{ --tw-shadow: 0 1px 2px 0 var(--tw-shadow-color,#0000000d); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .ring-0{ --tw-ring-shadow: var(--tw-ring-inset,) 0 0 0 calc(0px + var(--tw-ring-offset-width)) var(--tw-ring-color,currentcolor); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .ring-1{ --tw-ring-shadow: var(--tw-ring-inset,) 0 0 0 calc(1px + var(--tw-ring-offset-width)) var(--tw-ring-color,currentcolor); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .ring-amber-200{ --tw-ring-color: var(--color-amber-200); }.invx .ring-border\/40{ --tw-ring-color: var(--border); --tw-ring-color: color-mix(in oklab, var(--border) 40%, transparent); }.invx .ring-border\/50{ --tw-ring-color: var(--border); --tw-ring-color: color-mix(in oklab, var(--border) 50%, transparent); }.invx .ring-primary\/30{ --tw-ring-color: var(--primary); --tw-ring-color: color-mix(in oklab, var(--primary) 30%, transparent); }.invx .ring-offset-background{ --tw-ring-offset-color: var(--background); }.invx .transition-all{ transition-property: all; transition-timing-function: var(--tw-ease,var(--default-transition-timing-function)); transition-duration: var(--tw-duration,var(--default-transition-duration)); }.invx .transition-colors{ transition-property: color, background-color, border-color, outline-color, text-decoration-color, fill, stroke, --tw-gradient-from, --tw-gradient-via, --tw-gradient-to; transition-timing-function: var(--tw-ease,var(--default-transition-timing-function)); transition-duration: var(--tw-duration,var(--default-transition-duration)); }.invx .transition-opacity{ transition-property: opacity; transition-timing-function: var(--tw-ease,var(--default-transition-timing-function)); transition-duration: var(--tw-duration,var(--default-transition-duration)); }.invx .transition-shadow{ transition-property: box-shadow; transition-timing-function: var(--tw-ease,var(--default-transition-timing-function)); transition-duration: var(--tw-duration,var(--default-transition-duration)); }.invx .transition-transform{ transition-property: transform, translate, scale, rotate; transition-timing-function: var(--tw-ease,var(--default-transition-timing-function)); transition-duration: var(--tw-duration,var(--default-transition-duration)); }.invx .duration-200{ --tw-duration: .2s; transition-duration: 0.2s; }.invx .duration-300{ --tw-duration: .3s; transition-duration: 0.3s; }.invx .ease-in-out{ --tw-ease: var(--ease-in-out); transition-timing-function: var(--ease-in-out); }.invx .\[-ms-overflow-style\:none\]{ }@media (hover: hover){.invx .group-hover\:text-primary:is(:where(.group):hover *){ color: var(--primary); }.invx .group-hover\:opacity-100:is(:where(.group):hover *){ opacity: 1; }}.invx .group-data-\[state\=active\]\:scale-105:is(:where(.group)[data-state="active"] *){ --tw-scale-x: 105%; --tw-scale-y: 105%; --tw-scale-z: 105%; scale: var(--tw-scale-x) var(--tw-scale-y); }.invx .group-data-\[state\=active\]\:bg-primary\/15:is(:where(.group)[data-state="active"] *){ background-color: var(--primary); background-color: color-mix(in oklab, var(--primary) 15%, transparent); }.invx .group-data-\[state\=active\]\:text-primary:is(:where(.group)[data-state="active"] *){ color: var(--primary); }.invx .peer-disabled\:cursor-not-allowed:is(:where(.peer):disabled ~ *){ cursor: not-allowed; }.invx .peer-disabled\:opacity-70:is(:where(.peer):disabled ~ *){ opacity: 0.7; }.invx .file\:border-0::file-selector-button{ border-style: var(--tw-border-style); border-width: 0px; }.invx .file\:bg-transparent::file-selector-button{ background-color: rgba(0, 0, 0, 0); }.invx .file\:text-sm::file-selector-button{ font-size: var(--text-sm); line-height: var(--tw-leading,var(--text-sm--line-height)); }.invx .file\:font-medium::file-selector-button{ --tw-font-weight: var(--font-weight-medium); font-weight: var(--font-weight-medium); }.invx .placeholder\:text-muted-foreground::-moz-placeholder{ color: var(--muted-foreground); }.invx .placeholder\:text-muted-foreground::placeholder{ color: var(--muted-foreground); }@media (hover: hover){.invx .hover\:-translate-y-0\.5:hover{ --tw-translate-y: calc(var(--spacing) * -.5); translate: var(--tw-translate-x) var(--tw-translate-y); }.invx .hover\:border-amber-500\/30:hover{ border-color: rgba(249, 156, 0, 0.3); border-color: color-mix(in oklab, var(--color-amber-500) 30%, transparent); }.invx .hover\:border-border:hover{ border-color: var(--border); }.invx .hover\:border-destructive\/30:hover{ border-color: var(--destructive); border-color: color-mix(in oklab, var(--destructive) 30%, transparent); }.invx .hover\:border-muted-foreground\/30:hover{ border-color: var(--muted-foreground); border-color: color-mix(in oklab, var(--muted-foreground) 30%, transparent); }.invx .hover\:border-primary\/45:hover{ border-color: var(--primary); border-color: color-mix(in oklab, var(--primary) 45%, transparent); }.invx .hover\:border-primary\/50:hover{ border-color: var(--primary); border-color: color-mix(in oklab, var(--primary) 50%, transparent); }.invx .hover\:bg-accent:hover,.invx .hover\:bg-accent\/50:hover{ background-color: var(--accent); }.invx .hover\:bg-accent\/50:hover{ background-color: color-mix(in oklab, var(--accent) 50%, transparent); }.invx .hover\:bg-amber-100:hover{ background-color: var(--color-amber-100); }.invx .hover\:bg-amber-200:hover{ background-color: var(--color-amber-200); }.invx .hover\:bg-amber-500\/\[0\.02\]:hover{ background-color: rgba(249, 156, 0, 0.02); background-color: color-mix(in oklab, var(--color-amber-500) 2%, transparent); }.invx .hover\:bg-background:hover{ background-color: var(--background); }.invx .hover\:bg-destructive\/10:hover{ background-color: var(--destructive); background-color: color-mix(in oklab, var(--destructive) 10%, transparent); }.invx .hover\:bg-destructive\/90:hover{ background-color: var(--destructive); background-color: color-mix(in oklab, var(--destructive) 90%, transparent); }.invx .hover\:bg-destructive\/\[0\.02\]:hover{ background-color: var(--destructive); background-color: color-mix(in oklab, var(--destructive) 2%, transparent); }.invx .hover\:bg-green-50:hover{ background-color: var(--color-green-50); }.invx .hover\:bg-muted:hover{ background-color: var(--muted); }.invx .hover\:bg-muted\/50:hover{ background-color: var(--muted); background-color: color-mix(in oklab, var(--muted) 50%, transparent); }.invx .hover\:bg-muted\/80:hover{ background-color: var(--muted); background-color: color-mix(in oklab, var(--muted) 80%, transparent); }.invx .hover\:bg-primary\/10:hover{ background-color: var(--primary); background-color: color-mix(in oklab, var(--primary) 10%, transparent); }.invx .hover\:bg-primary\/90:hover{ background-color: var(--primary); background-color: color-mix(in oklab, var(--primary) 90%, transparent); }.invx .hover\:bg-red-50:hover{ background-color: var(--color-red-50); }.invx .hover\:bg-red-200:hover{ background-color: var(--color-red-200); }.invx .hover\:bg-secondary\/80:hover{ background-color: var(--secondary); background-color: color-mix(in oklab, var(--secondary) 80%, transparent); }.invx .hover\:bg-yellow-100:hover{ background-color: var(--color-yellow-100); }.invx .hover\:text-accent-foreground:hover{ color: var(--accent-foreground); }.invx .hover\:text-amber-600:hover{ color: var(--color-amber-600); }.invx .hover\:text-destructive:hover{ color: var(--destructive); }.invx .hover\:text-foreground\/80:hover{ color: var(--foreground); color: color-mix(in oklab, var(--foreground) 80%, transparent); }.invx .hover\:text-green-600:hover{ color: var(--color-green-600); }.invx .hover\:text-muted-foreground:hover{ color: var(--muted-foreground); }.invx .hover\:text-primary:hover{ color: var(--primary); }.invx .hover\:text-red-600:hover{ color: var(--color-red-600); }.invx .hover\:underline:hover{ text-decoration-line: underline; }.invx .hover\:shadow-md:hover{ --tw-shadow: 0 4px 6px -1px var(--tw-shadow-color,#0000001a), 0 2px 4px -2px var(--tw-shadow-color,#0000001a); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .hover\:shadow-sm:hover{ --tw-shadow: 0 1px 3px 0 var(--tw-shadow-color,#0000001a), 0 1px 2px -1px var(--tw-shadow-color,#0000001a); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }}.invx .focus\:ring-2:focus{ --tw-ring-shadow: var(--tw-ring-inset,) 0 0 0 calc(2px + var(--tw-ring-offset-width)) var(--tw-ring-color,currentcolor); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .focus\:ring-ring:focus{ --tw-ring-color: var(--ring); }.invx .focus\:ring-offset-2:focus{ --tw-ring-offset-width: 2px; --tw-ring-offset-shadow: var(--tw-ring-inset,) 0 0 0 var(--tw-ring-offset-width) var(--tw-ring-offset-color); }.invx .focus\:outline-none:focus{ --tw-outline-style: none; outline-style: none; }.invx .focus-visible\:ring-2:focus-visible{ --tw-ring-shadow: var(--tw-ring-inset,) 0 0 0 calc(2px + var(--tw-ring-offset-width)) var(--tw-ring-color,currentcolor); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .focus-visible\:ring-ring:focus-visible{ --tw-ring-color: var(--ring); }.invx .focus-visible\:ring-offset-2:focus-visible{ --tw-ring-offset-width: 2px; --tw-ring-offset-shadow: var(--tw-ring-inset,) 0 0 0 var(--tw-ring-offset-width) var(--tw-ring-offset-color); }.invx .focus-visible\:ring-offset-background:focus-visible{ --tw-ring-offset-color: var(--background); }.invx .focus-visible\:outline-none:focus-visible{ --tw-outline-style: none; outline-style: none; }.invx .active\:scale-\[0\.98\]:active{ scale: 0.98; }.invx .disabled\:pointer-events-none:disabled{ pointer-events: none; }.invx .disabled\:cursor-not-allowed:disabled{ cursor: not-allowed; }.invx .disabled\:opacity-50:disabled{ opacity: 0.5; }.invx .data-\[state\=active\]\:border-\[var\(--v2-accent-border\)\][data-state="active"]{ border-color: var(--v2-accent-border); }.invx .data-\[state\=active\]\:bg-\[var\(--v2-accent-bg\)\][data-state="active"]{ background-color: var(--v2-accent-bg); }.invx .data-\[state\=active\]\:font-medium[data-state="active"]{ --tw-font-weight: var(--font-weight-medium); font-weight: var(--font-weight-medium); }.invx .data-\[state\=active\]\:text-\[var\(--v2-accent\)\][data-state="active"]{ color: var(--v2-accent); }.invx .data-\[state\=active\]\:opacity-100[data-state="active"]{ opacity: 1; }.invx .data-\[state\=active\]\:shadow-sm[data-state="active"]{ --tw-shadow: 0 1px 3px 0 var(--tw-shadow-color,#0000001a), 0 1px 2px -1px var(--tw-shadow-color,#0000001a); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .data-\[state\=checked\]\:translate-x-5[data-state="checked"]{ --tw-translate-x: calc(var(--spacing) * 5); translate: var(--tw-translate-x) var(--tw-translate-y); }.invx .data-\[state\=checked\]\:bg-primary[data-state="checked"]{ background-color: var(--primary); }.invx .data-\[state\=checked\]\:text-primary-foreground[data-state="checked"]{ color: var(--primary-foreground); }.invx .data-\[state\=on\]\:bg-background[data-state="on"]{ background-color: var(--background); }.invx .data-\[state\=on\]\:text-accent-foreground[data-state="on"]{ color: var(--accent-foreground); }.invx .data-\[state\=on\]\:shadow-xs[data-state="on"]{ --tw-shadow: 0 1px 2px 0 var(--tw-shadow-color,#0000000d); box-shadow: var(--tw-inset-shadow), var(--tw-inset-ring-shadow), var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow); }.invx .data-\[state\=open\]\:bg-accent[data-state="open"]{ background-color: var(--accent); }.invx .data-\[state\=selected\]\:bg-muted[data-state="selected"]{ background-color: var(--muted); }.invx .data-\[state\=unchecked\]\:translate-x-0[data-state="unchecked"]{ --tw-translate-x: 0px; translate: var(--tw-translate-x) var(--tw-translate-y); }.invx .data-\[state\=unchecked\]\:bg-input[data-state="unchecked"]{ background-color: var(--input); }@media (min-width: 40rem){.invx .sm\:col-span-1{ grid-column: span 1 / span 1; }.invx .sm\:mr-2{ margin-right: calc(var(--spacing) * 2); }.invx .sm\:ml-auto{ margin-left: auto; }.invx .sm\:block{ display: block; }.invx .sm\:flex{ display: flex; }.invx .sm\:grid{ display: grid; }.invx .sm\:hidden{ display: none; }.invx .sm\:inline{ display: inline; }.invx .sm\:inline-flex{ display: inline-flex; }.invx .sm\:h-4{ height: calc(var(--spacing) * 4); }.invx .sm\:h-7{ height: calc(var(--spacing) * 7); }.invx .sm\:h-8{ height: calc(var(--spacing) * 8); }.invx .sm\:h-9{ height: calc(var(--spacing) * 9); }.invx .sm\:w-4{ width: calc(var(--spacing) * 4); }.invx .sm\:w-8{ width: calc(var(--spacing) * 8); }.invx .sm\:w-56{ width: calc(var(--spacing) * 56); }.invx .sm\:w-64{ width: calc(var(--spacing) * 64); }.invx .sm\:w-auto{ width: auto; }.invx .sm\:max-w-\[400px\]{ max-width: 400px; }.invx .sm\:min-w-\[120px\]{ min-width: 120px; }.invx .sm\:flex-none{ flex: 0 0 auto; }.invx .sm\:grid-cols-2{ grid-template-columns: repeat(2, minmax(0px, 1fr)); }.invx .sm\:flex-row{ flex-direction: row; }.invx .sm\:items-center{ align-items: center; }.invx .sm\:justify-between{ justify-content: space-between; }.invx .sm\:justify-end{ justify-content: flex-end; }.invx .sm\:gap-3{ gap: calc(var(--spacing) * 3); }.invx .sm\:gap-4{ gap: calc(var(--spacing) * 4); }.invx :where(.sm\:space-y-4 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block-start: calc(calc(var(--spacing) * 4) * var(--tw-space-y-reverse)); margin-block-end: calc(calc(var(--spacing) * 4) * calc(1 - var(--tw-space-y-reverse))); }.invx :where(.sm\:space-y-6 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block-start: calc(calc(var(--spacing) * 6) * var(--tw-space-y-reverse)); margin-block-end: calc(calc(var(--spacing) * 6) * calc(1 - var(--tw-space-y-reverse))); }.invx .sm\:p-3{ padding: calc(var(--spacing) * 3); }.invx .sm\:p-4{ padding: calc(var(--spacing) * 4); }.invx .sm\:p-6{ padding: calc(var(--spacing) * 6); }.invx .sm\:px-4{ padding-inline: calc(var(--spacing) * 4); }.invx .sm\:px-6{ padding-inline: calc(var(--spacing) * 6); }.invx .sm\:py-3{ padding-block: calc(var(--spacing) * 3); }.invx .sm\:py-6{ padding-block: calc(var(--spacing) * 6); }.invx .sm\:text-2xl{ font-size: var(--text-2xl); line-height: var(--tw-leading,var(--text-2xl--line-height)); }.invx .sm\:text-3xl{ font-size: var(--text-3xl); line-height: var(--tw-leading,var(--text-3xl--line-height)); }.invx .sm\:text-base{ font-size: var(--text-base); line-height: var(--tw-leading,var(--text-base--line-height)); }.invx .sm\:text-sm{ font-size: var(--text-sm); line-height: var(--tw-leading,var(--text-sm--line-height)); }.invx .sm\:text-xs{ font-size: var(--text-xs); line-height: var(--tw-leading,var(--text-xs--line-height)); }}@media (min-width: 48rem){.invx .md\:block{ display: block; }.invx .md\:flex{ display: flex; }.invx .md\:grid{ display: grid; }.invx .md\:hidden{ display: none; }.invx .md\:grid-cols-2{ grid-template-columns: repeat(2, minmax(0px, 1fr)); }.invx .md\:grid-cols-3{ grid-template-columns: repeat(3, minmax(0px, 1fr)); }.invx .md\:flex-row{ flex-direction: row; }.invx .md\:flex-nowrap{ flex-wrap: nowrap; }.invx .md\:flex-wrap{ flex-wrap: wrap; }.invx .md\:items-center{ align-items: center; }.invx .md\:justify-between{ justify-content: space-between; }.invx .md\:justify-end{ justify-content: flex-end; }.invx .md\:pb-0{ padding-bottom: 0px; }}@media (min-width: 64rem){.invx .lg\:col-span-2{ grid-column: span 2 / span 2; }.invx .lg\:block{ display: block; }.invx .lg\:flex{ display: flex; }.invx .lg\:hidden{ display: none; }.invx .lg\:grid-cols-3{ grid-template-columns: repeat(3, minmax(0px, 1fr)); }.invx .lg\:grid-cols-4{ grid-template-columns: repeat(4, minmax(0px, 1fr)); }.invx .lg\:grid-cols-5{ grid-template-columns: repeat(5, minmax(0px, 1fr)); }.invx .lg\:gap-6{ gap: calc(var(--spacing) * 6); }.invx :where(.lg\:space-y-6 > :not(:last-child)){ --tw-space-y-reverse: 0; margin-block-start: calc(calc(var(--spacing) * 6) * var(--tw-space-y-reverse)); margin-block-end: calc(calc(var(--spacing) * 6) * calc(1 - var(--tw-space-y-reverse))); }.invx :where(.lg\:space-x-8 > :not(:last-child)){ --tw-space-x-reverse: 0; margin-inline-start: calc(calc(var(--spacing) * 8) * var(--tw-space-x-reverse)); margin-inline-end: calc(calc(var(--spacing) * 8) * calc(1 - var(--tw-space-x-reverse))); }}@media (min-width: 80rem){.invx .xl\:col-span-2{ grid-column: span 2 / span 2; }.invx .xl\:grid-cols-4{ grid-template-columns: repeat(4, minmax(0px, 1fr)); }.invx .xl\:grid-cols-6{ grid-template-columns: repeat(6, minmax(0px, 1fr)); }.invx .xl\:grid-cols-8{ grid-template-columns: repeat(8, minmax(0px, 1fr)); }}@property --tw-animation-delay{ syntax: "*"; inherits: false; initial-value: 0s; }@property --tw-animation-direction{ syntax: "*"; inherits: false; initial-value: normal; }@property --tw-animation-duration{ syntax: "*"; inherits: false; }@property --tw-animation-fill-mode{ syntax: "*"; inherits: false; initial-value: none; }@property --tw-animation-iteration-count{ syntax: "*"; inherits: false; initial-value: 1; }@property --tw-enter-blur{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-enter-opacity{ syntax: "*"; inherits: false; initial-value: 1; }@property --tw-enter-rotate{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-enter-scale{ syntax: "*"; inherits: false; initial-value: 1; }@property --tw-enter-translate-x{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-enter-translate-y{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-exit-blur{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-exit-opacity{ syntax: "*"; inherits: false; initial-value: 1; }@property --tw-exit-rotate{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-exit-scale{ syntax: "*"; inherits: false; initial-value: 1; }@property --tw-exit-translate-x{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-exit-translate-y{ syntax: "*"; inherits: false; initial-value: 0; }@keyframes ask-shimmer{ 
  0% { background-position: 0% center; }
  100% { background-position: 200% center; }
}@keyframes ai-text-shimmer{ 
  0% { background-position: 150% center; }
  100% { background-position: -50% center; }
}@keyframes panel-arrow-nudge-left{ 
  40% { transform: translate(-1.5px); }
}@keyframes panel-arrow-nudge-right{ 
  40% { transform: translate(1.5px); }
}@keyframes pbx-call-chevron{ 
  0%, 100% { opacity: 0.35; transform: translate(5px); }
  40% { opacity: 1; transform: translate(-3px); }
  70% { opacity: 0.35; transform: translate(-7px); }
}@keyframes guide-motion-step{ 
  0%, 12% { opacity: 0.3; }
  22%, 78% { opacity: 1; }
  100% { opacity: 0.3; }
}@keyframes guide-motion-leave{ 
  0%, 30% { opacity: 1; transform: translate(0px); }
  55%, 100% { opacity: 0.15; transform: translate(12px); }
}@keyframes guide-motion-enter{ 
  0%, 30% { opacity: 0; transform: translate(-12px); }
  55%, 100% { opacity: 1; transform: translate(0px); }
}@keyframes guide-motion-fade{ 
  0%, 35% { opacity: 1; }
  70%, 100% { opacity: 0.12; }
}@keyframes guide-motion-grow{ 
  0%, 20% { transform: scaleY(0.82); }
  45%, 100% { transform: scaleY(1); }
}@keyframes guide-motion-dash{ 
  100% { stroke-dashoffset: -24px; }
}@keyframes v2-peek-label-in{ 
  0% { opacity: 0; }
  100% { opacity: 1; }
}@keyframes v2-peek-label-out{ 
  0% { opacity: 1; }
  100% { opacity: 0; }
}@property --tw-border-spacing-x{ syntax: "<length>"; inherits: false; initial-value: 0; }@property --tw-border-spacing-y{ syntax: "<length>"; inherits: false; initial-value: 0; }@property --tw-translate-x{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-translate-y{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-translate-z{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-scale-x{ syntax: "*"; inherits: false; initial-value: 1; }@property --tw-scale-y{ syntax: "*"; inherits: false; initial-value: 1; }@property --tw-scale-z{ syntax: "*"; inherits: false; initial-value: 1; }@property --tw-rotate-x{ syntax: "*"; inherits: false; }@property --tw-rotate-y{ syntax: "*"; inherits: false; }@property --tw-rotate-z{ syntax: "*"; inherits: false; }@property --tw-skew-x{ syntax: "*"; inherits: false; }@property --tw-skew-y{ syntax: "*"; inherits: false; }@property --tw-scrollbar-thumb{ syntax: "<color>"; inherits: false; initial-value: #0000; }@property --tw-scrollbar-track{ syntax: "<color>"; inherits: false; initial-value: #0000; }@property --tw-space-y-reverse{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-space-x-reverse{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-divide-x-reverse{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-border-style{ syntax: "*"; inherits: false; initial-value: solid; }@property --tw-divide-y-reverse{ syntax: "*"; inherits: false; initial-value: 0; }@property --tw-gradient-position{ syntax: "*"; inherits: false; }@property --tw-gradient-from{ syntax: "<color>"; inherits: false; initial-value: #0000; }@property --tw-gradient-via{ syntax: "<color>"; inherits: false; initial-value: #0000; }@property --tw-gradient-to{ syntax: "<color>"; inherits: false; initial-value: #0000; }@property --tw-gradient-stops{ syntax: "*"; inherits: false; }@property --tw-gradient-via-stops{ syntax: "*"; inherits: false; }@property --tw-gradient-from-position{ syntax: "<length-percentage>"; inherits: false; initial-value: 0%; }@property --tw-gradient-via-position{ syntax: "<length-percentage>"; inherits: false; initial-value: 50%; }@property --tw-gradient-to-position{ syntax: "<length-percentage>"; inherits: false; initial-value: 100%; }@property --tw-leading{ syntax: "*"; inherits: false; }@property --tw-font-weight{ syntax: "*"; inherits: false; }@property --tw-tracking{ syntax: "*"; inherits: false; }@property --tw-ordinal{ syntax: "*"; inherits: false; }@property --tw-slashed-zero{ syntax: "*"; inherits: false; }@property --tw-numeric-figure{ syntax: "*"; inherits: false; }@property --tw-numeric-spacing{ syntax: "*"; inherits: false; }@property --tw-numeric-fraction{ syntax: "*"; inherits: false; }@property --tw-shadow{ syntax: "*"; inherits: false; initial-value: 0 0 #0000; }@property --tw-shadow-color{ syntax: "*"; inherits: false; }@property --tw-shadow-alpha{ syntax: "<percentage>"; inherits: false; initial-value: 100%; }@property --tw-inset-shadow{ syntax: "*"; inherits: false; initial-value: 0 0 #0000; }@property --tw-inset-shadow-color{ syntax: "*"; inherits: false; }@property --tw-inset-shadow-alpha{ syntax: "<percentage>"; inherits: false; initial-value: 100%; }@property --tw-ring-color{ syntax: "*"; inherits: false; }@property --tw-ring-shadow{ syntax: "*"; inherits: false; initial-value: 0 0 #0000; }@property --tw-inset-ring-color{ syntax: "*"; inherits: false; }@property --tw-inset-ring-shadow{ syntax: "*"; inherits: false; initial-value: 0 0 #0000; }@property --tw-ring-inset{ syntax: "*"; inherits: false; }@property --tw-ring-offset-width{ syntax: "<length>"; inherits: false; initial-value: 0; }@property --tw-ring-offset-color{ syntax: "*"; inherits: false; initial-value: #fff; }@property --tw-ring-offset-shadow{ syntax: "*"; inherits: false; initial-value: 0 0 #0000; }@property --tw-outline-style{ syntax: "*"; inherits: false; initial-value: solid; }@property --tw-blur{ syntax: "*"; inherits: false; }@property --tw-brightness{ syntax: "*"; inherits: false; }@property --tw-contrast{ syntax: "*"; inherits: false; }@property --tw-grayscale{ syntax: "*"; inherits: false; }@property --tw-hue-rotate{ syntax: "*"; inherits: false; }@property --tw-invert{ syntax: "*"; inherits: false; }@property --tw-opacity{ syntax: "*"; inherits: false; }@property --tw-saturate{ syntax: "*"; inherits: false; }@property --tw-sepia{ syntax: "*"; inherits: false; }@property --tw-drop-shadow{ syntax: "*"; inherits: false; }@property --tw-drop-shadow-color{ syntax: "*"; inherits: false; }@property --tw-drop-shadow-alpha{ syntax: "<percentage>"; inherits: false; initial-value: 100%; }@property --tw-drop-shadow-size{ syntax: "*"; inherits: false; }@property --tw-backdrop-blur{ syntax: "*"; inherits: false; }@property --tw-backdrop-brightness{ syntax: "*"; inherits: false; }@property --tw-backdrop-contrast{ syntax: "*"; inherits: false; }@property --tw-backdrop-grayscale{ syntax: "*"; inherits: false; }@property --tw-backdrop-hue-rotate{ syntax: "*"; inherits: false; }@property --tw-backdrop-invert{ syntax: "*"; inherits: false; }@property --tw-backdrop-opacity{ syntax: "*"; inherits: false; }@property --tw-backdrop-saturate{ syntax: "*"; inherits: false; }@property --tw-backdrop-sepia{ syntax: "*"; inherits: false; }@property --tw-duration{ syntax: "*"; inherits: false; }@property --tw-ease{ syntax: "*"; inherits: false; }@property --tw-content{ syntax: "*"; inherits: false; initial-value: ""; }@keyframes spin{ 
  100% { transform: rotate(360deg); }
}@keyframes ping{ 
  75%, 100% { opacity: 0; transform: scale(2); }
}@keyframes pulse{ 
  50% { opacity: 0.5; }
}@keyframes bounce{ 
  0%, 100% { animation-timing-function: cubic-bezier(0.8, 0, 1, 1); transform: translateY(-25%); }
  50% { animation-timing-function: cubic-bezier(0, 0, 0.2, 1); transform: none; }
}@keyframes enter{ 
  0% { opacity: var(--tw-enter-opacity,1); transform: translate3d(var(--tw-enter-translate-x,0),var(--tw-enter-translate-y,0),0)scale3d(var(--tw-enter-scale,1),var(--tw-enter-scale,1),var(--tw-enter-scale,1))rotate(var(--tw-enter-rotate,0)); filter: blur(var(--tw-enter-blur,0)); }
}@keyframes exit{ 
  100% { opacity: var(--tw-exit-opacity,1); transform: translate3d(var(--tw-exit-translate-x,0),var(--tw-exit-translate-y,0),0)scale3d(var(--tw-exit-scale,1),var(--tw-exit-scale,1),var(--tw-exit-scale,1))rotate(var(--tw-exit-rotate,0)); filter: blur(var(--tw-exit-blur,0)); }
}@keyframes accordion-down{ 
  0% { height: 0px; }
  100% { height: var(--radix-accordion-content-height,var(--bits-accordion-content-height,var(--reka-accordion-content-height,var(--kb-accordion-content-height,var(--ngp-accordion-content-height,auto))))); }
}@keyframes accordion-up{ 
  0% { height: var(--radix-accordion-content-height,var(--bits-accordion-content-height,var(--reka-accordion-content-height,var(--kb-accordion-content-height,var(--ngp-accordion-content-height,auto))))); }
  100% { height: 0px; }
}@keyframes collapsible-down{ 
  0% { height: 0px; }
  100% { height: var(--radix-collapsible-content-height,var(--bits-collapsible-content-height,var(--reka-collapsible-content-height,var(--kb-collapsible-content-height,auto)))); }
}@keyframes collapsible-up{ 
  0% { height: var(--radix-collapsible-content-height,var(--bits-collapsible-content-height,var(--reka-collapsible-content-height,var(--kb-collapsible-content-height,auto)))); }
  100% { height: 0px; }
}.invx{--primary:#411550;--color-primary:#411550;--ring:#411550;--sidebar-primary:#411550;--sidebar-ring:#411550;}.invx a{color:inherit;text-decoration:none;}

.invx [data-slot="card"]{background-color:var(--v2-card-bg) !important;border-color:var(--v2-card-border) !important;border-radius:var(--v2-card-radius) !important;box-shadow:var(--v2-card-shadow) !important;}
.invx [data-slot="card-header"]{border-color:var(--v2-card-border) !important;}

.invx{--v2-accent:#411550;--v2-accent-hover:#331043;--v2-on-accent:#fff;--v2-accent-bg:#f4edf7;--v2-accent-bg-strong:#efe3f4;--v2-accent-border:#e8d8ef;--v2-accent-bright:#8d35bd;--v2-page-bg:#f8f7fb;--v2-card-bg:#fff;--v2-card-border:#eef2f7;--v2-card-radius:12px;--v2-card-shadow:0 1px 2px #1118270a, 0 1px 3px #1118270f;--v2-text:#111827;--v2-text-muted:#64748b;--v2-text-section:#94a3b8;--v2-sidebar-bg:#fff;--v2-sidebar-border:#eef2f7;--v2-hover-bg:#f8f7fb;--v2-menu-open-bg:#f3f1f8;--v2-sidebar-peek-shadow:0 12px 28px #1118271f, 0 4px 10px #11182714;--v2-sidebar-upgrade-bg:linear-gradient(135deg, #fdfbfe 0%, #f7f1fb 100%);--v2-sidebar-upgrade-border:#f0e6f7;}

/* The shell's .flex/.grid helper classes must not leak into .invx views:
   inside .invx, Tailwind semantics apply (no implicit align/gap). */
.invx :where(.flex){align-items:normal;gap:normal}
.invx :where(.grid){gap:normal}

/* Responsive/hover utilities the captured inventory views did not use,
   added scoped under .invx so they tie-break correctly against the
   compiled .invx base utilities (the app's own Tailwind variants lose
   on specificity inside .invx). */
@media (min-width:640px){
  .invx .sm\:grid-cols-3{grid-template-columns:repeat(3,minmax(0,1fr))}
  .invx .sm\:grid-cols-4{grid-template-columns:repeat(4,minmax(0,1fr))}
}
@media (min-width:1024px){
  .invx .lg\:grid-cols-2{grid-template-columns:repeat(2,minmax(0,1fr))}
}
@media (min-width:1280px){
  .invx .xl\:grid-cols-3{grid-template-columns:repeat(3,minmax(0,1fr))}
  .invx .xl\:grid-cols-5{grid-template-columns:repeat(5,minmax(0,1fr))}
  .invx .xl\:grid-cols-\[1fr_260px\]{grid-template-columns:1fr 260px}
}
.invx .hover\:bg-accent\/40:hover{background-color:color-mix(in oklab,var(--accent) 40%,transparent)}
.invx .hover\:bg-white:hover{background-color:#fff}

/* M6 Messages — the 3-pane inbox fills the space under the topbar and each
   pane scrolls on its own; the thread keeps a usable width, the customer
   pane becomes a slide-over when three panes no longer fit, and the panes
   stack on phones */
.msg-panes{display:flex;gap:14px;align-items:flex-start}
.msg-detail-toggle{display:none}
.msg-detail-close{display:none}
.msg-detail-backdrop{display:none}
@media (min-width: 901px){
.msg-panes{align-items:stretch;height:calc(100vh - 212px);height:calc(100dvh - 212px);min-height:320px;position:relative}
.msg-panes .msg-list{display:flex;flex-direction:column;flex:0 1 290px;min-width:240px;overflow:hidden}
.msg-panes .msg-list-scroll{flex:1;min-height:0;overflow-y:auto}
.msg-panes .msg-thread{display:flex;flex-direction:column}
.msg-panes .msg-scroll{flex:1;min-height:0;overflow-y:auto}
.msg-panes .msg-detail{flex:0 0 295px;overflow-y:auto}
}
@media (min-width: 901px) and (max-width: 1279px){
.msg-panes .msg-detail{display:none}
.msg-panes .msg-detail.open{display:block;position:absolute;top:0;right:0;bottom:0;width:295px;max-width:88%;z-index:20;box-shadow:-14px 0 34px rgba(34,16,53,.20)}
.msg-panes .msg-detail-backdrop{display:block;position:absolute;inset:0;background:rgba(24,10,38,.35);z-index:15}
.msg-detail-toggle{display:inline-flex}
.msg-detail-close{display:inline-block}
}
@media (max-width: 900px){.msg-panes{flex-direction:column}.msg-panes>*{width:100%!important;flex:none!important}
/* phone: the opened thread becomes one screen - header and composer stay
   put, only the messages scroll (the JS scrolls the card into view) */
.msg-panes .msg-thread{display:flex;flex-direction:column;max-height:calc(100vh - 76px);max-height:calc(100dvh - 76px);scroll-margin-top:66px}
.msg-panes .msg-scroll{flex:1;min-height:0 !important;overflow-y:auto}}
/* M7 grids: stack on small screens (responsiveness only) */
@media (max-width: 900px){
  .cust-kpis,.plat-kpis{grid-template-columns:repeat(2,1fr)!important}
  .cust-2col,.plat-2col,.plat-pkgs{grid-template-columns:1fr!important}
}
@media (max-width: 480px){
  .cust-kpis,.plat-kpis{grid-template-columns:1fr 1fr!important}
}
.msg-pg .kpi .lbl{font-size:13px;color:var(--mut);font-weight:500}
.msg-pg .kpi .val{font-size:30px;font-weight:700;color:#111827;line-height:34px}
.msg-pg .kpi .sub{font-size:12.5px;color:var(--mut);margin-top:2px}
.msg-pg .ctl-btn{background:#fff;color:#411550;border:1px solid #d8cfe0;padding:7px 12px;border-radius:8px;font-weight:600;cursor:pointer;font-size:13px}
.msg-pg .ctl-btn:disabled{opacity:.55;cursor:default}
.msg-pg .ctl-btn.pri{background:#411550;color:#fff;border-color:#411550}

/* M14 Finance — prototype x-* language, scoped under .fin */
.fin .btn-p{background:#411550;color:#fff;border:none;padding:8px 14px;border-radius:8px;font-weight:600;cursor:pointer;font-size:13.5px;font-family:inherit;white-space:nowrap;text-decoration:none;display:inline-block;text-align:center}
.fin .btn-p:disabled{opacity:.55;cursor:not-allowed}
.fin .btn-s{background:#fff;color:#411550;border:1px solid #D8CBE3;padding:8px 14px;border-radius:8px;font-weight:600;cursor:pointer;font-size:13.5px;font-family:inherit;white-space:nowrap;text-decoration:none;display:inline-block;text-align:center}
.fin .x-head{margin-bottom:14px}
.fin .x-head h3{font-size:20px;color:#1E293B}
.fin .x-head p{color:#64748B;font-size:13.5px;margin-top:3px}
.fin .x-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px}
.fin .x-kpi{background:#fff;border:1px solid #E7EAF0;border-radius:14px;padding:14px 16px}
.fin .x-kpi b{font-size:23px;color:#1E293B;display:block}
.fin .x-kpi span{font-size:13px;color:#64748B}
.fin .x-kpi.red b{color:#DC2626}
.fin .x-kpi.green b{color:#16A34A}
.fin .x-kpi.purple b{color:#411550}
.fin .x-card{background:#fff;border:1px solid #E7EAF0;border-radius:14px;padding:16px 18px;margin-bottom:14px}
.fin .x-card h4{font-size:16px;margin-bottom:10px;color:#1E293B}
.fin .x-table{width:100%;border-collapse:collapse;background:#fff;border:1px solid #E7EAF0;border-radius:12px;overflow:hidden}
.fin .x-table th,.fin .x-table td{padding:10px 12px;font-size:13.5px;text-align:left;border-bottom:1px solid #F1F5F9}
.fin .x-table th{background:#FAF8FC;color:#64748B;font-weight:600}
.fin .x-note{font-size:13px;color:#94A3B8;margin-top:10px}
.fin .chip{display:inline-block;padding:2px 9px;border-radius:99px;font-size:12px;font-weight:600}
.fin .chip-green{background:#F0FDF4;color:#16A34A}
.fin .chip-amber{background:#FFFBEB;color:#D97706}
.fin .chip-red{background:#FEF2F2;color:#DC2626}
.fin .chip-grey{background:#F1F5F9;color:#64748B}
.fin .bridge{display:flex;gap:8px;flex-wrap:wrap;align-items:stretch}
.fin .bridge .bstep{flex:1;min-width:130px;background:#FAF8FC;border:1px solid #EDE9F2;border-radius:12px;padding:10px 12px}
.fin .bridge .bstep b{font-size:19px;color:#1E293B;display:block}
.fin .bridge .bstep span{font-size:12.5px;color:#64748B}
.fin .bridge .barrow{align-self:center;color:#94A3B8;font-weight:700}
.fin .fin-actions{position:sticky;bottom:12px;display:flex;gap:8px;justify-content:center;margin-top:14px;z-index:5;background:rgba(255,255,255,.88);backdrop-filter:blur(4px);border-radius:14px;padding:8px;width:-moz-fit-content;width:fit-content;margin-left:auto;margin-right:auto}
.fin .fin-actions button{box-shadow:0 6px 18px rgba(65,21,80,.18)}
.fin .cat-chips{display:flex;gap:8px;flex-wrap:wrap}
.fin .cat-chips button{border:1px solid #E7EAF0;background:#fff;border-radius:99px;padding:7px 14px;font-size:13.5px;cursor:pointer}
.fin .cat-chips button.on{background:#411550;color:#fff;border-color:#411550}
@media (max-width: 760px){.fin .x-kpis{grid-template-columns:repeat(2,1fr)}.fin .x-table{display:block;overflow-x:auto}.fin .btn-p,.fin .btn-s{min-height:36px}.fin .fin-actions{margin-right:0}.fin{padding-bottom:88px}}

/* M13 HRM — same prototype x-* language, scoped under .hrm */
.hrm .x-head{margin-bottom:14px}
.hrm .x-head h3{font-size:20px;color:#1E293B}
.hrm .x-head p{color:#64748B;font-size:13.5px;margin-top:3px}
.hrm .x-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px}
.hrm .x-kpi{background:#fff;border:1px solid #E7EAF0;border-radius:14px;padding:14px 16px}
.hrm .x-kpi b{font-size:23px;color:#1E293B;display:block}
.hrm .x-kpi span{font-size:13px;color:#64748B}
.hrm .x-kpi.red b{color:#DC2626}
.hrm .x-kpi.green b{color:#16A34A}
.hrm .x-kpi.purple b{color:#411550}
.hrm .x-card{background:#fff;border:1px solid #E7EAF0;border-radius:14px;padding:16px 18px;margin-bottom:14px}
.hrm .x-card h4{font-size:16px;margin-bottom:10px;color:#1E293B}
.hrm .x-table{width:100%;border-collapse:collapse;background:#fff;border:1px solid #E7EAF0;border-radius:12px;overflow:hidden}
.hrm .x-table th,.hrm .x-table td{padding:10px 12px;font-size:13.5px;text-align:left;border-bottom:1px solid #F1F5F9}
.hrm .x-table th{background:#FAF8FC;color:#64748B;font-weight:600}
.hrm .x-note{font-size:13px;color:#94A3B8;margin-top:10px}
.hrm .chip{display:inline-block;padding:2px 9px;border-radius:99px;font-size:12px;font-weight:600}
.hrm .chip-green{background:#F0FDF4;color:#16A34A}
.hrm .chip-amber{background:#FFFBEB;color:#D97706}
.hrm .chip-red{background:#FEF2F2;color:#DC2626}
.hrm .chip-grey{background:#F1F5F9;color:#64748B}
.hrm .chip-blue{background:#EFF6FF;color:#2563EB}
.hrm .tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px}
.hrm .tabs a,.hrm .tabs button{border:1px solid #E7EAF0;background:#fff;border-radius:99px;padding:7px 14px;font-size:13.5px;cursor:pointer;color:#1E293B;text-decoration:none}
.hrm .tabs a.on,.hrm .tabs button.on{background:#411550;color:#fff;border-color:#411550}
.hrm .daycard{display:flex;gap:18px;flex-wrap:wrap;align-items:center}
.hrm .daycard .nums{display:flex;gap:22px;flex-wrap:wrap}
.hrm .daycard .nums b{font-size:19px;color:#1E293B;display:block}
.hrm .daycard .nums span{font-size:12.5px;color:#64748B}
.hrm .perm-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:6px 14px}
.hrm .perm-grid label{display:flex;gap:7px;align-items:center;font-size:13.5px;cursor:pointer}
.hrm .row-actions{display:flex;gap:6px;flex-wrap:wrap}
.hrm .btn-mini{border:1px solid #E7EAF0;background:#fff;border-radius:8px;padding:4px 10px;font-size:12.5px;cursor:pointer}
.hrm .btn-mini:hover{border-color:#411550;color:#411550}
.hrm .btn-mini.danger:hover{border-color:#DC2626;color:#DC2626}
.hrm .switch-row{display:flex;justify-content:space-between;align-items:center;gap:14px;padding:10px 0;border-bottom:1px solid #F1F5F9}
.hrm .switch-row>div:first-child{flex:1;min-width:0}
.hrm .switch-row:last-child{border-bottom:none}
.hrm .btn-p{background:#411550;color:#fff;border:none;border-radius:9px;padding:9px 16px;font-size:13.5px;font-weight:600;cursor:pointer;font-family:inherit}
.hrm .btn-p:disabled{opacity:.55;cursor:not-allowed}
.hrm .btn-g{background:#fff;color:#1E293B;border:1px solid #E7EAF0;border-radius:9px;padding:8px 14px;font-size:13.5px;cursor:pointer;font-family:inherit}
.hrm .btn-g:hover{border-color:#411550;color:#411550}
.hrm .form-grid{display:flex;gap:10px;flex-wrap:wrap;align-items:end}
.hrm .form-grid .fld{display:flex;flex-direction:column;gap:4px}
@media (max-width: 760px){.hrm .x-kpis{grid-template-columns:repeat(2,1fr)}.hrm .x-table{display:block;overflow-x:auto}}

/* M12 Marketing — prototype marketing.html styles, scoped under .mkt */
.mkt .mk-strip{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:16px}
.mkt .mk-kpi{background:#fff;border:1px solid #E7EAF0;border-radius:14px;padding:14px 16px}
.mkt .mk-kpi b{font-size:23px;color:#1E293B;display:block}
.mkt .mk-kpi span{font-size:13px;color:#64748B}
.mkt .mk-group{font-size:15.5px;font-weight:700;color:#411550;margin:20px 0 10px}
.mkt .flow-card{background:#fff;border:1px solid #E7EAF0;border-radius:14px;padding:15px 17px;margin-bottom:10px;display:flex;gap:14px;align-items:flex-start}
.mkt .flow-main{flex:1;min-width:0}
.mkt .flow-title{font-size:15.5px;font-weight:700;color:#1E293B}
.mkt .flow-when{font-size:13px;color:#64748B;margin:2px 0 6px}
.mkt .flow-tpl{font-size:13px;color:#475569;background:#F8FAFC;border:1px dashed #CBD5E1;border-radius:9px;padding:8px 11px}
.mkt .flow-time{font-size:13px;color:#64748B;margin-top:9px;display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.mkt .flow-time .ft-in{width:58px;height:30px;border:1px solid #E2E8F0;border-radius:7px;padding:0 7px;font-family:inherit;font-size:13.5px;text-align:center}
.mkt .flow-time .ft-lab{font-weight:600;color:#411550}
.mkt .flow-side{text-align:right;flex-shrink:0}
.mkt .flow-runs{font-size:12.5px;color:#94A3B8;margin-top:7px;max-width:190px}
.mkt .switch{width:46px;height:26px;border-radius:99px;background:#E2E8F0;border:none;cursor:pointer;position:relative;flex-shrink:0}
.mkt .switch::after{content:'';position:absolute;top:3px;left:3px;width:20px;height:20px;border-radius:50%;background:#fff;transition:left .15s}
.mkt .switch.on{background:#7C3AED}
.mkt .switch.on::after{left:23px}
.mkt .tpl-row{background:#fff;border:1px solid #E7EAF0;border-radius:12px;padding:12px 15px;margin-bottom:9px}
.mkt .tpl-name{font-weight:700;color:#1E293B;font-size:14.5px}
.mkt .tpl-text{font-size:13.5px;color:#475569;margin:3px 0}
.mkt .tpl-used{font-size:12.5px;color:#94A3B8}
.mkt .step-card{background:#fff;border:1px solid #E7EAF0;border-radius:16px;padding:18px;margin-bottom:14px}
.mkt .step-title{font-size:16px;font-weight:700;color:#411550;margin-bottom:12px}
.mkt .aud-chip{display:inline-block;border:1.5px solid #E2E8F0;background:#fff;border-radius:99px;padding:8px 14px;font-size:13.5px;font-weight:600;color:#334155;cursor:pointer;margin:0 8px 8px 0;font-family:inherit}
.mkt .aud-chip.sel{border-color:#411550;background:#F4EDF7;color:#411550}
.mkt .phone{width:250px;flex-shrink:0;background:#111827;border-radius:26px;padding:12px}
.mkt .phone-screen{background:#E7E5E4;border-radius:18px;padding:14px 12px;min-height:150px}
.mkt .sms-bubble{background:#fff;border-radius:14px;padding:10px 12px;font-size:13.5px;color:#1F2937;box-shadow:0 1px 2px rgba(0,0,0,.08);white-space:pre-wrap;word-break:break-word}
.mkt .mk-modal{display:none;position:fixed;inset:0;background:rgba(15,10,25,.45);z-index:200;align-items:center;justify-content:center}
.mkt .mk-modal.open{display:flex}
.mkt .mk-modal-box{background:#fff;border-radius:16px;padding:22px;width:min(480px,92vw)}
.mkt .mk-modal-box textarea,.mkt .mk-modal-box input[type=text]{width:100%;border:1px solid #E2E8F0;border-radius:9px;padding:9px 11px;font-family:inherit;font-size:14px;margin:6px 0 12px;box-sizing:border-box}
.mkt table.mk-table{width:100%;border-collapse:collapse;background:#fff;border:1px solid #E7EAF0;border-radius:12px;overflow:hidden}
.mkt table.mk-table th,.mkt table.mk-table td{padding:11px 13px;font-size:13.5px;text-align:left;border-bottom:1px solid #F1F5F9;vertical-align:top}
.mkt table.mk-table th{background:#FAF8FC;color:#64748B;font-weight:600}
.mkt .chip{display:inline-block;padding:2px 9px;border-radius:99px;font-size:12px;font-weight:600}
.mkt .chip-green{background:#F0FDF4;color:#16A34A}
.mkt .chip-amber{background:#FFFBEB;color:#D97706}
.mkt .chip-grey{background:#F1F5F9;color:#64748B}
.mkt .btn-p{background:#411550;color:#fff;border:none;padding:10px 18px;border-radius:9px;font-weight:700;cursor:pointer;font-size:14.5px;font-family:inherit}
.mkt .btn-s{background:#fff;color:#411550;border:1px solid #D8CBE3;padding:8px 14px;border-radius:8px;font-weight:600;cursor:pointer;font-size:13.5px;font-family:inherit}
@media (max-width: 760px){.mkt .mk-strip{grid-template-columns:1fr}.mkt table.mk-table{display:block;overflow-x:auto}.mkt .flow-card{flex-wrap:wrap}.mkt .phone{width:100%}}

/* M12 Sales Growth (বিক্রি বাড়ান) — scoped under .mkt like the rest of Marketing */
.mkt .gw-card{background:#fff;border:1px solid #E7EAF0;border-radius:14px;padding:16px 18px}
.mkt .gw-h{margin:0;font-size:16px;color:#1E293B}
.mkt .gw-sub{color:#64748B;font-size:13px;margin-top:2px}
.mkt .gw-prev{font-size:12.5px;color:#94A3B8;margin-top:5px}
.mkt .gw-note{background:#FFFBEB;color:#92400E;border:1px solid #FDE68A;border-radius:12px;padding:10px 14px;font-size:13.5px;margin-bottom:12px}
.mkt .gw-cols{display:grid;grid-template-columns:1.1fr 1fr;gap:12px}
.mkt .gw-stage{display:grid;grid-template-columns:150px 1fr;align-items:center;gap:10px;width:100%;padding:6px;border:1px solid transparent;border-radius:10px;background:none;text-align:left;cursor:pointer;font-family:inherit}
.mkt .gw-stage:hover{background:#F8FAFC}
.mkt .gw-stage.on{border-color:#411550;background:#F4EDF7}
.mkt .gw-stage-name b{display:block;font-size:14px;color:#1E293B}
.mkt .gw-stage-name small{display:block;color:#64748B;font-size:12px}
.mkt .gw-bar{height:34px;border-radius:8px;background:#411550;color:#fff;display:flex;align-items:center;padding:0 10px;font-weight:700;min-width:44px;white-space:nowrap;font-size:14px}
.mkt .gw-drop{font-size:12.5px;color:#DC2626;padding:0 6px 2px 166px}
.mkt .gw-def{background:#F8FAFC;border-radius:10px;padding:10px 12px;margin-top:8px;font-size:13px;color:#334155}
.mkt .gw-task{border:1px solid #E7EAF0;border-radius:12px;padding:12px 14px;margin-top:10px}
.mkt .gw-pill{font-size:11px;font-weight:700;border-radius:99px;padding:2px 9px;background:#F1F5F9;color:#64748B;white-space:nowrap}
.mkt .gw-pill.hot{background:#FEF2F2;color:#DC2626}
.mkt .gw-pill.ok{background:#F0FDF4;color:#16A34A}
.mkt .gw-done-row{display:flex;justify-content:space-between;align-items:center;gap:8px;border:1px solid #E7EAF0;border-radius:12px;padding:10px 14px;margin-top:8px;opacity:.55;font-size:13.5px}
.mkt .gw-stuckbar{display:flex;height:26px;border-radius:8px;overflow:hidden;margin:12px 0 10px;background:#F1F5F9}
.mkt .gw-stuckbar i{display:block;height:100%}
.mkt .gw-legend{display:flex;flex-wrap:wrap;gap:6px 18px;font-size:13px;color:#334155}
.mkt .gw-legend i{display:inline-block;width:10px;height:10px;border-radius:3px;margin-right:6px}
.mkt .gw-overlay{position:fixed;inset:0;z-index:300;background:rgba(15,10,25,.45);display:flex;justify-content:flex-end}
.mkt .gw-drawer{background:#F7F8FA;width:min(460px,100%);height:100%;overflow:auto;padding:18px 16px;box-shadow:-12px 0 40px rgba(0,0,0,.25)}
.mkt .gw-cu{background:#fff;border:1px solid #E7EAF0;border-radius:12px;padding:11px 13px;margin-top:9px}
.mkt .gw-why{background:#F8FAFC;border-radius:9px;padding:8px 11px;margin-top:8px;font-size:12.5px;color:#475569}
.gw-toast{position:fixed;left:50%;transform:translateX(-50%);bottom:24px;background:#1E293B;color:#fff;padding:10px 18px;border-radius:10px;font-size:13.5px;z-index:400;max-width:90%}
@media (max-width: 900px){.mkt .gw-cols{grid-template-columns:1fr}.mkt .gw-stage{grid-template-columns:1fr}.mkt .gw-drop{padding-left:6px}}
@media (max-width: 700px){.mkt .gw-overlay{align-items:flex-end;justify-content:stretch}.mkt .gw-drawer{width:100%;height:auto;max-height:88vh;border-radius:18px 18px 0 0}}

/* M15 Reports — prototype x-* language, scoped under .rep */
.rep .x-head{margin-bottom:14px}
.rep .x-head h3{font-size:20px;color:#1E293B}
.rep .x-head p{color:#64748B;font-size:13.5px;margin-top:3px}
.rep .x-kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px}
.rep .x-kpi{background:#fff;border:1px solid #E7EAF0;border-radius:14px;padding:14px 16px}
.rep .x-kpi b{font-size:23px;color:#1E293B;display:block}
.rep .x-kpi span{font-size:13px;color:#64748B}
.rep .x-kpi.red b{color:#DC2626}
.rep .x-kpi.green b{color:#16A34A}
.rep .x-kpi.purple b{color:#411550}
.rep .x-table{width:100%;border-collapse:collapse;background:#fff;border:1px solid #E7EAF0;border-radius:12px;overflow:hidden}
.rep .x-table th,.rep .x-table td{padding:10px 12px;font-size:13.5px;text-align:left;border-bottom:1px solid #F1F5F9}
.rep .x-table th{background:#FAF8FC;color:#64748B;font-weight:600}
.rep .x-note{font-size:13px;color:#94A3B8;margin-top:10px}
.rep .chip{display:inline-block;padding:2px 9px;border-radius:99px;font-size:12px;font-weight:600}
.rep .chip-green{background:#F0FDF4;color:#16A34A}
.rep .chip-amber{background:#FFFBEB;color:#D97706}
.rep .chip-red{background:#FEF2F2;color:#DC2626}
.rep .chip-grey{background:#F1F5F9;color:#64748B}
.rep .date-chips{display:flex;gap:4px;align-items:center;margin-bottom:16px;flex-wrap:wrap}
.rep .btn-s{background:#fff;color:#411550;border:1px solid #D8CBE3;padding:8px 14px;border-radius:8px;font-weight:600;cursor:pointer;font-size:13.5px;font-family:inherit;text-decoration:none;display:inline-block}
@media (max-width: 760px){.rep .x-kpis{grid-template-columns:repeat(2,1fr)}.rep .x-table{display:block;overflow-x:auto}}

/* ===== M10 Work Inbox (copied from prototype workinbox.html) ===== */
.wi .wi-head{display:flex;align-items:flex-start;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:16px}
.wi .wi-kpis{display:grid;grid-template-columns:repeat(5,1fr);gap:12px;margin-bottom:16px}
.wi .wi-kpis.c4{grid-template-columns:repeat(4,1fr)}
.wi .wi-kpi{background:#fff;border:1px solid #E7EAF0;border-radius:14px;padding:14px 16px}
.wi .wi-kpi b{font-size:24px;color:#1E293B;display:block}
.wi .wi-kpi span{font-size:13px;color:#64748B}
.wi .wi-kpi.red b{color:#DC2626}
.wi .wi-kpi.amber b{color:#D97706}
.wi .wi-tools{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin-bottom:12px}
.wi .wi-tools input[type=text],.wi .wi-tools select{height:38px;border:1px solid #E2E8F0;border-radius:9px;padding:0 10px;font-size:14px;font-family:inherit;background:#fff}
.wi .wi-tabs{display:flex;gap:6px;margin-bottom:14px}
.wi .tk{background:#fff;border:1px solid #E7EAF0;border-radius:14px;padding:14px 16px;margin-bottom:10px;display:flex;gap:12px;align-items:flex-start}
.wi .tk.done{opacity:.75}
.wi .tk-main{flex:1;min-width:0}
.wi .tk-title{font-size:15px;font-weight:600;color:#1E293B;margin-bottom:6px}
.wi .tk-meta{display:flex;gap:6px;flex-wrap:wrap;align-items:center;font-size:13px;color:#64748B;margin-bottom:6px}
.wi .tk-cap{font-size:12.5px;color:#94A3B8}
.wi .tk-cap a{color:#7C3AED;text-decoration:none;font-weight:600}
.wi .tk-actions{display:flex;flex-direction:column;gap:6px;flex-shrink:0}
.wi .chip{display:inline-block;padding:2px 9px;border-radius:99px;font-size:12px;font-weight:600}
.wi .chip-red{background:#FEF2F2;color:#DC2626}
.wi .chip-amber{background:#FFFBEB;color:#D97706}
.wi .chip-green{background:#F0FDF4;color:#16A34A}
.wi .chip-grey{background:#F1F5F9;color:#64748B}
.wi .chip-purple{background:#F5F3FF;color:#7C3AED}
.wi .btn-p{background:#411550;color:#fff;border:none;padding:8px 14px;border-radius:8px;font-weight:600;cursor:pointer;font-size:13.5px;font-family:inherit;white-space:nowrap;text-decoration:none;display:inline-block;text-align:center}
.wi .btn-s{background:#fff;color:#411550;border:1px solid #D8CBE3;padding:8px 14px;border-radius:8px;font-weight:600;cursor:pointer;font-size:13.5px;font-family:inherit;white-space:nowrap;text-decoration:none;display:inline-block;text-align:center}
.wi .rule-group{font-size:15px;font-weight:700;color:#411550;margin:20px 0 8px}
.wi .rule-row{display:flex;gap:12px;align-items:center;background:#fff;border:1px solid #E7EAF0;border-radius:12px;padding:11px 14px;margin-bottom:8px;flex-wrap:wrap}
.wi .rule-main{flex:1;min-width:230px}
.wi .rule-name{font-size:14.5px;font-weight:600;color:#1E293B}
.wi .rule-desc{font-size:12.5px;color:#94A3B8}
.wi .rule-fld{font-size:12.5px;color:#64748B;display:flex;align-items:center;gap:6px}
.wi .rule-fld input{width:58px;height:34px;border:1px solid #E2E8F0;border-radius:8px;padding:0 8px;font-family:inherit}
.wi .rule-fld select{height:34px;border:1px solid #E2E8F0;border-radius:8px;padding:0 6px;font-family:inherit;background:#fff}
.wi .wi-modal{display:none;position:fixed;inset:0;background:rgba(15,10,25,.45);z-index:200;align-items:center;justify-content:center}
.wi .wi-modal.open{display:flex}
.wi .wi-modal-box{background:#fff;border-radius:16px;padding:22px;width:min(480px,92vw)}
.wi .wi-modal-box textarea,.wi .wi-modal-box input[type=text],.wi .wi-modal-box select{width:100%;border:1px solid #E2E8F0;border-radius:9px;padding:9px 11px;font-family:inherit;font-size:14px;margin:6px 0 12px;box-sizing:border-box}
.wi .wi-table-wrap{overflow-x:auto}
.wi .wi-table-wrap table.wi-table{min-width:780px}
.wi table.wi-table{width:100%;border-collapse:collapse;background:#fff;border:1px solid #E7EAF0;border-radius:12px;overflow:hidden}
.wi table.wi-table th,.wi table.wi-table td{padding:10px 12px;font-size:13.5px;text-align:left;border-bottom:1px solid #F1F5F9}
.wi table.wi-table th{background:#FAF8FC;color:#64748B;font-weight:600}
.wi .pool-box{border:1.5px dashed #D97706;background:#FFFBEB;border-radius:14px;padding:14px 16px;margin-bottom:16px}
@media (max-width: 760px){.wi .wi-kpis,.wi .wi-kpis.c4{grid-template-columns:repeat(2,1fr)}.wi .tk{flex-wrap:wrap}.wi .tk-actions{flex-direction:row;flex-wrap:wrap}.wi .rule-main{min-width:180px}}

/* ---- M5 Purchase (.pur) — EcomDrive purchase pages in the app shell ---- */
.pur .sec-t{font-size:12px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:var(--mut);margin:20px 0 10px}
.pur .sec-t:first-child{margin-top:0}
.pur .stat-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:14px}
.pur .stat-grid.c3{grid-template-columns:repeat(3,1fr)}
.pur .stat-card2{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:16px;display:block}
.pur .stat-card2 .lb{font-size:13.5px;color:var(--mut);font-weight:500}
.pur .stat-card2 .vl{font-size:24px;font-weight:700;margin-top:6px}
.pur .stat-card2 .vl.red{color:var(--bad)}
.pur .stat-card2 .sc-sub{font-size:12px;color:var(--mut);margin-top:2px}
.pur .ava{display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:50%;background:#efe7f7;color:var(--acc);font-size:12px;font-weight:700;flex-shrink:0}
.pur .bars{display:flex;align-items:flex-end;gap:10px;height:150px;padding-top:10px}
.pur .bar-col{flex:1;display:flex;flex-direction:column;align-items:center;gap:6px;height:100%;justify-content:flex-end}
.pur .bar{width:70%;max-width:44px;background:var(--acc);border-radius:6px 6px 0 0;min-height:2px}
.pur .bar-lb{font-size:11.5px;color:var(--mut)}
.pur .pick-row{display:flex;align-items:center;gap:12px;width:100%;text-align:left;background:none;border:none;border-bottom:1px solid #f0eaf7;padding:10px 6px;cursor:pointer;font-family:inherit}
.pur .pick-row:hover{background:#faf7fc}
.pur .pick-img{width:40px;height:40px;border-radius:8px;background:#f1ebf8;display:flex;align-items:center;justify-content:center;font-size:10.5px;color:var(--mut);overflow:hidden;flex-shrink:0}
.pur .pick-img img{width:100%;height:100%;-o-object-fit:cover;object-fit:cover}
.pur .upload-zone{border:1.5px dashed var(--line);border-radius:12px;padding:22px;text-align:center;color:var(--mut);cursor:pointer;font-size:13.5px}
.pur .upload-zone:hover{border-color:var(--acc2)}
.pur .seg{display:inline-flex;background:#f1ebf8;border-radius:10px;padding:3px;gap:2px}
.pur .seg button{border:none;background:none;padding:6px 14px;border-radius:8px;font-size:13px;font-weight:600;color:var(--mut);cursor:pointer;font-family:inherit}
.pur .seg button.on{background:#fff;color:var(--acc);box-shadow:0 1px 3px rgba(34,16,53,.15)}
.pur .fld{margin-bottom:14px}
.pur .fld label{display:block;font-size:13px;font-weight:600;margin-bottom:6px}
.pur .fld .inp,.pur .fld select.inp,.pur .fld textarea.inp{width:100%}
@media (max-width:760px){.pur .stat-grid,.pur .stat-grid.c3{grid-template-columns:repeat(2,1fr)}}

/* === Order table on phones: every column stays (owner rule 2026-12-02 -
   the old show-only-4-columns block below read as "columns are missing").
   The base fixed layout + colgroup + min-width apply, and .tbl-wrap
   scrolls the table sideways; Actions stays sticky on the right. === */
@media (max-width:900px){.pos-grid{grid-template-columns:1fr !important}}

/* === BUTTON VISIBILITY PASS (owner order 2026-12-08 night) ===
   Every clickable control must read as a button at a glance: secondary
   buttons get a soft lavender fill + a clearly visible brand border +
   deep-purple text (formal, in the brand family); primary buttons stay
   deep purple; tabs and table headers get real fills so a header never
   looks like body text. Light theme only - dark theme keeps its own. */
:root:not([data-theme="dark"]) .btn:not(.pri),
:root:not([data-theme="dark"]) .ask-btn,
:root:not([data-theme="dark"]) .reg-pack-btn,
:root:not([data-theme="dark"]) .ord-form .ctl-btn,
:root:not([data-theme="dark"]) .ord-form .pick-btn,
:root:not([data-theme="dark"]) .ord-form .fav-btn.off,
:root:not([data-theme="dark"]) .ord-form .qty button,
:root:not([data-theme="dark"]) .ord-list .mini-btn,
:root:not([data-theme="dark"]) .ord-list .open-btn,
:root:not([data-theme="dark"]) .ord-list .tag-plus,
:root:not([data-theme="dark"]) .ord-detail .ctl-btn,
:root:not([data-theme="dark"]) .odx-back,
:root:not([data-theme="dark"]) .scan-pg .ctl-btn,
:root:not([data-theme="dark"]) .cm-pg .ctl-btn,
:root:not([data-theme="dark"]) .inv-pg .ctl-btn,
:root:not([data-theme="dark"]) .msg-pg .ctl-btn,
:root:not([data-theme="dark"]) .dash-pg .ctl-btn,
:root:not([data-theme="dark"]) .dash-pg .funnel-btn,
:root:not([data-theme="dark"]) .ccx-icon-btn,
:root:not([data-theme="dark"]) .fin .btn-s,
:root:not([data-theme="dark"]) .hrm .btn-g,
:root:not([data-theme="dark"]) .hrm .btn-mini,
:root:not([data-theme="dark"]) .mkt .btn-s,
:root:not([data-theme="dark"]) .rep .btn-s,
:root:not([data-theme="dark"]) .wi .btn-s{
  background:#f3edfa;border-color:#b7a6d9;color:#411550;
  box-shadow:0 1px 2px rgba(65,21,80,.10);
}
:root:not([data-theme="dark"]) .btn:not(.pri):hover,
:root:not([data-theme="dark"]) .ask-btn:hover,
:root:not([data-theme="dark"]) .reg-pack-btn:hover,
:root:not([data-theme="dark"]) .ord-form .ctl-btn:hover,
:root:not([data-theme="dark"]) .ord-form .pick-btn:hover,
:root:not([data-theme="dark"]) .ord-form .qty button:hover,
:root:not([data-theme="dark"]) .ord-list .mini-btn:hover,
:root:not([data-theme="dark"]) .ord-list .open-btn:hover,
:root:not([data-theme="dark"]) .ord-list .tag-plus:hover,
:root:not([data-theme="dark"]) .ord-detail .ctl-btn:hover,
:root:not([data-theme="dark"]) .odx-back:hover,
:root:not([data-theme="dark"]) .scan-pg .ctl-btn:hover,
:root:not([data-theme="dark"]) .cm-pg .ctl-btn:hover,
:root:not([data-theme="dark"]) .inv-pg .ctl-btn:hover,
:root:not([data-theme="dark"]) .msg-pg .ctl-btn:hover,
:root:not([data-theme="dark"]) .dash-pg .ctl-btn:hover,
:root:not([data-theme="dark"]) .dash-pg .funnel-btn:hover,
:root:not([data-theme="dark"]) .ccx-icon-btn:hover,
:root:not([data-theme="dark"]) .fin .btn-s:hover,
:root:not([data-theme="dark"]) .hrm .btn-g:hover,
:root:not([data-theme="dark"]) .hrm .btn-mini:hover,
:root:not([data-theme="dark"]) .mkt .btn-s:hover,
:root:not([data-theme="dark"]) .rep .btn-s:hover,
:root:not([data-theme="dark"]) .wi .btn-s:hover{
  background:#e9dff7;border-color:#411550;color:#411550;
}
/* primary buttons: one consistent hover deepening */
.ord-form .btn-primary:hover,.ord-detail .btn-primary:hover,
.scan-pg .btn-primary:hover,.cm-pg .btn-primary:hover,.inv-pg .btn-primary:hover,
.fin .btn-p:hover,.hrm .btn-p:hover,.mkt .btn-p:hover,.wi .btn-p:hover,
.msg-pg .ctl-btn.pri:hover{background:#5b2a86}
/* tabs: inactive = tinted chip with a real border, active = filled purple */
:root:not([data-theme="dark"]) .ptabs{border-bottom:2px solid #cbbde8}
:root:not([data-theme="dark"]) .ptab{background:#f3edfa;border:1px solid #cbbde8;border-bottom:none;border-radius:10px 10px 0 0;margin:0 4px -2px 0;color:#5b4a7a;font-weight:600}
:root:not([data-theme="dark"]) .ptab.act{background:#411550;border-color:#411550;color:#fff}
:root:not([data-theme="dark"]) .ord-list .view-tabs{background:#efe9f8;border-color:#b7a6d9}
:root:not([data-theme="dark"]) .ord-list .view-tabs button{background:#fff;border:1px solid #cbbde8;color:#5b4a7a}
:root:not([data-theme="dark"]) .ord-list .view-tabs button.active{background:#411550;border-color:#411550;color:#fff}
/* segmented switches: tinted track, filled active segment */
:root:not([data-theme="dark"]) .ord-form .seg{background:#efe9f8;border-color:#b7a6d9}
:root:not([data-theme="dark"]) .ord-form .seg button{color:#5b4a7a;font-weight:600}
:root:not([data-theme="dark"]) .dash-pg .seg,
:root:not([data-theme="dark"]) .dash-pg .seg-light{background:#efe9f8;border:1px solid #cbbde8}
:root:not([data-theme="dark"]) .dash-pg .seg button.on,
:root:not([data-theme="dark"]) .dash-pg .seg-light button.on{background:#411550;color:#fff}
:root:not([data-theme="dark"]) .pur .seg{border:1px solid #cbbde8}
:root:not([data-theme="dark"]) .pur .seg button.on{background:#411550;color:#fff}
/* table headers: a real header band, never plain text on white */
:root:not([data-theme="dark"]) table.tbl th,
:root:not([data-theme="dark"]) .rep .x-table th,
:root:not([data-theme="dark"]) .fin .x-table th,
:root:not([data-theme="dark"]) .wi table.wi-table th,
:root:not([data-theme="dark"]) .ord-list .ord-tbl th{
  background:#efe9f8;color:#411550;border-bottom:2px solid #cbbde8;
}
/* header bar + form fields: visible edges */
:root:not([data-theme="dark"]) .topbar{border-bottom:1px solid #cbbde8;box-shadow:0 1px 5px rgba(65,21,80,.07)}
:root:not([data-theme="dark"]) .inp{border-color:#b7a6d9}
:root:not([data-theme="dark"]) .icon-btn{border:1px solid transparent}
:root:not([data-theme="dark"]) .icon-btn:hover{border-color:#cbbde8}
/* inventory (v2 utility pages): tabs + table headers get the same treatment */
:root:not([data-theme="dark"]) .invx [role="tab"]{background:#f3edfa;border-color:#b7a6d9;color:#411550;font-weight:600;box-shadow:0 1px 2px rgba(65,21,80,.10)}
:root:not([data-theme="dark"]) .invx [role="tab"]:hover{background:#e9dff7;border-color:#411550}
:root:not([data-theme="dark"]) .invx [role="tab"][aria-selected="true"]{background:#411550;border-color:#411550;color:#fff}
:root:not([data-theme="dark"]) .invx thead th{background:#efe9f8;color:#411550;border-bottom:2px solid #cbbde8}
/* global fallbacks: pages using these classes without a module wrapper
   (Customers, some Settings/Platform pages) still get real buttons -
   scoped module rules keep winning where they exist */
.btn-primary{background:#411550;color:#fff;border:none;border-radius:10px;padding:10px 18px;font-size:14px;font-weight:600;cursor:pointer;font-family:inherit;display:inline-flex;align-items:center;gap:6px}
.btn-primary:hover{background:#5b2a86}
.btn-primary:disabled{opacity:.55;cursor:not-allowed}
:root:not([data-theme="dark"]) .ctl-btn:not(.pri){background:#f3edfa;border:1px solid #b7a6d9;color:#411550;border-radius:8px;padding:7px 12px;font-size:13px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:6px;font-family:inherit;box-shadow:0 1px 2px rgba(65,21,80,.10)}
:root:not([data-theme="dark"]) .ctl-btn:not(.pri):hover{background:#e9dff7;border-color:#411550}

/* ============ MOBILE TABLE PASS (owner order 2026-12-09 night) ============
   Wide data tables were sliced at the phone screen edge with no sign they
   scroll sideways, which read as "broken design". Three fixes, phones only:
   a soft fade on the right edge of every scrolling table box (signals there
   is more to swipe to), a slim visible scrollbar, and a sticky first column
   so the row identity stays on screen while swiping. Desktop untouched. */
@media (max-width: 820px) {
  .tbl-wrap, .x-table, .wi-table, .invx .overflow-x-auto, .cm-pg .card > div {
    -webkit-mask-image: linear-gradient(to right, #000 calc(100% - 26px), transparent 100%);
            mask-image: linear-gradient(to right, #000 calc(100% - 26px), transparent 100%);
    scrollbar-width: thin;
  }
  .tbl-wrap::-webkit-scrollbar, .x-table::-webkit-scrollbar, .wi-table::-webkit-scrollbar,
  .invx .overflow-x-auto::-webkit-scrollbar, .cm-pg .card > div::-webkit-scrollbar { height: 6px; }
  .tbl-wrap::-webkit-scrollbar-thumb, .x-table::-webkit-scrollbar-thumb, .wi-table::-webkit-scrollbar-thumb,
  .invx .overflow-x-auto::-webkit-scrollbar-thumb, .cm-pg .card > div::-webkit-scrollbar-thumb {
    background: #c9b8e8; border-radius: 3px;
  }
  .tbl td:first-child, .cm-tbl td:first-child {
    position: sticky; left: 0; z-index: 2; background: var(--card);
    box-shadow: 1px 0 0 var(--line);
  }
  .tbl th:first-child, .cm-tbl th:first-child {
    position: sticky; left: 0; z-index: 3;
    box-shadow: 1px 0 0 var(--line);
  }
}

/* DASHBOARD RANGE PILL PASS (2026-12-09): the dashboard date control
   is a range now, so the pill label ("25 Nov – 1 Dec") is longer than
   the old single-day label. Keep the pill on one line and let the KPI
   header wrap cleanly instead of crushing the pill mid-text. */
.dash-pg .today-pill { white-space: nowrap; flex-shrink: 0; }
.dash-pg .kpi-top { flex-wrap: wrap; }

/* Error hunt 2026-12-11: several pages use .modal-overlay/.btn-ghost,
   which were never defined - their dialogs rendered unstyled at the
   page bottom (Customers Add Customer). Alias them to the real
   overlay/button styles. */
.modal-overlay{position:fixed;inset:0;background:rgba(24,10,38,.5);z-index:120;display:flex;align-items:center;justify-content:center;padding:16px}
.modal-overlay .modal{max-height:calc(100dvh - 32px);overflow-y:auto}
.btn-ghost{display:inline-flex;align-items:center;gap:7px;border-radius:10px;padding:9px 16px;font-size:13.5px;font-weight:600;border:1px solid var(--line);background:#fff}
.modal .lbl{display:block;font-size:12.5px;font-weight:600;margin:12px 0 5px}
.modal .fld{width:100%;box-sizing:border-box}

/* ===== In-call UI exact per CallCenter Prototype v5 (ccb- scoped) ===== */
.ccb-fab{background:#16A34A!important}
.ccb-bar{position:fixed;left:50%;transform:translateX(-50%);bottom:16px;z-index:96;background:#fff;color:#1F2937;border:1px solid #D9F2E2;border-radius:16px;padding:10px 14px;display:flex;align-items:center;gap:10px;box-shadow:0 18px 44px rgba(30,10,40,.28);width:min(640px,calc(100vw - 20px));box-sizing:border-box}
.ccb-grip{color:#C4B5D4;display:flex;flex-shrink:0}
.ccb-ic{width:40px;height:40px;border-radius:11px;background:#DCFCE7;color:#16A34A;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0}
.ccb-main{flex:1;min-width:0}
.ccb-top{display:flex;align-items:center;gap:8px;font-size:13.5px;white-space:nowrap;overflow:hidden}
.ccb-who{color:#6B7280;overflow:hidden;text-overflow:ellipsis}
.ccb-ext{background:#F3F4F6;border:1px solid #E5E7EB;color:#374151;border-radius:6px;padding:1px 7px;font-size:11px;font-weight:600;flex-shrink:0}
.ccb-sub{display:flex;align-items:center;gap:8px;margin-top:3px;font-size:12px;color:#6B7280}
.ccb-pill{border-radius:999px;padding:1px 9px;font-size:11.5px;font-weight:600;background:#FEF3C7;color:#B45309}
.ccb-pill.ok{background:#DCFCE7;color:#15803D}
.ccb-pill.info{background:#DBEAFE;color:#1D4ED8}
.ccb-timer{font-variant-numeric:tabular-nums;font-weight:700;color:#16A34A}
.ccb-bars{display:inline-flex;align-items:flex-end;gap:2px}
.ccb-bars i{width:3px;background:#16A34A;border-radius:2px;display:block}
.ccb-bars i:nth-child(1){height:5px}.ccb-bars i:nth-child(2){height:7px}.ccb-bars i:nth-child(3){height:9px}.ccb-bars i:nth-child(4){height:11px}.ccb-bars i:nth-child(5){height:13px}
.ccb-good{background:#DCFCE7;color:#15803D;border-radius:999px;padding:1px 8px;font-size:10.5px;font-weight:700;letter-spacing:.04em}
.ccb-actions{display:flex;gap:6px;flex-shrink:0}
.ccb-btn{width:38px;height:38px;border:none;border-radius:10px;background:transparent;color:#374151;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;font-size:18px;font-family:inherit}
.ccb-btn:hover{background:#F3F4F6}
.ccb-btn.on{background:#F4EDF7;color:#411550}
.ccb-btn.end{background:#DC2626;color:#fff;border-radius:11px}
.ccb-btn.answer{background:#16A34A;color:#fff;border-radius:11px}
.ccb-dtmf{position:fixed;left:50%;transform:translateX(-50%);bottom:92px;z-index:96;background:#fff;border:1px solid #ECE8F0;border-radius:14px;box-shadow:0 18px 44px rgba(30,10,40,.28);padding:10px;display:grid;grid-template-columns:repeat(3,54px);gap:6px}
.ccb-dtmf button{border:1px solid #E5E7EB;background:#F8F7FB;border-radius:9px;padding:9px 0;font-size:15px;font-weight:600;cursor:pointer;font-family:inherit;color:#374151}
.ccb-endednote{position:fixed;left:50%;transform:translateX(-50%);bottom:92px;z-index:96;background:#fff;border:1px solid #ECE8F0;border-radius:10px;padding:8px 14px;font-size:13px;box-shadow:0 12px 30px rgba(30,10,40,.25)}
.ccb-overlay{position:fixed;inset:0;background:rgba(30,10,40,.45);z-index:94;display:flex;align-items:flex-start;justify-content:center;padding:18px 12px 110px;overflow-y:auto;box-sizing:border-box}
.ccb-modal{background:#fff;border-radius:16px;width:460px;max-width:100%;padding:18px;box-shadow:0 24px 60px rgba(30,10,40,.35);box-sizing:border-box}
.ccb-mhead{display:flex;align-items:center;gap:9px;font-size:16px}
.ccb-statuspill{background:#DBEAFE;color:#1D4ED8;border-radius:999px;padding:2px 10px;font-size:11.5px;font-weight:600}
.ccb-x{margin-left:auto;width:30px;height:30px;border:1px solid #E5E7EB;background:#fff;border-radius:8px;cursor:pointer;font-size:16px;color:#374151;flex-shrink:0}
.ccb-msub{font-size:12.5px;color:#6B7280;margin:6px 0 12px;display:flex;gap:7px;align-items:center}
.ccb-src{background:#F4EDF7;color:#411550;border-radius:999px;padding:1px 9px;font-weight:600;font-size:11.5px}
.ccb-alert{background:#FEF2F2;border:1px solid #FECACA;border-radius:12px;padding:12px 14px;margin-bottom:12px}
.ccb-alert b{color:#B91C1C;font-size:13.5px;display:block}
.ccb-alert span{color:#6B7280;font-size:12.5px;display:block;margin:2px 0 9px}
.ccb-alert button{background:#fff;border:1px solid #E5E7EB;border-radius:8px;padding:6px 14px;font-weight:600;font-size:12.5px;cursor:pointer;font-family:inherit;color:#374151}
.ccb-card{border:1px solid #ECE8F0;border-radius:12px;padding:13px 14px;margin-bottom:12px}
.ccb-label{font-size:10.5px;font-weight:700;letter-spacing:.07em;color:#9CA3AF;margin-bottom:7px}
.ccb-cname{font-size:15.5px}
.ccb-crow{display:flex;align-items:center;gap:8px;margin-top:5px;font-size:13.5px;flex-wrap:wrap}
.ccb-cicon{width:26px;height:26px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;border:none;cursor:pointer;flex-shrink:0}
.ccb-cicon.blue{background:#EFF6FF;color:#2563EB}
.ccb-cicon.green{background:#16A34A;color:#fff}
.ccb-cicon.red{background:#FEF2F2;color:#DC2626}
.ccb-livepill{border:1px solid #BBF7D0;color:#15803D;border-radius:999px;padding:2px 10px;font-size:12px;font-weight:700;font-variant-numeric:tabular-nums}
.ccb-addr{font-size:12.5px;color:#4B5563;margin-top:7px;display:flex;gap:5px;align-items:center}
.ccb-greenbar{background:#F0FDF4;border:1px solid #BBF7D0;border-radius:11px;padding:9px 13px;display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:#166534;margin-bottom:12px}
.ccb-greenright{margin-left:auto;color:#16A34A}
.ccb-item{display:flex;gap:11px;align-items:center;padding:4px 0}
.ccb-thumb{width:40px;height:40px;border-radius:9px;background:#411550;color:#fff;display:inline-flex;align-items:center;justify-content:center;font-weight:700;flex-shrink:0}
.ccb-imain{flex:1;min-width:0}
.ccb-imain b{display:block;font-size:13.5px}
.ccb-imain small{color:#6B7280;font-size:12px}
.ccb-drow{display:flex;justify-content:space-between;gap:12px;font-size:13px;color:#4B5563;padding:4px 0}
.ccb-drow b{color:#1F2937;display:inline-flex;gap:5px;align-items:center}
.ccb-drow.total{border-top:1px solid #F3F4F6;margin-top:5px;padding-top:8px}
.ccb-histhead{font-weight:700;font-size:13.5px;display:flex;gap:7px;align-items:center;margin-bottom:10px}
.ccb-count{background:#F3F4F6;border-radius:999px;padding:0 8px;font-size:11.5px;color:#4B5563}
.ccb-hist{border:1px solid #ECE8F0;border-radius:11px;padding:10px 12px;margin-bottom:9px}
.ccb-hist.ok{background:#F0FDF4;border-color:#DCFCE7}
.ccb-hrow{display:flex;gap:7px;align-items:center;flex-wrap:wrap;font-size:12.5px}
.ccb-hpill{border-radius:999px;padding:2px 9px;font-size:10.5px;font-weight:700;letter-spacing:.03em}
.ccb-hpill.ok{background:#DCFCE7;color:#15803D}
.ccb-hpill.bad{background:#FEF3C7;color:#B45309}
.ccb-htime{text-align:right;font-size:11.5px;color:#6B7280;margin-top:2px}
.ccb-hdur{font-size:12.5px;color:#4B5563;margin-top:6px;display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.ccb-hdur audio{height:32px;flex:1;min-width:160px}
.ccb-foot{display:flex;gap:9px;flex-wrap:wrap}
.ccb-confirm{flex:1;background:#16A34A;color:#fff;border:none;border-radius:10px;padding:11px;font-weight:700;font-size:13.5px;cursor:pointer;font-family:inherit;min-width:130px}
.ccb-change{flex:1;border:1px solid #E5E7EB;border-radius:10px;padding:11px;font-weight:600;font-size:13.5px;color:#374151;text-decoration:none;text-align:center;min-width:100px;box-sizing:border-box}
.ccb-cancel{flex:1;background:#fff;border:1px solid #FECACA;color:#DC2626;border-radius:10px;padding:11px;font-weight:600;font-size:13.5px;cursor:pointer;font-family:inherit;min-width:120px}
.ccb-statussel{width:100%;border:1px solid #E5E7EB;border-radius:9px;padding:9px;font-size:13px;font-family:inherit;color:#374151;background:#F8F7FB}
.ccb-manual{margin-bottom:12px}
.ccb-note{background:#F8F7FB;border:1px solid #ECE8F0;border-radius:9px;padding:9px 12px;font-size:12.5px;color:#374151;margin-bottom:10px;text-align:center}
.ccb-dial{display:block;text-align:center;font-size:12.5px;font-weight:600;color:#411550;margin-bottom:10px}
.ccb-outcomes{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.ccb-out{border:1px solid #E5E7EB;background:#F8F7FB;border-radius:9px;padding:9px 6px;font-size:13px;font-weight:600;cursor:pointer;font-family:inherit;color:#374151}
.ccb-out.ok{background:#DCFCE7;border-color:#BBF7D0;color:#15803D}
.ccb-out.bad{background:#FDECEC;border-color:#FECACA;color:#B42318}
.ccb-endwithout{width:100%;margin-top:10px;background:#411550;color:#fff;border:none;border-radius:9px;padding:10px;font-size:13.5px;font-weight:600;cursor:pointer;font-family:inherit}
/* Dial pad */
.ccb-pad{position:fixed;right:18px;bottom:84px;z-index:95;width:320px;max-width:calc(100vw - 24px);background:#fff;border-radius:16px;box-shadow:0 24px 60px rgba(30,10,40,.35);padding:16px;box-sizing:border-box}
.ccb-padhead{display:flex;align-items:center;font-size:14.5px;margin-bottom:10px}
.ccb-ready{background:#F0FDF4;border:1px solid #BBF7D0;color:#15803D;border-radius:9px;padding:8px 12px;font-size:12.5px;font-weight:600;display:flex;gap:8px;align-items:center;margin-bottom:12px}
.ccb-ready.off{background:#FEF3C7;border-color:#FDE68A;color:#B45309}
.ccb-dot{width:8px;height:8px;border-radius:50%;background:#16A34A;flex-shrink:0}
.ccb-ready.off .ccb-dot{background:#D97706}
.ccb-tabs{display:flex;background:#F3F4F6;border-radius:10px;padding:3px;margin-bottom:12px}
.ccb-tabs button{flex:1;border:none;background:transparent;border-radius:8px;padding:8px;font-size:13px;font-weight:600;color:#6B7280;cursor:pointer;font-family:inherit}
.ccb-tabs button.on{background:#fff;color:#1F2937;box-shadow:0 1px 4px rgba(0,0,0,.12)}
.ccb-num{width:100%;border:2px solid #7C3AED;background:#fff;border-radius:11px;padding:11px 12px;font-size:17px;font-weight:600;letter-spacing:.06em;font-family:inherit;color:#1F2937;margin-bottom:14px;text-align:center;box-sizing:border-box;outline:none}
.ccb-keys{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;justify-items:center;margin-bottom:8px}
.ccb-keys button{width:62px;height:62px;border-radius:50%;border:1px solid #E5E7EB;background:#fff;cursor:pointer;font-family:inherit;color:#1F2937;display:flex;flex-direction:column;align-items:center;justify-content:center;line-height:1.1}
.ccb-keys button:active{background:#F4EDF7}
.ccb-keys b{font-size:19px;font-weight:600}
.ccb-keys small{font-size:8.5px;letter-spacing:.14em;color:#9CA3AF;font-weight:700}
.ccb-padfoot{display:flex;align-items:center;justify-content:space-between;padding:0 8px}
.ccb-clear{border:none;background:transparent;font-size:13.5px;font-weight:600;color:#374151;cursor:pointer;font-family:inherit;width:62px}
.ccb-callbtn{width:58px;height:58px;border-radius:50%;border:none;background:#16A34A;color:#fff;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;box-shadow:0 8px 20px rgba(22,163,74,.4)}
.ccb-callbtn:disabled{opacity:.45;cursor:not-allowed}
.ccb-back{border:none;background:transparent;color:#4B5563;cursor:pointer;width:62px;display:inline-flex;justify-content:center}
.ccb-helper{text-align:center;font-size:11.5px;color:#6B7280;margin:12px 0 0}
.ccb-err{color:#B42318;font-size:12.5px;text-align:center;margin:6px 0}
.ccb-recent button{width:100%;text-align:left;border:none;border-bottom:1px solid #F3F4F6;background:#fff;padding:11px 4px;cursor:pointer;font-family:inherit}
.ccb-recent b{display:block;font-size:13.5px;color:#1F2937}
.ccb-recent span{font-size:12px;color:#6B7280}
@media (max-width:560px){
  .ccb-bar{gap:7px;padding:9px 10px}
  .ccb-grip,.ccb-bars,.ccb-good{display:none}
  .ccb-ic{width:34px;height:34px}
  .ccb-btn{width:34px;height:34px}
  .ccb-top{font-size:12.5px}
  .ccb-overlay{padding:10px 8px 100px}
  .ccb-modal{padding:14px}
  .ccb-confirm,.ccb-change{flex:1 1 42%}
  .ccb-cancel{flex:1 1 100%}
  .ccb-pad{right:12px;bottom:80px}
}

.odx-main-card{background:#fff;border:1px solid #E5E7EB;border-radius:14px;padding:18px;box-shadow:0 1px 2px rgba(17,24,39,.03)}
.odx-main-card .odx-card{box-shadow:none}
.odx-fcard-head{display:flex;justify-content:space-between;align-items:center}
.odx-fill{color:#fff;font-size:11px;font-weight:600;border:1px solid rgba(255,255,255,.55);border-radius:999px;padding:2px 10px;text-decoration:none}
.odx-cards{scrollbar-width:none}.odx-cards::-webkit-scrollbar{display:none}
@media(max-width:760px){.odx-main-card{padding:14px}.odx-approve{position:sticky;bottom:12px;z-index:20;box-shadow:0 8px 24px rgba(22,163,74,.35)}}

.odx-src-icons{display:flex;gap:6px;flex-wrap:wrap}
.odx-src-ic{width:30px;height:30px;border-radius:50%;border:1.5px solid #E5E7EB;background:#fff;font-weight:700;font-size:12px;cursor:pointer;color:#64748B}
.odx-src-ic.on{background:#411550;color:#fff;border-color:#411550}
button.odx-toggle{border:none;cursor:pointer;padding:0}

/* WooCommerce origin mark beside our status (owner 2026-12-17) */
.woo-origin-badge{display:inline-block;margin-top:3px;font-size:10.5px;font-weight:600;color:#5b4a68;background:#F3EEF7;border:1px solid #E3D9EE;border-radius:999px;padding:1px 7px;white-space:nowrap}
.woo-origin-chip{font-size:11.5px}
*, ::before, ::after{
  --tw-border-spacing-x:0;
  --tw-border-spacing-y:0;
  --tw-translate-x:0;
  --tw-translate-y:0;
  --tw-rotate:0;
  --tw-skew-x:0;
  --tw-skew-y:0;
  --tw-scale-x:1;
  --tw-scale-y:1;
  --tw-pan-x: ;
  --tw-pan-y: ;
  --tw-pinch-zoom: ;
  --tw-scroll-snap-strictness:proximity;
  --tw-gradient-from-position: ;
  --tw-gradient-via-position: ;
  --tw-gradient-to-position: ;
  --tw-ordinal: ;
  --tw-slashed-zero: ;
  --tw-numeric-figure: ;
  --tw-numeric-spacing: ;
  --tw-numeric-fraction: ;
  --tw-ring-inset: ;
  --tw-ring-offset-width:0px;
  --tw-ring-offset-color:#fff;
  --tw-ring-color:rgb(59 130 246 / 0.5);
  --tw-ring-offset-shadow:0 0 #0000;
  --tw-ring-shadow:0 0 #0000;
  --tw-shadow:0 0 #0000;
  --tw-shadow-colored:0 0 #0000;
  --tw-blur: ;
  --tw-brightness: ;
  --tw-contrast: ;
  --tw-grayscale: ;
  --tw-hue-rotate: ;
  --tw-invert: ;
  --tw-saturate: ;
  --tw-sepia: ;
  --tw-drop-shadow: ;
  --tw-backdrop-blur: ;
  --tw-backdrop-brightness: ;
  --tw-backdrop-contrast: ;
  --tw-backdrop-grayscale: ;
  --tw-backdrop-hue-rotate: ;
  --tw-backdrop-invert: ;
  --tw-backdrop-opacity: ;
  --tw-backdrop-saturate: ;
  --tw-backdrop-sepia: ;
  --tw-contain-size: ;
  --tw-contain-layout: ;
  --tw-contain-paint: ;
  --tw-contain-style: ;
}
::backdrop{
  --tw-border-spacing-x:0;
  --tw-border-spacing-y:0;
  --tw-translate-x:0;
  --tw-translate-y:0;
  --tw-rotate:0;
  --tw-skew-x:0;
  --tw-skew-y:0;
  --tw-scale-x:1;
  --tw-scale-y:1;
  --tw-pan-x: ;
  --tw-pan-y: ;
  --tw-pinch-zoom: ;
  --tw-scroll-snap-strictness:proximity;
  --tw-gradient-from-position: ;
  --tw-gradient-via-position: ;
  --tw-gradient-to-position: ;
  --tw-ordinal: ;
  --tw-slashed-zero: ;
  --tw-numeric-figure: ;
  --tw-numeric-spacing: ;
  --tw-numeric-fraction: ;
  --tw-ring-inset: ;
  --tw-ring-offset-width:0px;
  --tw-ring-offset-color:#fff;
  --tw-ring-color:rgb(59 130 246 / 0.5);
  --tw-ring-offset-shadow:0 0 #0000;
  --tw-ring-shadow:0 0 #0000;
  --tw-shadow:0 0 #0000;
  --tw-shadow-colored:0 0 #0000;
  --tw-blur: ;
  --tw-brightness: ;
  --tw-contrast: ;
  --tw-grayscale: ;
  --tw-hue-rotate: ;
  --tw-invert: ;
  --tw-saturate: ;
  --tw-sepia: ;
  --tw-drop-shadow: ;
  --tw-backdrop-blur: ;
  --tw-backdrop-brightness: ;
  --tw-backdrop-contrast: ;
  --tw-backdrop-grayscale: ;
  --tw-backdrop-hue-rotate: ;
  --tw-backdrop-invert: ;
  --tw-backdrop-opacity: ;
  --tw-backdrop-saturate: ;
  --tw-backdrop-sepia: ;
  --tw-contain-size: ;
  --tw-contain-layout: ;
  --tw-contain-paint: ;
  --tw-contain-style: ;
}
/* ! tailwindcss v3.4.19 | MIT License | https://tailwindcss.com *//*
1. Prevent padding and border from affecting element width. (https://github.com/mozdevs/cssremedy/issues/4)
2. Allow adding a border to an element by just adding a border-width. (https://github.com/tailwindcss/tailwindcss/pull/116)
*/

*,
::before,
::after {
  box-sizing: border-box; /* 1 */
  border-width: 0; /* 2 */
  border-style: solid; /* 2 */
  border-color: #e5e7eb; /* 2 */
}

::before,
::after {
  --tw-content: '';
}

/*
1. Use a consistent sensible line-height in all browsers.
2. Prevent adjustments of font size after orientation changes in iOS.
3. Use a more readable tab size.
4. Use the user's configured `sans` font-family by default.
5. Use the user's configured `sans` font-feature-settings by default.
6. Use the user's configured `sans` font-variation-settings by default.
7. Disable tap highlights on iOS
*/

html,
:host {
  line-height: 1.5; /* 1 */
  -webkit-text-size-adjust: 100%; /* 2 */
  -moz-tab-size: 4; /* 3 */
  -o-tab-size: 4;
     tab-size: 4; /* 3 */
  font-family: Figtree, ui-sans-serif, system-ui, sans-serif, "Apple Color Emoji", "Segoe UI Emoji", "Segoe UI Symbol", "Noto Color Emoji"; /* 4 */
  font-feature-settings: normal; /* 5 */
  font-variation-settings: normal; /* 6 */
  -webkit-tap-highlight-color: transparent; /* 7 */
}

/*
1. Remove the margin in all browsers.
2. Inherit line-height from `html` so users can set them as a class directly on the `html` element.
*/

body {
  margin: 0; /* 1 */
  line-height: inherit; /* 2 */
}

/*
1. Add the correct height in Firefox.
2. Correct the inheritance of border color in Firefox. (https://bugzilla.mozilla.org/show_bug.cgi?id=190655)
3. Ensure horizontal rules are visible by default.
*/

hr {
  height: 0; /* 1 */
  color: inherit; /* 2 */
  border-top-width: 1px; /* 3 */
}

/*
Add the correct text decoration in Chrome, Edge, and Safari.
*/

abbr:where([title]) {
  -webkit-text-decoration: underline dotted;
          text-decoration: underline dotted;
}

/*
Remove the default font size and weight for headings.
*/

h1,
h2,
h3,
h4,
h5,
h6 {
  font-size: inherit;
  font-weight: inherit;
}

/*
Reset links to optimize for opt-in styling instead of opt-out.
*/

a {
  color: inherit;
  text-decoration: inherit;
}

/*
Add the correct font weight in Edge and Safari.
*/

b,
strong {
  font-weight: bolder;
}

/*
1. Use the user's configured `mono` font-family by default.
2. Use the user's configured `mono` font-feature-settings by default.
3. Use the user's configured `mono` font-variation-settings by default.
4. Correct the odd `em` font sizing in all browsers.
*/

code,
kbd,
samp,
pre {
  font-family: "IBM Plex Mono", ui-monospace, SFMono-Regular, monospace; /* 1 */
  font-feature-settings: normal; /* 2 */
  font-variation-settings: normal; /* 3 */
  font-size: 1em; /* 4 */
}

/*
Add the correct font size in all browsers.
*/

small {
  font-size: 80%;
}

/*
Prevent `sub` and `sup` elements from affecting the line height in all browsers.
*/

sub,
sup {
  font-size: 75%;
  line-height: 0;
  position: relative;
  vertical-align: baseline;
}

sub {
  bottom: -0.25em;
}

sup {
  top: -0.5em;
}

/*
1. Remove text indentation from table contents in Chrome and Safari. (https://bugs.chromium.org/p/chromium/issues/detail?id=999088, https://bugs.webkit.org/show_bug.cgi?id=201297)
2. Correct table border color inheritance in all Chrome and Safari. (https://bugs.chromium.org/p/chromium/issues/detail?id=935729, https://bugs.webkit.org/show_bug.cgi?id=195016)
3. Remove gaps between table borders by default.
*/

table {
  text-indent: 0; /* 1 */
  border-color: inherit; /* 2 */
  border-collapse: collapse; /* 3 */
}

/*
1. Change the font styles in all browsers.
2. Remove the margin in Firefox and Safari.
3. Remove default padding in all browsers.
*/

button,
input,
optgroup,
select,
textarea {
  font-family: inherit; /* 1 */
  font-feature-settings: inherit; /* 1 */
  font-variation-settings: inherit; /* 1 */
  font-size: 100%; /* 1 */
  font-weight: inherit; /* 1 */
  line-height: inherit; /* 1 */
  letter-spacing: inherit; /* 1 */
  color: inherit; /* 1 */
  margin: 0; /* 2 */
  padding: 0; /* 3 */
}

/*
Remove the inheritance of text transform in Edge and Firefox.
*/

button,
select {
  text-transform: none;
}

/*
1. Correct the inability to style clickable types in iOS and Safari.
2. Remove default button styles.
*/

button,
input:where([type='button']),
input:where([type='reset']),
input:where([type='submit']) {
  -webkit-appearance: button; /* 1 */
  background-color: transparent; /* 2 */
  background-image: none; /* 2 */
}

/*
Use the modern Firefox focus style for all focusable elements.
*/

:-moz-focusring {
  outline: auto;
}

/*
Remove the additional `:invalid` styles in Firefox. (https://github.com/mozilla/gecko-dev/blob/2f9eacd9d3d995c937b4251a5557d95d494c9be1/layout/style/res/forms.css#L728-L737)
*/

:-moz-ui-invalid {
  box-shadow: none;
}

/*
Add the correct vertical alignment in Chrome and Firefox.
*/

progress {
  vertical-align: baseline;
}

/*
Correct the cursor style of increment and decrement buttons in Safari.
*/

::-webkit-inner-spin-button,
::-webkit-outer-spin-button {
  height: auto;
}

/*
1. Correct the odd appearance in Chrome and Safari.
2. Correct the outline style in Safari.
*/

[type='search'] {
  -webkit-appearance: textfield; /* 1 */
  outline-offset: -2px; /* 2 */
}

/*
Remove the inner padding in Chrome and Safari on macOS.
*/

::-webkit-search-decoration {
  -webkit-appearance: none;
}

/*
1. Correct the inability to style clickable types in iOS and Safari.
2. Change font properties to `inherit` in Safari.
*/

::-webkit-file-upload-button {
  -webkit-appearance: button; /* 1 */
  font: inherit; /* 2 */
}

/*
Add the correct display in Chrome and Safari.
*/

summary {
  display: list-item;
}

/*
Removes the default spacing and border for appropriate elements.
*/

blockquote,
dl,
dd,
h1,
h2,
h3,
h4,
h5,
h6,
hr,
figure,
p,
pre {
  margin: 0;
}

fieldset {
  margin: 0;
  padding: 0;
}

legend {
  padding: 0;
}

ol,
ul,
menu {
  list-style: none;
  margin: 0;
  padding: 0;
}

/*
Reset default styling for dialogs.
*/
dialog {
  padding: 0;
}

/*
Prevent resizing textareas horizontally by default.
*/

textarea {
  resize: vertical;
}

/*
1. Reset the default placeholder opacity in Firefox. (https://github.com/tailwindlabs/tailwindcss/issues/3300)
2. Set the default placeholder color to the user's configured gray 400 color.
*/

input::-moz-placeholder, textarea::-moz-placeholder {
  opacity: 1; /* 1 */
  color: #9ca3af; /* 2 */
}

input::placeholder,
textarea::placeholder {
  opacity: 1; /* 1 */
  color: #9ca3af; /* 2 */
}

/*
Set the default cursor for buttons.
*/

button,
[role="button"] {
  cursor: pointer;
}

/*
Make sure disabled buttons don't get the pointer cursor.
*/
:disabled {
  cursor: default;
}

/*
1. Make replaced elements `display: block` by default. (https://github.com/mozdevs/cssremedy/issues/14)
2. Add `vertical-align: middle` to align replaced elements more sensibly by default. (https://github.com/jensimmons/cssremedy/issues/14#issuecomment-634934210)
   This can trigger a poorly considered lint error in some tools but is included by design.
*/

img,
svg,
video,
canvas,
audio,
iframe,
embed,
object {
  display: block; /* 1 */
  vertical-align: middle; /* 2 */
}

/*
Constrain images and videos to the parent width and preserve their intrinsic aspect ratio. (https://github.com/mozdevs/cssremedy/issues/14)
*/

img,
video {
  max-width: 100%;
  height: auto;
}

/* Make elements with the HTML hidden attribute stay hidden by default */
[hidden]:where(:not([hidden="until-found"])) {
  display: none;
}
input:where([type='text']),input:where(:not([type])),input:where([type='email']),input:where([type='url']),input:where([type='password']),input:where([type='number']),input:where([type='date']),input:where([type='datetime-local']),input:where([type='month']),input:where([type='search']),input:where([type='tel']),input:where([type='time']),input:where([type='week']),select:where([multiple]),textarea,select{
  -webkit-appearance:none;
     -moz-appearance:none;
          appearance:none;
  background-color:#fff;
  border-color:#6b7280;
  border-width:1px;
  border-radius:0px;
  padding-top:0.5rem;
  padding-right:0.75rem;
  padding-bottom:0.5rem;
  padding-left:0.75rem;
  font-size:1rem;
  line-height:1.5rem;
  --tw-shadow:0 0 #0000;
}
input:where([type='text']):focus, input:where(:not([type])):focus, input:where([type='email']):focus, input:where([type='url']):focus, input:where([type='password']):focus, input:where([type='number']):focus, input:where([type='date']):focus, input:where([type='datetime-local']):focus, input:where([type='month']):focus, input:where([type='search']):focus, input:where([type='tel']):focus, input:where([type='time']):focus, input:where([type='week']):focus, select:where([multiple]):focus, textarea:focus, select:focus{
  outline:2px solid transparent;
  outline-offset:2px;
  --tw-ring-inset:var(--tw-empty,/*!*/ /*!*/);
  --tw-ring-offset-width:0px;
  --tw-ring-offset-color:#fff;
  --tw-ring-color:#2563eb;
  --tw-ring-offset-shadow:var(--tw-ring-inset) 0 0 0 var(--tw-ring-offset-width) var(--tw-ring-offset-color);
  --tw-ring-shadow:var(--tw-ring-inset) 0 0 0 calc(1px + var(--tw-ring-offset-width)) var(--tw-ring-color);
  box-shadow:var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow);
  border-color:#2563eb;
}
input::-moz-placeholder, textarea::-moz-placeholder{
  color:#6b7280;
  opacity:1;
}
input::placeholder,textarea::placeholder{
  color:#6b7280;
  opacity:1;
}
::-webkit-datetime-edit-fields-wrapper{
  padding:0;
}
::-webkit-date-and-time-value{
  min-height:1.5em;
  text-align:inherit;
}
::-webkit-datetime-edit{
  display:inline-flex;
}
::-webkit-datetime-edit,::-webkit-datetime-edit-year-field,::-webkit-datetime-edit-month-field,::-webkit-datetime-edit-day-field,::-webkit-datetime-edit-hour-field,::-webkit-datetime-edit-minute-field,::-webkit-datetime-edit-second-field,::-webkit-datetime-edit-millisecond-field,::-webkit-datetime-edit-meridiem-field{
  padding-top:0;
  padding-bottom:0;
}
select{
  background-image:url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3e%3cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3e%3c/svg%3e");
  background-position:right 0.5rem center;
  background-repeat:no-repeat;
  background-size:1.5em 1.5em;
  padding-right:2.5rem;
  -webkit-print-color-adjust:exact;
          print-color-adjust:exact;
}
select:where([multiple]),select:where([size]:not([size="1"])){
  background-image:initial;
  background-position:initial;
  background-repeat:unset;
  background-size:initial;
  padding-right:0.75rem;
  -webkit-print-color-adjust:unset;
          print-color-adjust:unset;
}
input:where([type='checkbox']),input:where([type='radio']){
  -webkit-appearance:none;
     -moz-appearance:none;
          appearance:none;
  padding:0;
  -webkit-print-color-adjust:exact;
          print-color-adjust:exact;
  display:inline-block;
  vertical-align:middle;
  background-origin:border-box;
  -webkit-user-select:none;
     -moz-user-select:none;
          user-select:none;
  flex-shrink:0;
  height:1rem;
  width:1rem;
  color:#2563eb;
  background-color:#fff;
  border-color:#6b7280;
  border-width:1px;
  --tw-shadow:0 0 #0000;
}
input:where([type='checkbox']){
  border-radius:0px;
}
input:where([type='radio']){
  border-radius:100%;
}
input:where([type='checkbox']):focus,input:where([type='radio']):focus{
  outline:2px solid transparent;
  outline-offset:2px;
  --tw-ring-inset:var(--tw-empty,/*!*/ /*!*/);
  --tw-ring-offset-width:2px;
  --tw-ring-offset-color:#fff;
  --tw-ring-color:#2563eb;
  --tw-ring-offset-shadow:var(--tw-ring-inset) 0 0 0 var(--tw-ring-offset-width) var(--tw-ring-offset-color);
  --tw-ring-shadow:var(--tw-ring-inset) 0 0 0 calc(2px + var(--tw-ring-offset-width)) var(--tw-ring-color);
  box-shadow:var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow);
}
input:where([type='checkbox']):checked,input:where([type='radio']):checked{
  border-color:transparent;
  background-color:currentColor;
  background-size:100% 100%;
  background-position:center;
  background-repeat:no-repeat;
}
input:where([type='checkbox']):checked{
  background-image:url("data:image/svg+xml,%3csvg viewBox='0 0 16 16' fill='white' xmlns='http://www.w3.org/2000/svg'%3e%3cpath d='M12.207 4.793a1 1 0 010 1.414l-5 5a1 1 0 01-1.414 0l-2-2a1 1 0 011.414-1.414L6.5 9.086l4.293-4.293a1 1 0 011.414 0z'/%3e%3c/svg%3e");
}
@media (forced-colors: active) {
  input:where([type='checkbox']):checked{
    -webkit-appearance:auto;
       -moz-appearance:auto;
            appearance:auto;
  }
}
input:where([type='radio']):checked{
  background-image:url("data:image/svg+xml,%3csvg viewBox='0 0 16 16' fill='white' xmlns='http://www.w3.org/2000/svg'%3e%3ccircle cx='8' cy='8' r='3'/%3e%3c/svg%3e");
}
@media (forced-colors: active) {
  input:where([type='radio']):checked{
    -webkit-appearance:auto;
       -moz-appearance:auto;
            appearance:auto;
  }
}
input:where([type='checkbox']):checked:hover,input:where([type='checkbox']):checked:focus,input:where([type='radio']):checked:hover,input:where([type='radio']):checked:focus{
  border-color:transparent;
  background-color:currentColor;
}
input:where([type='checkbox']):indeterminate{
  background-image:url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 16 16'%3e%3cpath stroke='white' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='M4 8h8'/%3e%3c/svg%3e");
  border-color:transparent;
  background-color:currentColor;
  background-size:100% 100%;
  background-position:center;
  background-repeat:no-repeat;
}
@media (forced-colors: active) {
  input:where([type='checkbox']):indeterminate{
    -webkit-appearance:auto;
       -moz-appearance:auto;
            appearance:auto;
  }
}
input:where([type='checkbox']):indeterminate:hover,input:where([type='checkbox']):indeterminate:focus{
  border-color:transparent;
  background-color:currentColor;
}
input:where([type='file']){
  background:unset;
  border-color:inherit;
  border-width:0;
  border-radius:0;
  padding:0;
  font-size:unset;
  line-height:inherit;
}
input:where([type='file']):focus{
  outline:1px solid ButtonText;
  outline:1px auto -webkit-focus-ring-color;
}
.container{
  width:100%;
}
@media (min-width: 640px){
  .container{
    max-width:640px;
  }
}
@media (min-width: 768px){
  .container{
    max-width:768px;
  }
}
@media (min-width: 1024px){
  .container{
    max-width:1024px;
  }
}
@media (min-width: 1280px){
  .container{
    max-width:1280px;
  }
}
@media (min-width: 1536px){
  .container{
    max-width:1536px;
  }
}
.pointer-events-none{
  pointer-events:none;
}
.visible{
  visibility:visible;
}
.fixed{
  position:fixed;
}
.absolute{
  position:absolute;
}
.relative{
  position:relative;
}
.sticky{
  position:sticky;
}
.inset-0{
  inset:0px;
}
.end-0{
  inset-inline-end:0px;
}
.start-0{
  inset-inline-start:0px;
}
.z-40{
  z-index:40;
}
.z-50{
  z-index:50;
}
.mx-auto{
  margin-left:auto;
  margin-right:auto;
}
.-me-0\.5{
  margin-inline-end:-0.125rem;
}
.-me-2{
  margin-inline-end:-0.5rem;
}
.mb-0{
  margin-bottom:0px;
}
.mb-2{
  margin-bottom:0.5rem;
}
.mb-3{
  margin-bottom:0.75rem;
}
.mb-4{
  margin-bottom:1rem;
}
.mb-6{
  margin-bottom:1.5rem;
}
.ml-2{
  margin-left:0.5rem;
}
.ms-2{
  margin-inline-start:0.5rem;
}
.ms-3{
  margin-inline-start:0.75rem;
}
.mt-2{
  margin-top:0.5rem;
}
.mt-3{
  margin-top:0.75rem;
}
.mt-5{
  margin-top:1.25rem;
}
.block{
  display:block;
}
.inline-block{
  display:inline-block;
}
.inline{
  display:inline;
}
.flex{
  display:flex;
}
.inline-flex{
  display:inline-flex;
}
.table{
  display:table;
}
.grid{
  display:grid;
}
.contents{
  display:contents;
}
.hidden{
  display:none;
}
.h-10{
  height:2.5rem;
}
.h-12{
  height:3rem;
}
.h-16{
  height:4rem;
}
.h-2\.5{
  height:0.625rem;
}
.h-4{
  height:1rem;
}
.h-5{
  height:1.25rem;
}
.h-6{
  height:1.5rem;
}
.h-7{
  height:1.75rem;
}
.h-8{
  height:2rem;
}
.h-9{
  height:2.25rem;
}
.h-full{
  height:100%;
}
.min-h-\[80px\]{
  min-height:80px;
}
.min-h-screen{
  min-height:100vh;
}
.w-10{
  width:2.5rem;
}
.w-11{
  width:2.75rem;
}
.w-16{
  width:4rem;
}
.w-2\.5{
  width:0.625rem;
}
.w-24{
  width:6rem;
}
.w-28{
  width:7rem;
}
.w-4{
  width:1rem;
}
.w-44{
  width:11rem;
}
.w-48{
  width:12rem;
}
.w-5{
  width:1.25rem;
}
.w-6{
  width:1.5rem;
}
.w-8{
  width:2rem;
}
.w-auto{
  width:auto;
}
.w-full{
  width:100%;
}
.min-w-0{
  min-width:0px;
}
.min-w-8{
  min-width:2rem;
}
.min-w-\[140px\]{
  min-width:140px;
}
.min-w-\[160px\]{
  min-width:160px;
}
.min-w-\[180px\]{
  min-width:180px;
}
.min-w-\[2rem\]{
  min-width:2rem;
}
.max-w-2xl{
  max-width:42rem;
}
.max-w-7xl{
  max-width:80rem;
}
.max-w-\[220px\]{
  max-width:220px;
}
.max-w-\[260px\]{
  max-width:260px;
}
.flex-1{
  flex:1 1 0%;
}
.shrink{
  flex-shrink:1;
}
.shrink-0{
  flex-shrink:0;
}
.caption-bottom{
  caption-side:bottom;
}
.origin-top{
  transform-origin:top;
}
.translate-x-0{
  --tw-translate-x:0px;
  transform:translate(var(--tw-translate-x), var(--tw-translate-y)) rotate(var(--tw-rotate)) skewX(var(--tw-skew-x)) skewY(var(--tw-skew-y)) scaleX(var(--tw-scale-x)) scaleY(var(--tw-scale-y));
}
.translate-x-5{
  --tw-translate-x:1.25rem;
  transform:translate(var(--tw-translate-x), var(--tw-translate-y)) rotate(var(--tw-rotate)) skewX(var(--tw-skew-x)) skewY(var(--tw-skew-y)) scaleX(var(--tw-scale-x)) scaleY(var(--tw-scale-y));
}
.translate-y-0{
  --tw-translate-y:0px;
  transform:translate(var(--tw-translate-x), var(--tw-translate-y)) rotate(var(--tw-rotate)) skewX(var(--tw-skew-x)) skewY(var(--tw-skew-y)) scaleX(var(--tw-scale-x)) scaleY(var(--tw-scale-y));
}
.translate-y-4{
  --tw-translate-y:1rem;
  transform:translate(var(--tw-translate-x), var(--tw-translate-y)) rotate(var(--tw-rotate)) skewX(var(--tw-skew-x)) skewY(var(--tw-skew-y)) scaleX(var(--tw-scale-x)) scaleY(var(--tw-scale-y));
}
.scale-100{
  --tw-scale-x:1;
  --tw-scale-y:1;
  transform:translate(var(--tw-translate-x), var(--tw-translate-y)) rotate(var(--tw-rotate)) skewX(var(--tw-skew-x)) skewY(var(--tw-skew-y)) scaleX(var(--tw-scale-x)) scaleY(var(--tw-scale-y));
}
.scale-95{
  --tw-scale-x:.95;
  --tw-scale-y:.95;
  transform:translate(var(--tw-translate-x), var(--tw-translate-y)) rotate(var(--tw-rotate)) skewX(var(--tw-skew-x)) skewY(var(--tw-skew-y)) scaleX(var(--tw-scale-x)) scaleY(var(--tw-scale-y));
}
.transform{
  transform:translate(var(--tw-translate-x), var(--tw-translate-y)) rotate(var(--tw-rotate)) skewX(var(--tw-skew-x)) skewY(var(--tw-skew-y)) scaleX(var(--tw-scale-x)) scaleY(var(--tw-scale-y));
}
@keyframes ping{
  75%, 100%{
    transform:scale(2);
    opacity:0;
  }
}
.animate-ping{
  animation:ping 1s cubic-bezier(0, 0, 0.2, 1) infinite;
}
.cursor-pointer{
  cursor:pointer;
}
.resize{
  resize:both;
}
.grid-cols-1{
  grid-template-columns:repeat(1, minmax(0, 1fr));
}
.grid-cols-2{
  grid-template-columns:repeat(2, minmax(0, 1fr));
}
.flex-col{
  flex-direction:column;
}
.flex-wrap{
  flex-wrap:wrap;
}
.items-start{
  align-items:flex-start;
}
.items-center{
  align-items:center;
}
.justify-end{
  justify-content:flex-end;
}
.justify-center{
  justify-content:center;
}
.justify-between{
  justify-content:space-between;
}
.gap-1{
  gap:0.25rem;
}
.gap-2{
  gap:0.5rem;
}
.gap-3{
  gap:0.75rem;
}
.gap-4{
  gap:1rem;
}
.space-x-8 > :not([hidden]) ~ :not([hidden]){
  --tw-space-x-reverse:0;
  margin-right:calc(2rem * var(--tw-space-x-reverse));
  margin-left:calc(2rem * calc(1 - var(--tw-space-x-reverse)));
}
.space-y-1 > :not([hidden]) ~ :not([hidden]){
  --tw-space-y-reverse:0;
  margin-top:calc(0.25rem * calc(1 - var(--tw-space-y-reverse)));
  margin-bottom:calc(0.25rem * var(--tw-space-y-reverse));
}
.space-y-1\.5 > :not([hidden]) ~ :not([hidden]){
  --tw-space-y-reverse:0;
  margin-top:calc(0.375rem * calc(1 - var(--tw-space-y-reverse)));
  margin-bottom:calc(0.375rem * var(--tw-space-y-reverse));
}
.space-y-2 > :not([hidden]) ~ :not([hidden]){
  --tw-space-y-reverse:0;
  margin-top:calc(0.5rem * calc(1 - var(--tw-space-y-reverse)));
  margin-bottom:calc(0.5rem * var(--tw-space-y-reverse));
}
.space-y-3 > :not([hidden]) ~ :not([hidden]){
  --tw-space-y-reverse:0;
  margin-top:calc(0.75rem * calc(1 - var(--tw-space-y-reverse)));
  margin-bottom:calc(0.75rem * var(--tw-space-y-reverse));
}
.space-y-4 > :not([hidden]) ~ :not([hidden]){
  --tw-space-y-reverse:0;
  margin-top:calc(1rem * calc(1 - var(--tw-space-y-reverse)));
  margin-bottom:calc(1rem * var(--tw-space-y-reverse));
}
.space-y-5 > :not([hidden]) ~ :not([hidden]){
  --tw-space-y-reverse:0;
  margin-top:calc(1.25rem * calc(1 - var(--tw-space-y-reverse)));
  margin-bottom:calc(1.25rem * var(--tw-space-y-reverse));
}
.space-y-6 > :not([hidden]) ~ :not([hidden]){
  --tw-space-y-reverse:0;
  margin-top:calc(1.5rem * calc(1 - var(--tw-space-y-reverse)));
  margin-bottom:calc(1.5rem * var(--tw-space-y-reverse));
}
.space-y-8 > :not([hidden]) ~ :not([hidden]){
  --tw-space-y-reverse:0;
  margin-top:calc(2rem * calc(1 - var(--tw-space-y-reverse)));
  margin-bottom:calc(2rem * var(--tw-space-y-reverse));
}
.overflow-hidden{
  overflow:hidden;
}
.overflow-x-auto{
  overflow-x:auto;
}
.overflow-y-auto{
  overflow-y:auto;
}
.truncate{
  overflow:hidden;
  text-overflow:ellipsis;
  white-space:nowrap;
}
.whitespace-nowrap{
  white-space:nowrap;
}
.break-all{
  word-break:break-all;
}
.rounded{
  border-radius:0.25rem;
}
.rounded-full{
  border-radius:9999px;
}
.rounded-lg{
  border-radius:0.5rem;
}
.rounded-md{
  border-radius:0.375rem;
}
.rounded-sm{
  border-radius:0.125rem;
}
.rounded-xl{
  border-radius:0.75rem;
}
.border{
  border-width:1px;
}
.border-2{
  border-width:2px;
}
.border-b{
  border-bottom-width:1px;
}
.border-b-2{
  border-bottom-width:2px;
}
.border-l-4{
  border-left-width:4px;
}
.border-t{
  border-top-width:1px;
}
.border-dashed{
  border-style:dashed;
}
.border-amber-200{
  --tw-border-opacity:1;
  border-color:rgb(253 230 138 / var(--tw-border-opacity, 1));
}
.border-gray-100{
  --tw-border-opacity:1;
  border-color:rgb(243 244 246 / var(--tw-border-opacity, 1));
}
.border-gray-200{
  --tw-border-opacity:1;
  border-color:rgb(229 231 235 / var(--tw-border-opacity, 1));
}
.border-gray-300{
  --tw-border-opacity:1;
  border-color:rgb(209 213 219 / var(--tw-border-opacity, 1));
}
.border-green-200{
  --tw-border-opacity:1;
  border-color:rgb(187 247 208 / var(--tw-border-opacity, 1));
}
.border-indigo-400{
  --tw-border-opacity:1;
  border-color:rgb(129 140 248 / var(--tw-border-opacity, 1));
}
.border-red-200{
  --tw-border-opacity:1;
  border-color:rgb(254 202 202 / var(--tw-border-opacity, 1));
}
.border-transparent{
  border-color:transparent;
}
.bg-\[\#FCFBFD\]{
  --tw-bg-opacity:1;
  background-color:rgb(252 251 253 / var(--tw-bg-opacity, 1));
}
.bg-amber-50{
  --tw-bg-opacity:1;
  background-color:rgb(255 251 235 / var(--tw-bg-opacity, 1));
}
.bg-gray-100{
  --tw-bg-opacity:1;
  background-color:rgb(243 244 246 / var(--tw-bg-opacity, 1));
}
.bg-gray-50{
  --tw-bg-opacity:1;
  background-color:rgb(249 250 251 / var(--tw-bg-opacity, 1));
}
.bg-gray-500\/75{
  background-color:rgb(107 114 128 / 0.75);
}
.bg-gray-800{
  --tw-bg-opacity:1;
  background-color:rgb(31 41 55 / var(--tw-bg-opacity, 1));
}
.bg-green-50{
  --tw-bg-opacity:1;
  background-color:rgb(240 253 244 / var(--tw-bg-opacity, 1));
}
.bg-indigo-50{
  --tw-bg-opacity:1;
  background-color:rgb(238 242 255 / var(--tw-bg-opacity, 1));
}
.bg-red-400{
  --tw-bg-opacity:1;
  background-color:rgb(248 113 113 / var(--tw-bg-opacity, 1));
}
.bg-red-50{
  --tw-bg-opacity:1;
  background-color:rgb(254 242 242 / var(--tw-bg-opacity, 1));
}
.bg-red-500{
  --tw-bg-opacity:1;
  background-color:rgb(239 68 68 / var(--tw-bg-opacity, 1));
}
.bg-red-600{
  --tw-bg-opacity:1;
  background-color:rgb(220 38 38 / var(--tw-bg-opacity, 1));
}
.bg-slate-100{
  --tw-bg-opacity:1;
  background-color:rgb(241 245 249 / var(--tw-bg-opacity, 1));
}
.bg-white{
  --tw-bg-opacity:1;
  background-color:rgb(255 255 255 / var(--tw-bg-opacity, 1));
}
.fill-current{
  fill:currentColor;
}
.object-cover{
  -o-object-fit:cover;
     object-fit:cover;
}
.p-0\.5{
  padding:0.125rem;
}
.p-1{
  padding:0.25rem;
}
.p-2{
  padding:0.5rem;
}
.p-3{
  padding:0.75rem;
}
.p-4{
  padding:1rem;
}
.p-5{
  padding:1.25rem;
}
.p-6{
  padding:1.5rem;
}
.p-8{
  padding:2rem;
}
.px-1{
  padding-left:0.25rem;
  padding-right:0.25rem;
}
.px-2{
  padding-left:0.5rem;
  padding-right:0.5rem;
}
.px-3{
  padding-left:0.75rem;
  padding-right:0.75rem;
}
.px-4{
  padding-left:1rem;
  padding-right:1rem;
}
.px-5{
  padding-left:1.25rem;
  padding-right:1.25rem;
}
.py-0\.5{
  padding-top:0.125rem;
  padding-bottom:0.125rem;
}
.py-1{
  padding-top:0.25rem;
  padding-bottom:0.25rem;
}
.py-1\.5{
  padding-top:0.375rem;
  padding-bottom:0.375rem;
}
.py-2{
  padding-top:0.5rem;
  padding-bottom:0.5rem;
}
.py-3{
  padding-top:0.75rem;
  padding-bottom:0.75rem;
}
.py-4{
  padding-top:1rem;
  padding-bottom:1rem;
}
.py-6{
  padding-top:1.5rem;
  padding-bottom:1.5rem;
}
.py-8{
  padding-top:2rem;
  padding-bottom:2rem;
}
.pb-1{
  padding-bottom:0.25rem;
}
.pb-3{
  padding-bottom:0.75rem;
}
.pb-4{
  padding-bottom:1rem;
}
.pe-4{
  padding-inline-end:1rem;
}
.pl-8{
  padding-left:2rem;
}
.pr-7{
  padding-right:1.75rem;
}
.ps-3{
  padding-inline-start:0.75rem;
}
.pt-0{
  padding-top:0px;
}
.pt-1{
  padding-top:0.25rem;
}
.pt-2{
  padding-top:0.5rem;
}
.pt-3{
  padding-top:0.75rem;
}
.pt-4{
  padding-top:1rem;
}
.text-left{
  text-align:left;
}
.text-center{
  text-align:center;
}
.text-start{
  text-align:start;
}
.align-middle{
  vertical-align:middle;
}
.font-sans{
  font-family:Figtree, ui-sans-serif, system-ui, sans-serif, "Apple Color Emoji", "Segoe UI Emoji", "Segoe UI Symbol", "Noto Color Emoji";
}
.text-2xl{
  font-size:1.5rem;
  line-height:2rem;
}
.text-3xl{
  font-size:1.875rem;
  line-height:2.25rem;
}
.text-\[11px\]{
  font-size:11px;
}
.text-base{
  font-size:1rem;
  line-height:1.5rem;
}
.text-lg{
  font-size:1.125rem;
  line-height:1.75rem;
}
.text-sm{
  font-size:0.875rem;
  line-height:1.25rem;
}
.text-xl{
  font-size:1.25rem;
  line-height:1.75rem;
}
.text-xs{
  font-size:0.75rem;
  line-height:1rem;
}
.font-bold{
  font-weight:700;
}
.font-medium{
  font-weight:500;
}
.font-normal{
  font-weight:400;
}
.font-semibold{
  font-weight:600;
}
.uppercase{
  text-transform:uppercase;
}
.lowercase{
  text-transform:lowercase;
}
.italic{
  font-style:italic;
}
.leading-4{
  line-height:1rem;
}
.leading-5{
  line-height:1.25rem;
}
.leading-none{
  line-height:1;
}
.tracking-tight{
  letter-spacing:-0.025em;
}
.tracking-widest{
  letter-spacing:0.1em;
}
.text-\[\#1C0823\]{
  --tw-text-opacity:1;
  color:rgb(28 8 35 / var(--tw-text-opacity, 1));
}
.text-amber-600{
  --tw-text-opacity:1;
  color:rgb(217 119 6 / var(--tw-text-opacity, 1));
}
.text-amber-800{
  --tw-text-opacity:1;
  color:rgb(146 64 14 / var(--tw-text-opacity, 1));
}
.text-emerald-600{
  --tw-text-opacity:1;
  color:rgb(5 150 105 / var(--tw-text-opacity, 1));
}
.text-gray-400{
  --tw-text-opacity:1;
  color:rgb(156 163 175 / var(--tw-text-opacity, 1));
}
.text-gray-500{
  --tw-text-opacity:1;
  color:rgb(107 114 128 / var(--tw-text-opacity, 1));
}
.text-gray-600{
  --tw-text-opacity:1;
  color:rgb(75 85 99 / var(--tw-text-opacity, 1));
}
.text-gray-700{
  --tw-text-opacity:1;
  color:rgb(55 65 81 / var(--tw-text-opacity, 1));
}
.text-gray-800{
  --tw-text-opacity:1;
  color:rgb(31 41 55 / var(--tw-text-opacity, 1));
}
.text-gray-900{
  --tw-text-opacity:1;
  color:rgb(17 24 39 / var(--tw-text-opacity, 1));
}
.text-green-700{
  --tw-text-opacity:1;
  color:rgb(21 128 61 / var(--tw-text-opacity, 1));
}
.text-indigo-600{
  --tw-text-opacity:1;
  color:rgb(79 70 229 / var(--tw-text-opacity, 1));
}
.text-indigo-700{
  --tw-text-opacity:1;
  color:rgb(67 56 202 / var(--tw-text-opacity, 1));
}
.text-red-500{
  --tw-text-opacity:1;
  color:rgb(239 68 68 / var(--tw-text-opacity, 1));
}
.text-red-600{
  --tw-text-opacity:1;
  color:rgb(220 38 38 / var(--tw-text-opacity, 1));
}
.text-red-700{
  --tw-text-opacity:1;
  color:rgb(185 28 28 / var(--tw-text-opacity, 1));
}
.text-white{
  --tw-text-opacity:1;
  color:rgb(255 255 255 / var(--tw-text-opacity, 1));
}
.underline{
  text-decoration-line:underline;
}
.antialiased{
  -webkit-font-smoothing:antialiased;
  -moz-osx-font-smoothing:grayscale;
}
.opacity-0{
  opacity:0;
}
.opacity-100{
  opacity:1;
}
.opacity-25{
  opacity:0.25;
}
.opacity-75{
  opacity:0.75;
}
.shadow{
  --tw-shadow:0 1px 3px 0 rgb(0 0 0 / 0.1), 0 1px 2px -1px rgb(0 0 0 / 0.1);
  --tw-shadow-colored:0 1px 3px 0 var(--tw-shadow-color), 0 1px 2px -1px var(--tw-shadow-color);
  box-shadow:var(--tw-ring-offset-shadow, 0 0 #0000), var(--tw-ring-shadow, 0 0 #0000), var(--tw-shadow);
}
.shadow-lg{
  --tw-shadow:0 10px 15px -3px rgb(0 0 0 / 0.1), 0 4px 6px -4px rgb(0 0 0 / 0.1);
  --tw-shadow-colored:0 10px 15px -3px var(--tw-shadow-color), 0 4px 6px -4px var(--tw-shadow-color);
  box-shadow:var(--tw-ring-offset-shadow, 0 0 #0000), var(--tw-ring-shadow, 0 0 #0000), var(--tw-shadow);
}
.shadow-md{
  --tw-shadow:0 4px 6px -1px rgb(0 0 0 / 0.1), 0 2px 4px -2px rgb(0 0 0 / 0.1);
  --tw-shadow-colored:0 4px 6px -1px var(--tw-shadow-color), 0 2px 4px -2px var(--tw-shadow-color);
  box-shadow:var(--tw-ring-offset-shadow, 0 0 #0000), var(--tw-ring-shadow, 0 0 #0000), var(--tw-shadow);
}
.shadow-sm{
  --tw-shadow:0 1px 2px 0 rgb(0 0 0 / 0.05);
  --tw-shadow-colored:0 1px 2px 0 var(--tw-shadow-color);
  box-shadow:var(--tw-ring-offset-shadow, 0 0 #0000), var(--tw-ring-shadow, 0 0 #0000), var(--tw-shadow);
}
.shadow-xl{
  --tw-shadow:0 20px 25px -5px rgb(0 0 0 / 0.1), 0 8px 10px -6px rgb(0 0 0 / 0.1);
  --tw-shadow-colored:0 20px 25px -5px var(--tw-shadow-color), 0 8px 10px -6px var(--tw-shadow-color);
  box-shadow:var(--tw-ring-offset-shadow, 0 0 #0000), var(--tw-ring-shadow, 0 0 #0000), var(--tw-shadow);
}
.outline-none{
  outline:2px solid transparent;
  outline-offset:2px;
}
.ring{
  --tw-ring-offset-shadow:var(--tw-ring-inset) 0 0 0 var(--tw-ring-offset-width) var(--tw-ring-offset-color);
  --tw-ring-shadow:var(--tw-ring-inset) 0 0 0 calc(3px + var(--tw-ring-offset-width)) var(--tw-ring-color);
  box-shadow:var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow, 0 0 #0000);
}
.ring-0{
  --tw-ring-offset-shadow:var(--tw-ring-inset) 0 0 0 var(--tw-ring-offset-width) var(--tw-ring-offset-color);
  --tw-ring-shadow:var(--tw-ring-inset) 0 0 0 calc(0px + var(--tw-ring-offset-width)) var(--tw-ring-color);
  box-shadow:var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow, 0 0 #0000);
}
.ring-1{
  --tw-ring-offset-shadow:var(--tw-ring-inset) 0 0 0 var(--tw-ring-offset-width) var(--tw-ring-offset-color);
  --tw-ring-shadow:var(--tw-ring-inset) 0 0 0 calc(1px + var(--tw-ring-offset-width)) var(--tw-ring-color);
  box-shadow:var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow, 0 0 #0000);
}
.ring-black{
  --tw-ring-opacity:1;
  --tw-ring-color:rgb(0 0 0 / var(--tw-ring-opacity, 1));
}
.ring-opacity-5{
  --tw-ring-opacity:0.05;
}
.blur{
  --tw-blur:blur(8px);
  filter:var(--tw-blur) var(--tw-brightness) var(--tw-contrast) var(--tw-grayscale) var(--tw-hue-rotate) var(--tw-invert) var(--tw-saturate) var(--tw-sepia) var(--tw-drop-shadow);
}
.filter{
  filter:var(--tw-blur) var(--tw-brightness) var(--tw-contrast) var(--tw-grayscale) var(--tw-hue-rotate) var(--tw-invert) var(--tw-saturate) var(--tw-sepia) var(--tw-drop-shadow);
}
.transition{
  transition-property:color, background-color, border-color, text-decoration-color, fill, stroke, opacity, box-shadow, transform, filter, backdrop-filter;
  transition-timing-function:cubic-bezier(0.4, 0, 0.2, 1);
  transition-duration:150ms;
}
.transition-all{
  transition-property:all;
  transition-timing-function:cubic-bezier(0.4, 0, 0.2, 1);
  transition-duration:150ms;
}
.transition-colors{
  transition-property:color, background-color, border-color, text-decoration-color, fill, stroke;
  transition-timing-function:cubic-bezier(0.4, 0, 0.2, 1);
  transition-duration:150ms;
}
.transition-transform{
  transition-property:transform;
  transition-timing-function:cubic-bezier(0.4, 0, 0.2, 1);
  transition-duration:150ms;
}
.duration-150{
  transition-duration:150ms;
}
.duration-200{
  transition-duration:200ms;
}
.duration-300{
  transition-duration:300ms;
}
.duration-75{
  transition-duration:75ms;
}
.ease-in{
  transition-timing-function:cubic-bezier(0.4, 0, 1, 1);
}
.ease-in-out{
  transition-timing-function:cubic-bezier(0.4, 0, 0.2, 1);
}
.ease-out{
  transition-timing-function:cubic-bezier(0, 0, 0.2, 1);
}
.hover\:border-gray-300:hover{
  --tw-border-opacity:1;
  border-color:rgb(209 213 219 / var(--tw-border-opacity, 1));
}
.hover\:bg-gray-100:hover{
  --tw-bg-opacity:1;
  background-color:rgb(243 244 246 / var(--tw-bg-opacity, 1));
}
.hover\:bg-gray-50:hover{
  --tw-bg-opacity:1;
  background-color:rgb(249 250 251 / var(--tw-bg-opacity, 1));
}
.hover\:bg-gray-700:hover{
  --tw-bg-opacity:1;
  background-color:rgb(55 65 81 / var(--tw-bg-opacity, 1));
}
.hover\:bg-red-50:hover{
  --tw-bg-opacity:1;
  background-color:rgb(254 242 242 / var(--tw-bg-opacity, 1));
}
.hover\:bg-red-500:hover{
  --tw-bg-opacity:1;
  background-color:rgb(239 68 68 / var(--tw-bg-opacity, 1));
}
.hover\:bg-white:hover{
  --tw-bg-opacity:1;
  background-color:rgb(255 255 255 / var(--tw-bg-opacity, 1));
}
.hover\:text-gray-500:hover{
  --tw-text-opacity:1;
  color:rgb(107 114 128 / var(--tw-text-opacity, 1));
}
.hover\:text-gray-700:hover{
  --tw-text-opacity:1;
  color:rgb(55 65 81 / var(--tw-text-opacity, 1));
}
.hover\:text-gray-800:hover{
  --tw-text-opacity:1;
  color:rgb(31 41 55 / var(--tw-text-opacity, 1));
}
.focus\:border-gray-300:focus{
  --tw-border-opacity:1;
  border-color:rgb(209 213 219 / var(--tw-border-opacity, 1));
}
.focus\:border-indigo-500:focus{
  --tw-border-opacity:1;
  border-color:rgb(99 102 241 / var(--tw-border-opacity, 1));
}
.focus\:border-indigo-700:focus{
  --tw-border-opacity:1;
  border-color:rgb(67 56 202 / var(--tw-border-opacity, 1));
}
.focus\:bg-gray-100:focus{
  --tw-bg-opacity:1;
  background-color:rgb(243 244 246 / var(--tw-bg-opacity, 1));
}
.focus\:bg-gray-50:focus{
  --tw-bg-opacity:1;
  background-color:rgb(249 250 251 / var(--tw-bg-opacity, 1));
}
.focus\:bg-gray-700:focus{
  --tw-bg-opacity:1;
  background-color:rgb(55 65 81 / var(--tw-bg-opacity, 1));
}
.focus\:bg-indigo-100:focus{
  --tw-bg-opacity:1;
  background-color:rgb(224 231 255 / var(--tw-bg-opacity, 1));
}
.focus\:text-gray-500:focus{
  --tw-text-opacity:1;
  color:rgb(107 114 128 / var(--tw-text-opacity, 1));
}
.focus\:text-gray-700:focus{
  --tw-text-opacity:1;
  color:rgb(55 65 81 / var(--tw-text-opacity, 1));
}
.focus\:text-gray-800:focus{
  --tw-text-opacity:1;
  color:rgb(31 41 55 / var(--tw-text-opacity, 1));
}
.focus\:text-indigo-800:focus{
  --tw-text-opacity:1;
  color:rgb(55 48 163 / var(--tw-text-opacity, 1));
}
.focus\:outline-none:focus{
  outline:2px solid transparent;
  outline-offset:2px;
}
.focus\:ring-2:focus{
  --tw-ring-offset-shadow:var(--tw-ring-inset) 0 0 0 var(--tw-ring-offset-width) var(--tw-ring-offset-color);
  --tw-ring-shadow:var(--tw-ring-inset) 0 0 0 calc(2px + var(--tw-ring-offset-width)) var(--tw-ring-color);
  box-shadow:var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow, 0 0 #0000);
}
.focus\:ring-indigo-500:focus{
  --tw-ring-opacity:1;
  --tw-ring-color:rgb(99 102 241 / var(--tw-ring-opacity, 1));
}
.focus\:ring-red-500:focus{
  --tw-ring-opacity:1;
  --tw-ring-color:rgb(239 68 68 / var(--tw-ring-opacity, 1));
}
.focus\:ring-offset-2:focus{
  --tw-ring-offset-width:2px;
}
.focus-visible\:outline-none:focus-visible{
  outline:2px solid transparent;
  outline-offset:2px;
}
.focus-visible\:ring-2:focus-visible{
  --tw-ring-offset-shadow:var(--tw-ring-inset) 0 0 0 var(--tw-ring-offset-width) var(--tw-ring-offset-color);
  --tw-ring-shadow:var(--tw-ring-inset) 0 0 0 calc(2px + var(--tw-ring-offset-width)) var(--tw-ring-color);
  box-shadow:var(--tw-ring-offset-shadow), var(--tw-ring-shadow), var(--tw-shadow, 0 0 #0000);
}
.focus-visible\:ring-offset-2:focus-visible{
  --tw-ring-offset-width:2px;
}
.active\:bg-gray-900:active{
  --tw-bg-opacity:1;
  background-color:rgb(17 24 39 / var(--tw-bg-opacity, 1));
}
.active\:bg-red-700:active{
  --tw-bg-opacity:1;
  background-color:rgb(185 28 28 / var(--tw-bg-opacity, 1));
}
.disabled\:pointer-events-none:disabled{
  pointer-events:none;
}
.disabled\:cursor-not-allowed:disabled{
  cursor:not-allowed;
}
.disabled\:opacity-25:disabled{
  opacity:0.25;
}
.disabled\:opacity-40:disabled{
  opacity:0.4;
}
.disabled\:opacity-50:disabled{
  opacity:0.5;
}
.peer:disabled ~ .peer-disabled\:cursor-not-allowed{
  cursor:not-allowed;
}
.peer:disabled ~ .peer-disabled\:opacity-70{
  opacity:0.7;
}
@media (min-width: 640px){
  .sm\:-my-px{
    margin-top:-1px;
    margin-bottom:-1px;
  }
  .sm\:mx-auto{
    margin-left:auto;
    margin-right:auto;
  }
  .sm\:ms-10{
    margin-inline-start:2.5rem;
  }
  .sm\:ms-6{
    margin-inline-start:1.5rem;
  }
  .sm\:flex{
    display:flex;
  }
  .sm\:hidden{
    display:none;
  }
  .sm\:w-40{
    width:10rem;
  }
  .sm\:w-48{
    width:12rem;
  }
  .sm\:w-56{
    width:14rem;
  }
  .sm\:w-64{
    width:16rem;
  }
  .sm\:w-72{
    width:18rem;
  }
  .sm\:w-auto{
    width:auto;
  }
  .sm\:w-full{
    width:100%;
  }
  .sm\:max-w-2xl{
    max-width:42rem;
  }
  .sm\:max-w-lg{
    max-width:32rem;
  }
  .sm\:max-w-md{
    max-width:28rem;
  }
  .sm\:max-w-sm{
    max-width:24rem;
  }
  .sm\:max-w-xl{
    max-width:36rem;
  }
  .sm\:translate-y-0{
    --tw-translate-y:0px;
    transform:translate(var(--tw-translate-x), var(--tw-translate-y)) rotate(var(--tw-rotate)) skewX(var(--tw-skew-x)) skewY(var(--tw-skew-y)) scaleX(var(--tw-scale-x)) scaleY(var(--tw-scale-y));
  }
  .sm\:scale-100{
    --tw-scale-x:1;
    --tw-scale-y:1;
    transform:translate(var(--tw-translate-x), var(--tw-translate-y)) rotate(var(--tw-rotate)) skewX(var(--tw-skew-x)) skewY(var(--tw-skew-y)) scaleX(var(--tw-scale-x)) scaleY(var(--tw-scale-y));
  }
  .sm\:scale-95{
    --tw-scale-x:.95;
    --tw-scale-y:.95;
    transform:translate(var(--tw-translate-x), var(--tw-translate-y)) rotate(var(--tw-rotate)) skewX(var(--tw-skew-x)) skewY(var(--tw-skew-y)) scaleX(var(--tw-scale-x)) scaleY(var(--tw-scale-y));
  }
  .sm\:grid-cols-2{
    grid-template-columns:repeat(2, minmax(0, 1fr));
  }
  .sm\:grid-cols-3{
    grid-template-columns:repeat(3, minmax(0, 1fr));
  }
  .sm\:grid-cols-4{
    grid-template-columns:repeat(4, minmax(0, 1fr));
  }
  .sm\:flex-row{
    flex-direction:row;
  }
  .sm\:items-center{
    align-items:center;
  }
  .sm\:justify-between{
    justify-content:space-between;
  }
  .sm\:gap-3{
    gap:0.75rem;
  }
  .sm\:space-y-4 > :not([hidden]) ~ :not([hidden]){
    --tw-space-y-reverse:0;
    margin-top:calc(1rem * calc(1 - var(--tw-space-y-reverse)));
    margin-bottom:calc(1rem * var(--tw-space-y-reverse));
  }
  .sm\:p-3{
    padding:0.75rem;
  }
  .sm\:px-0{
    padding-left:0px;
    padding-right:0px;
  }
  .sm\:px-4{
    padding-left:1rem;
    padding-right:1rem;
  }
  .sm\:px-6{
    padding-left:1.5rem;
    padding-right:1.5rem;
  }
  .sm\:py-3{
    padding-top:0.75rem;
    padding-bottom:0.75rem;
  }
  .sm\:py-6{
    padding-top:1.5rem;
    padding-bottom:1.5rem;
  }
  .sm\:text-2xl{
    font-size:1.5rem;
    line-height:2rem;
  }
  .sm\:text-base{
    font-size:1rem;
    line-height:1.5rem;
  }
}
@media (min-width: 1024px){
  .lg\:col-span-2{
    grid-column:span 2 / span 2;
  }
  .lg\:grid-cols-2{
    grid-template-columns:repeat(2, minmax(0, 1fr));
  }
  .lg\:grid-cols-3{
    grid-template-columns:repeat(3, minmax(0, 1fr));
  }
  .lg\:gap-6{
    gap:1.5rem;
  }
  .lg\:space-y-6 > :not([hidden]) ~ :not([hidden]){
    --tw-space-y-reverse:0;
    margin-top:calc(1.5rem * calc(1 - var(--tw-space-y-reverse)));
    margin-bottom:calc(1.5rem * var(--tw-space-y-reverse));
  }
  .lg\:px-8{
    padding-left:2rem;
    padding-right:2rem;
  }
}
@media (min-width: 1280px){
  .xl\:grid-cols-3{
    grid-template-columns:repeat(3, minmax(0, 1fr));
  }
  .xl\:grid-cols-4{
    grid-template-columns:repeat(4, minmax(0, 1fr));
  }
  .xl\:grid-cols-5{
    grid-template-columns:repeat(5, minmax(0, 1fr));
  }
  .xl\:grid-cols-6{
    grid-template-columns:repeat(6, minmax(0, 1fr));
  }
  .xl\:grid-cols-\[1fr_260px\]{
    grid-template-columns:1fr 260px;
  }
}
.ltr\:origin-top-left:where([dir="ltr"], [dir="ltr"] *){
  transform-origin:top left;
}
.ltr\:origin-top-right:where([dir="ltr"], [dir="ltr"] *){
  transform-origin:top right;
}
.rtl\:origin-top-left:where([dir="rtl"], [dir="rtl"] *){
  transform-origin:top left;
}
.rtl\:origin-top-right:where([dir="rtl"], [dir="rtl"] *){
  transform-origin:top right;
}
</style><style type="text/css" data-vite-dev-id="/home/hatch/workspace/skaleupbd-landing/resources/js/Layouts/sidebar.css">/* EcomDrive sidebar: 268px, lavender active pill, 64px icon rail */
.sb{width:268px}
.sb .nav-item.act{background:#EDE9FE;color:#6D28D9;font-weight:700}
.sb-plan{margin:12px;border:1px solid #EDE9FE;background:linear-gradient(180deg,#FDFBFF,#F5F0FF);border-radius:12px;padding:14px}
.sb-plan .pl{font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#94A3B8}
.sb-plan .pv{font-size:20px;font-weight:800;color:#411550;margin:2px 0}
.sb-plan .ps{font-size:12.5px;color:#64748B;margin-bottom:10px}
.sb-plan a{display:inline-flex;background:#6D28D9;color:#fff;border-radius:9px;padding:8px 14px;font-size:13px;font-weight:700}
.sb-collapse{display:flex;align-items:center;gap:10px;width:calc(100% - 16px);margin:2px 8px;padding:8px 14px;border-radius:9px;font-size:13.5px;color:#64748B;text-align:left}
.sb-collapse:hover{background:#F8F7FB}
@media(min-width:1024px){
 .sb.rail{width:64px;overflow-x:hidden}
 .sb.rail .nav-sec,.sb.rail .sub-items,.sb.rail .sb-search,.sb.rail .chev,.sb.rail .badge,.sb.rail .sb-plan{display:none}
 .sb.rail .nav-item{font-size:0;justify-content:center;padding:10px 0}
 .sb.rail .sb-ws{justify-content:center;padding:16px 0 10px}
 .sb.rail .sb-ws>div:not(.sb-ava),.sb.rail .sb-ws .chev{display:none}
 .sb.rail .sb-collapse{font-size:0;justify-content:center}
}
</style></head>
<body class="font-sans antialiased"><div id="app"><div class="shell  "><aside class="sb  "><div class="sb-ws"><div class="sb-ava">S</div><div><div class="nm">Sample Fashion Shop</div><div class="rl">Workspace</div></div><span class="chev" style="margin-left: auto; color: rgb(179, 166, 204);">⌄</span></div><button type="button" class="sb-search" style="width: calc(100% - 28px); text-align: left;"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM21 21l-4.3-4.3"></path></svg> Quick Search <kbd>CTRL K</kbd></button><div><a href="/dashboard" class="nav-item act"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3h7v7H3zM14 3h7v7h-7zM14 14h7v7h-7zM3 14h7v7H3z"></path></svg>Dashboard</a></div><div><div class="nav-sec">OPERATIONS</div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 8l-9-5-9 5v8l9 5 9-5zM3 8l9 5 9-5M12 13v8"></path></svg>Orders<span class="badge">12</span><span class="chev">›</span></div><a href="/pos" class="nav-item "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2.5 3h2l2.6 12.5a2 2 0 0 0 2 1.5h8.7a2 2 0 0 0 2-1.6L21.5 7H6M9 21a1 1 0 1 0 0-2 1 1 0 0 0 0 2zM19 21a1 1 0 1 0 0-2 1 1 0 0 0 0 2z"></path></svg>POS</a><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M1 8h13v8H1zM14 11h4l3 3v2h-7zM5.5 20a1.8 1.8 0 1 0 0-3.6 1.8 1.8 0 0 0 0 3.6zM17.5 20a1.8 1.8 0 1 0 0-3.6 1.8 1.8 0 0 0 0 3.6z"></path></svg>Delivery<span class="badge">9</span><span class="chev">›</span></div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2l9 5-9 5-9-5zM3 12l9 5 9-5M3 17l9 5 9-5"></path></svg>Inventory<span class="chev">›</span></div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.5 8.5 0 0 1-8.5 8.5c-1.5 0-3-.4-4.2-1.1L3 20l1.1-5.3A8.5 8.5 0 1 1 21 11.5z"></path></svg>Messages<span class="badge">4</span><span class="chev">›</span></div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2.5 3h2l2.6 12.5a2 2 0 0 0 2 1.5h8.7a2 2 0 0 0 2-1.6L21.5 7H6M9 21a1 1 0 1 0 0-2 1 1 0 0 0 0 2zM19 21a1 1 0 1 0 0-2 1 1 0 0 0 0 2z"></path></svg>Purchase<span class="badge">2</span><span class="chev">›</span></div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path></svg>Task &amp; Follow-up<span class="chev">›</span></div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.13.96.36 1.9.7 2.8a2 2 0 0 1-.45 2.1L8.1 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.45c.9.34 1.84.57 2.8.7A2 2 0 0 1 22 16.9z"></path></svg>Call Center<span class="badge">3</span><span class="chev">›</span></div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-6l-2 3h-4l-2-3H2M5.5 5.1L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.5-6.9A2 2 0 0 0 16.7 4H7.3a2 2 0 0 0-1.8 1.1z"></path></svg>Work Inbox<span class="badge">7</span><span class="chev">›</span></div></div><div><div class="nav-sec">GROWTH</div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18M8 17V9M13 17V5M18 17v-7"></path></svg>Ads<span class="chev">›</span></div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l14-6v14L3 13v-2zM7 13v5a2 2 0 0 0 4 0v-4"></path></svg>Marketing<span class="chev">›</span></div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM23 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"></path></svg>Customers<span class="chev">›</span></div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7l1.5-4h13L20 7M4 7h16M4 7v13a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1V7M9.5 21v-6h5v6M2.5 7a2.5 2.5 0 0 0 5 0 2.5 2.5 0 0 0 5 0 2.5 2.5 0 0 0 5 0 2.5 2.5 0 0 0 4-1.5"></path></svg>Storefront<span class="chev">›</span></div></div><div><div class="nav-sec">BUSINESS CONTROL</div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 7H4a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2zM16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"></path></svg>HRM<span class="chev">›</span></div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12V7H5a2 2 0 0 1 0-4h14v4M3 5v14a2 2 0 0 0 2 2h16v-5M18 12a2 2 0 0 0 0 4h4v-4z"></path></svg>Finance<span class="chev">›</span></div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6M9 15l2-2 2 2 3-4"></path></svg>Reports<span class="chev">›</span></div><a href="/billing" class="nav-item "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12V7H5a2 2 0 0 1 0-4h14v4M3 5v14a2 2 0 0 0 2 2h16v-5M18 12a2 2 0 0 0 0 4h4v-4z"></path></svg>Points &amp; Billing</a><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6zM19.4 15a1.7 1.7 0 0 0 .34 1.87l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.7 1.7 0 0 0-1.87-.34 1.7 1.7 0 0 0-1 1.55V21a2 2 0 1 1-4 0v-.09a1.7 1.7 0 0 0-1-1.55 1.7 1.7 0 0 0-1.87.34l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.7 1.7 0 0 0 .34-1.87 1.7 1.7 0 0 0-1.55-1H3a2 2 0 1 1 0-4h.09a1.7 1.7 0 0 0 1.55-1 1.7 1.7 0 0 0-.34-1.87l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.7 1.7 0 0 0 1.87.34h0a1.7 1.7 0 0 0 1-1.55V3a2 2 0 1 1 4 0v.09a1.7 1.7 0 0 0 1 1.55h0a1.7 1.7 0 0 0 1.87-.34l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.7 1.7 0 0 0-.34 1.87v0a1.7 1.7 0 0 0 1.55 1H21a2 2 0 1 1 0 4h-.09a1.7 1.7 0 0 0-1.55 1z"></path></svg>Settings<span class="chev">›</span></div><div class="nav-item  "><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 3-3 3M12 17h.01M22 12a10 10 0 1 1-20 0 10 10 0 0 1 20 0z"></path></svg>Support<span class="chev">›</span></div></div><div style="margin-top: auto;"><div class="sb-plan"><div class="pl">Your Plan</div><div class="pv">2,450 points</div><div class="ps">Points left for orders and calls</div><a href="/billing">Top up</a></div><button type="button" class="sb-collapse" aria-label="Collapse sidebar"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="16" rx="2"></rect><path d="M9 4v16"></path></svg>Collapse</button><div style="padding: 6px 8px 10px; border-top: 1px solid var(--line);"><button type="button" class="nav-item" style="width: 100%;"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"></path></svg> Log out</button></div></div></aside><div class="main"><header class="topbar"><button type="button" class="icon-btn burger" aria-label="Menu"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 7h16M4 12h16M4 17h16"></path></svg></button><a href="/dashboard" class="tb-item tb-hide-sm" aria-label="Dashboard" title="Dashboard"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3h7v7H3zM14 3h7v7h-7zM14 14h7v7h-7zM3 14h7v7H3z"></path></svg></a><button type="button" class="tb-item"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM21 21l-4.3-4.3"></path></svg><span class="tb-hide-sm">Search</span></button><a href="/orders/create" class="tb-item tb-hide-sm"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M2.5 3h2l2.6 12.5a2 2 0 0 0 2 1.5h8.7a2 2 0 0 0 2-1.6L21.5 7H6M9 21a1 1 0 1 0 0-2 1 1 0 0 0 0 2zM19 21a1 1 0 1 0 0-2 1 1 0 0 0 0 2z"></path></svg> New Order</a><a href="/orders" class="tb-item tb-hide-sm"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zM14 2v6h6"></path></svg> Order List</a><a href="/messages/inbox" class="tb-item tb-hide-sm"><svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M22 2L11 13M22 2l-7 20-4-9-9-4z"></path></svg> Send Message</a><div class="tb-right"><a href="/billing" class="tb-item" title="Points &amp; Billing" style="background: var(--chip); border-radius: 20px; font-weight: 600; white-space: nowrap; padding: 6px 12px;">2,450 points</a><div class="lang-switch " role="group" aria-label="Language"><button type="button" class="on">EN</button><button type="button" class="">বাংলা</button></div><button class="ask-btn">✦ Ask Scalenow Bd</button><a href="/module/support" class="icon-btn" aria-label="Support"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18h6M10 22h4M12 2a7 7 0 0 0-4 12.7c.6.5 1 1.4 1 2.3h6c0-.9.4-1.8 1-2.3A7 7 0 0 0 12 2z"></path></svg></a><span style="position: relative;"><button type="button" class="icon-btn" aria-label="Notifications"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 0 1-3.4 0"></path></svg><span class="dot-badge">3</span></button></span><button type="button" class="icon-btn" aria-label="Theme"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"></path></svg></button><span style="position: relative;"><button type="button" class="tb-ava" title="Sample Owner" aria-label="My Profile" aria-haspopup="menu" aria-expanded="false">SO</button></span></div></header><main class="content"><div class="dash-pg"><div class="dash-head"><div class="ptabs" style="flex: 1 1 0%; min-width: 420px; margin-bottom: 0px;"><span class="ptab act">My Dashboard</span><span class="ptab ">Overview</span><span class="ptab ">Decision</span><span class="ptab ">Operations</span><span class="ptab ">Products</span><span class="ptab ">Marketing</span><span class="ptab ">Customers &amp; Team</span><span class="ptab ">Activity</span></div><div class="dash-tools"><div class="dhaka-box"><div class="dhaka-lbl">DHAKA TIME</div><div class="dhaka-clock">10:10:35 PM</div></div><button type="button" class="ctl-btn" title="Previous period">‹</button><span style="position: relative; display: inline-flex;"><button type="button" class="ctl-btn" aria-label="Select date or date range"><span style="margin-right: 5px; display: inline-flex; vertical-align: -3px;"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4"></path><path d="M8 2v4"></path><path d="M3 10h18"></path></svg></span>17 Dec 2026</button></span><button type="button" class="ctl-btn" title="Next period" disabled="">›</button><button type="button" class="ctl-btn"><span style="margin-right: 5px; display: inline-flex; vertical-align: -3px;"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4"></path><path d="M8 2v4"></path><path d="M3 10h18"></path></svg></span>Today</button><button type="button" class="ctl-btn">Last 7 days</button><button type="button" class="ctl-btn">Last 30 days</button><button type="button" class="ctl-btn" title="Refresh" aria-busy="false"><svg class="" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 1 1-2.64-6.36"></path><path d="M21 3v6h-6"></path></svg></button></div></div><div class="kpi-grid"><div class="card kpi"><div class="kpi-top"><span class="kpi-lbl">Total Orders</span><span class="kpi-controls"><select class="basis-sel" title="Counted on" aria-label="Counted on"><option value="approved">Approved date</option><option value="created">Web order date</option><option value="courier">Courier date</option></select><span class="today-pill"><span style="margin-right: 4px; display: inline-flex;"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4"></path><path d="M8 2v4"></path><path d="M3 10h18"></path></svg></span>Today</span></span></div><div class="val">86</div><div class="sub"><span class="up">↗ 16.2%</span> &nbsp;Previous 74</div></div><div class="card kpi"><div class="kpi-top"><span class="kpi-lbl">Revenue</span><span class="kpi-controls"><select class="basis-sel" title="Counted on" aria-label="Counted on"><option value="approved">Approved date</option><option value="created">Web order date</option><option value="courier">Courier date</option></select><span class="today-pill"><span style="margin-right: 4px; display: inline-flex;"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4"></path><path d="M8 2v4"></path><path d="M3 10h18"></path></svg></span>Today</span></span></div><div class="val">৳48,250</div><div class="sub"><span class="up">↗ 15.2%</span> &nbsp;Previous ৳41,900</div><div class="sub" style="margin-top: 2px;">Delivered orders only</div></div><div class="card kpi"><div class="kpi-top"><span class="kpi-lbl">Profit</span><span class="kpi-controls"><select class="basis-sel" title="Counted on" aria-label="Counted on"><option value="approved">Approved date</option><option value="created">Web order date</option><option value="courier">Courier date</option></select><span class="today-pill"><span style="margin-right: 4px; display: inline-flex;"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4"></path><path d="M8 2v4"></path><path d="M3 10h18"></path></svg></span>Today</span></span></div><div class="val">৳13,840</div><div class="sub"><span class="down">↘ 8.9%</span> &nbsp;Previous ৳15,200</div></div><div class="card kpi"><div class="kpi-top"><span class="kpi-lbl">Pending Web Orders</span><span class="kpi-controls"><span class="today-pill"><span style="margin-right: 4px; display: inline-flex;"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4"></path><path d="M8 2v4"></path><path d="M3 10h18"></path></svg></span>Today</span></span></div><div class="val">12</div><div class="sub">&nbsp;</div></div><div class="card kpi"><div class="kpi-top"><span class="kpi-lbl">Total Revenue</span><span class="kpi-controls"><span class="today-pill"><span style="margin-right: 4px; display: inline-flex;"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4"></path><path d="M8 2v4"></path><path d="M3 10h18"></path></svg></span>All time</span></span></div><div class="val">৳2,846,750</div><div class="sub">Delivered orders only</div></div></div><div class="card" style="margin-top: 16px; padding: 14px 18px;"><div style="display: flex; align-items: baseline; gap: 10px; flex-wrap: wrap;"><h3 style="margin: 0px;">Before Scalenow Bd</h3><span class="sm mut">Your store history from before connecting. The numbers above count only after connecting.</span></div><div style="display: flex; gap: 28px; flex-wrap: wrap; margin-top: 12px;"><div><div class="sm mut">Total Orders</div><div class="b" style="font-size: 18px;">3,240</div></div><div><div class="sm mut">Order Value</div><div class="b" style="font-size: 18px;">৳4,125,800</div></div><div><div class="sm mut">Delivered</div><div class="b" style="font-size: 18px;">2,610</div></div><div><div class="sm mut">Revenue</div><div class="b" style="font-size: 18px;">৳3,382,400</div></div><div><div class="sm mut">Returned</div><div class="b" style="font-size: 18px;">286</div></div><div><div class="sm mut">Cancelled</div><div class="b" style="font-size: 18px;">344</div></div></div></div><div class="dash-2col"><div class="card"><div style="display: flex; align-items: center;"><h3>Web Order Report</h3><span style="margin-left: auto;"><span class="today-pill"><span style="margin-right: 4px; display: inline-flex;"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4"></path><path d="M8 2v4"></path><path d="M3 10h18"></path></svg></span>Today</span></span></div><div style="background: var(--track-bg); border: 1px solid var(--track-line); border-radius: 10px; padding: 2px 12px; margin: 12px 0px 14px;"><div class="ptabs" style="border-bottom-width: medium; border-bottom-style: none; border-bottom-color: currentcolor; margin: 0px;"><span class="ptab act">Web Orders</span><span class="ptab ">Incomplete Orders</span></div></div><div style="display: flex; align-items: flex-end; gap: 6px; height: 110px; border-bottom: 1px solid var(--line);"><div style="flex: 1 1 0%; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; gap: 4px; height: 100%;"><span style="font-size: 11px; font-weight: 700;">31</span><div title="Dec 17" style="width: 70%; background: rgb(37, 99, 235); height: 84px; border-radius: 3px 3px 0px 0px;"></div></div></div><div style="display: flex; font-size: 9.5px; color: var(--mut2); margin-top: 5px;"><span style="flex: 1 1 0%; text-align: center;">Dec 17</span></div></div><div class="card"><div style="display: flex; align-items: center; flex-wrap: wrap; gap: 8px;"><h3>Orders by Source</h3><span style="margin-left: auto; display: flex; gap: 6px;"><span class="today-pill">Approved date</span><span class="today-pill"><span style="margin-right: 4px; display: inline-flex;"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4"></path><path d="M8 2v4"></path><path d="M3 10h18"></path></svg></span>Today</span></span></div><div style="display: flex; align-items: center; margin: 12px 0px; flex-wrap: wrap;"><span class="seg-light" style="gap: 2px; align-items: center;"><span style="font-size: 11px; letter-spacing: 0.08em; color: var(--mut2); font-weight: 700; padding: 0px 6px 0px 8px;">VIEW</span><span class="seg-light" style="background: none; padding: 0px;"><button type="button" class="on">Source</button><button type="button" class="">Channel</button></span><span style="width: 1px; align-self: stretch; background: rgb(226, 232, 240); margin: 3px;"></span><span class="seg-light" style="background: none; padding: 0px;"><button type="button" class="on">Chart</button><button type="button" class="">Table</button></span></span></div><div style="display: flex; align-items: flex-start; gap: 24px;"><div><svg width="170" height="170" style="transform: rotate(-90deg);"><circle cx="85" cy="85" r="72" fill="none" stroke-width="26" style="stroke: var(--donut-track, #efe9f8);"></circle><circle cx="85" cy="85" r="72" fill="none" stroke="#4f46e5" stroke-width="26" stroke-dasharray="199.8929651214343 452.3893421169302" stroke-dashoffset="0"></circle><circle cx="85" cy="85" r="72" fill="none" stroke="#2563eb" stroke-width="26" stroke-dasharray="163.0705768095911 452.3893421169302" stroke-dashoffset="-199.8929651214343"></circle><circle cx="85" cy="85" r="72" fill="none" stroke="#16A34A" stroke-width="26" stroke-dasharray="52.60341187406165 452.3893421169302" stroke-dashoffset="-362.9635419310254"></circle><circle cx="85" cy="85" r="72" fill="none" stroke="#D97706" stroke-width="26" stroke-dasharray="36.822388311843156 452.3893421169302" stroke-dashoffset="-415.56695380508705"></circle></svg><div style="text-align: center; margin-top: 12px;"><b style="font-size: 13.5px;">Total Orders: 86</b><br><span style="font-size: 12.5px; color: var(--mut);">Total Value: ৳106,150</span></div></div><div style="font-size: 13.5px;"><div style="margin-bottom: 8px;"><span style="display: inline-block; width: 10px; height: 10px; border-radius: 50%; background: rgb(79, 70, 229); margin-right: 7px;"></span>Facebook (38)<br><span style="color: var(--mut); margin-left: 17px;">৳46,500</span></div><div style="margin-bottom: 8px;"><span style="display: inline-block; width: 10px; height: 10px; border-radius: 50%; background: rgb(37, 99, 235); margin-right: 7px;"></span>Website (31)<br><span style="color: var(--mut); margin-left: 17px;">৳38,950</span></div><div style="margin-bottom: 8px;"><span style="display: inline-block; width: 10px; height: 10px; border-radius: 50%; background: rgb(22, 163, 74); margin-right: 7px;"></span>WhatsApp (10)<br><span style="color: var(--mut); margin-left: 17px;">৳12,300</span></div><div style="margin-bottom: 8px;"><span style="display: inline-block; width: 10px; height: 10px; border-radius: 50%; background: rgb(217, 119, 6); margin-right: 7px;"></span>Direct (7)<br><span style="color: var(--mut); margin-left: 17px;">৳8,400</span></div></div></div></div></div><div class="card" style="margin-bottom: 18px;"><div style="display: flex; align-items: flex-start; flex-wrap: wrap; gap: 8px;"><div><h3>Order Counts</h3><div class="card-sub" style="margin: 2px 0px 0px;">Orders created vs sent to courier in the selected range</div></div><span style="margin-left: auto; display: flex; gap: 8px; align-items: flex-start; flex-wrap: wrap; justify-content: flex-end;"><select class="ctl-btn"><option value="30">Last 30 days</option><option value="7">Last 7 days</option><option value="1">Today</option></select><span class="legend-big on"><span class="lb-lbl">Created</span><span class="lb-num" style="color: rgb(37, 99, 235);">2164</span></span><span class="legend-big"><span class="lb-lbl">Sent to Courier</span><span class="lb-num" style="color: rgb(22, 163, 74);">1491</span></span></span></div><div style="height: 14px;"></div><div style="display: flex; align-items: flex-end; gap: 3px; height: 110px; border-bottom: 1px solid var(--line);"><div title="Nov 18 - Created 54 · Sent to Courier 33" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 58.6957%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 35.8696%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Nov 19 - Created 61 · Sent to Courier 43" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 66.3043%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 46.7391%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Nov 20 - Created 58 · Sent to Courier 38" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 63.0435%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 41.3043%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Nov 21 - Created 66 · Sent to Courier 49" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 71.7391%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 53.2609%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Nov 22 - Created 49 · Sent to Courier 29" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 53.2609%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 31.5217%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Nov 23 - Created 72 · Sent to Courier 52" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 78.2609%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 56.5217%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Nov 24 - Created 78 · Sent to Courier 61" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 84.7826%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 66.3043%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Nov 25 - Created 64 · Sent to Courier 40" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 69.5652%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 43.4783%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Nov 26 - Created 59 · Sent to Courier 41" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 64.1304%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 44.5652%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Nov 27 - Created 70 · Sent to Courier 46" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 76.087%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 50%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Nov 28 - Created 83 · Sent to Courier 61" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 90.2174%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 66.3043%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Nov 29 - Created 76 · Sent to Courier 46" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 82.6087%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 50%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Nov 30 - Created 68 · Sent to Courier 49" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 73.913%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 53.2609%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 1 - Created 62 · Sent to Courier 48" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 67.3913%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 52.1739%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 2 - Created 57 · Sent to Courier 35" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 61.9565%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 38.0435%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 3 - Created 74 · Sent to Courier 52" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 80.4348%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 56.5217%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 4 - Created 81 · Sent to Courier 53" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 88.0435%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 57.6087%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 5 - Created 88 · Sent to Courier 65" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 95.6522%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 70.6522%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 6 - Created 71 · Sent to Courier 43" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 77.1739%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 46.7391%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 7 - Created 66 · Sent to Courier 48" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 71.7391%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 52.1739%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 8 - Created 79 · Sent to Courier 62" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 85.8696%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 67.3913%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 9 - Created 92 · Sent to Courier 57" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 100%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 61.9565%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 10 - Created 84 · Sent to Courier 59" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 91.3043%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 64.1304%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 11 - Created 73 · Sent to Courier 48" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 79.3478%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 52.1739%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 12 - Created 67 · Sent to Courier 50" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 72.8261%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 54.3478%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 13 - Created 77 · Sent to Courier 46" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 83.6957%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 50%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 14 - Created 85 · Sent to Courier 61" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 92.3913%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 66.3043%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 15 - Created 90 · Sent to Courier 70" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 97.8261%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 76.087%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 16 - Created 74 · Sent to Courier 46" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 80.4348%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 50%; border-radius: 3px 3px 0px 0px;"></div></div><div title="Dec 17 - Created 86 · Sent to Courier 60" style="flex: 1 1 0%; display: flex; align-items: flex-end; gap: 1px; height: 100%;"><div style="flex: 1 1 0%; background: rgb(37, 99, 235); height: 93.4783%; border-radius: 3px 3px 0px 0px;"></div><div style="flex: 1 1 0%; background: rgb(22, 163, 74); height: 65.2174%; border-radius: 3px 3px 0px 0px;"></div></div></div><div style="display: flex; justify-content: space-between; font-size: 9.5px; color: var(--mut2); margin-top: 5px;"><span style="flex: 1 1 0%; text-align: center;">Nov 18</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Nov 20</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Nov 22</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Nov 24</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Nov 26</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Nov 28</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Nov 30</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Dec 2</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Dec 4</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Dec 6</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Dec 8</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Dec 10</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Dec 12</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Dec 14</span><span style="flex: 1 1 0%; text-align: center;"></span><span style="flex: 1 1 0%; text-align: center;">Dec 16</span><span style="flex: 1 1 0%; text-align: center;"></span></div></div><div class="card" style="margin-bottom: 18px;"><div style="display: flex; align-items: center;"><h3>Earning Reports</h3><span style="margin-left: auto; display: flex; gap: 6px;"><span class="today-pill">Year</span></span></div><div class="dashed-empty" style="margin-top: 12px;">This report is loaded only when you ask for it. Press the button to load this year's earnings.<br><br><button type="button" class="ctl-btn" style="background: var(--acc); color: rgb(255, 255, 255); border-color: var(--acc); padding: 9px 16px;">Load Earning Reports</button></div></div><div class="dash-2col"><div class="card"><div style="display: flex; align-items: center; flex-wrap: wrap; gap: 8px;"><h3>Hourly Combined</h3></div><div class="card-sub" style="margin: 2px 0px 10px;">2026-12-17 – 2026-12-17 · Today so far (22:00)</div><div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;"><select class="ctl-btn"><option value="combined">Combined</option><option value="web">Web Orders</option><option value="inc">Incomplete Orders</option></select><span class="seg"><button type="button" class="on">Today</button><button type="button" class="">Yesterday</button></span></div><div style="display: flex; gap: 6px; margin-top: 12px;"><div style="display: flex; flex-direction: column; justify-content: space-between; font-size: 9.5px; color: var(--mut2); height: 86px; padding: 1px 0px;"><span>8</span><span>6</span><span>4</span><span>2</span><span>0</span></div><div style="flex: 1 1 0%; min-width: 0px;"><svg viewBox="0 0 300 86" preserveAspectRatio="none" style="width: 100%; height: 86px; display: block;"><line x1="0" y1="10" x2="300" y2="10" stroke="#eef2f7"></line><line x1="0" y1="29" x2="300" y2="29" stroke="#eef2f7"></line><line x1="0" y1="48" x2="300" y2="48" stroke="#eef2f7"></line><line x1="0" y1="67" x2="300" y2="67" stroke="#eef2f7"></line><line x1="0" y1="84" x2="300" y2="84" stroke="#e5e7eb"></line><polyline points="0.0,74.8 13.0,84.0 26.1,84.0 39.1,84.0 52.2,84.0 65.2,74.8 78.3,65.5 91.3,56.3 104.3,37.8 117.4,19.3 130.4,10.0 143.5,19.3 156.5,28.5 169.6,37.8 182.6,28.5 195.7,19.3 208.7,28.5 221.7,37.8 234.8,19.3 247.8,10.0 260.9,28.5 273.9,47.0 287.0,65.5 300.0,84.0" fill="none" stroke="#16a34a" stroke-width="2"></polyline></svg></div></div><div class="hour-labels" style="display: flex; justify-content: space-between; font-size: 8.5px; color: var(--mut2); margin-left: 16px; overflow: hidden;"><span style="white-space: nowrap;">12 AM</span><span style="white-space: nowrap;">3 AM</span><span style="white-space: nowrap;">6 AM</span><span style="white-space: nowrap;">9 AM</span><span style="white-space: nowrap;">12 PM</span><span style="white-space: nowrap;">3 PM</span><span style="white-space: nowrap;">6 PM</span><span style="white-space: nowrap;">9 PM</span></div></div><div class="card"><div style="display: flex; align-items: center; gap: 8px;"><h3>Top Selling Products</h3><span class="pill grey">Top 5</span><span style="margin-left: auto; display: flex; gap: 6px;"><span class="today-pill">Approved date</span><span class="today-pill"><span style="margin-right: 4px; display: inline-flex;"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"></rect><path d="M16 2v4"></path><path d="M8 2v4"></path><path d="M3 10h18"></path></svg></span>Today</span></span></div><div style="margin-top: 14px;"><div style="border: 1px solid rgb(229, 231, 235); border-radius: 12px; padding: 14px 16px; margin-bottom: 12px;"><div style="display: flex; align-items: center; gap: 12px;"><span style="width: 26px; height: 26px; border-radius: 50%; background: rgb(241, 245, 249); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 12.5px;">1</span><span style="width: 44px; height: 44px; border-radius: 8px; background: rgb(244, 237, 247); display: flex; align-items: center; justify-content: center;"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#7C3AED" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path><path d="M3.3 7 12 12l8.7-5"></path><path d="M12 22V12"></path></svg></span><span><b>Premium Cotton Panjabi</b><br><span style="font-size: 12px; color: var(--mut);">SKU SMP-PNJ-101 - Return 2.9%</span></span><span class="pill" style="margin-left: auto; background: rgb(219, 234, 254); color: rgb(29, 78, 216);">34</span></div><div style="height: 6px; background: rgb(219, 234, 254); border-radius: 99px; margin-top: 10px;"><div style="width: 100%; height: 100%; background: rgb(37, 99, 235); border-radius: 99px;"></div></div></div><div style="border: 1px solid rgb(229, 231, 235); border-radius: 12px; padding: 14px 16px; margin-bottom: 12px;"><div style="display: flex; align-items: center; gap: 12px;"><span style="width: 26px; height: 26px; border-radius: 50%; background: rgb(241, 245, 249); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 12.5px;">2</span><span style="width: 44px; height: 44px; border-radius: 8px; background: rgb(244, 237, 247); display: flex; align-items: center; justify-content: center;"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#7C3AED" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path><path d="M3.3 7 12 12l8.7-5"></path><path d="M12 22V12"></path></svg></span><span><b>Linen Casual Shirt</b><br><span style="font-size: 12px; color: var(--mut);">SKU SMP-SHT-204 - Return 3.7%</span></span><span class="pill" style="margin-left: auto; background: rgb(219, 234, 254); color: rgb(29, 78, 216);">27</span></div><div style="height: 6px; background: rgb(219, 234, 254); border-radius: 99px; margin-top: 10px;"><div style="width: 79%; height: 100%; background: rgb(37, 99, 235); border-radius: 99px;"></div></div></div><div style="border: 1px solid rgb(229, 231, 235); border-radius: 12px; padding: 14px 16px; margin-bottom: 12px;"><div style="display: flex; align-items: center; gap: 12px;"><span style="width: 26px; height: 26px; border-radius: 50%; background: rgb(241, 245, 249); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 12.5px;">3</span><span style="width: 44px; height: 44px; border-radius: 8px; background: rgb(244, 237, 247); display: flex; align-items: center; justify-content: center;"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#7C3AED" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path><path d="M3.3 7 12 12l8.7-5"></path><path d="M12 22V12"></path></svg></span><span><b>Slim Fit Denim Pant</b><br><span style="font-size: 12px; color: var(--mut);">SKU SMP-DNM-310 - Return 4.8%</span></span><span class="pill" style="margin-left: auto; background: rgb(219, 234, 254); color: rgb(29, 78, 216);">21</span></div><div style="height: 6px; background: rgb(219, 234, 254); border-radius: 99px; margin-top: 10px;"><div style="width: 62%; height: 100%; background: rgb(37, 99, 235); border-radius: 99px;"></div></div></div><div style="border: 1px solid rgb(229, 231, 235); border-radius: 12px; padding: 14px 16px; margin-bottom: 12px;"><div style="display: flex; align-items: center; gap: 12px;"><span style="width: 26px; height: 26px; border-radius: 50%; background: rgb(241, 245, 249); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 12.5px;">4</span><span style="width: 44px; height: 44px; border-radius: 8px; background: rgb(244, 237, 247); display: flex; align-items: center; justify-content: center;"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#7C3AED" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path><path d="M3.3 7 12 12l8.7-5"></path><path d="M12 22V12"></path></svg></span><span><b>Cotton Three Piece Set</b><br><span style="font-size: 12px; color: var(--mut);">SKU SMP-TPS-415 - Return 5.6%</span></span><span class="pill" style="margin-left: auto; background: rgb(219, 234, 254); color: rgb(29, 78, 216);">18</span></div><div style="height: 6px; background: rgb(219, 234, 254); border-radius: 99px; margin-top: 10px;"><div style="width: 53%; height: 100%; background: rgb(37, 99, 235); border-radius: 99px;"></div></div></div><div style="border: 1px solid rgb(229, 231, 235); border-radius: 12px; padding: 14px 16px; margin-bottom: 12px;"><div style="display: flex; align-items: center; gap: 12px;"><span style="width: 26px; height: 26px; border-radius: 50%; background: rgb(241, 245, 249); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 12.5px;">5</span><span style="width: 44px; height: 44px; border-radius: 8px; background: rgb(244, 237, 247); display: flex; align-items: center; justify-content: center;"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#7C3AED" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path><path d="M3.3 7 12 12l8.7-5"></path><path d="M12 22V12"></path></svg></span><span><b>Winter Hoodie</b><br><span style="font-size: 12px; color: var(--mut);">SKU SMP-HOD-522 - Return 0.0%</span></span><span class="pill" style="margin-left: auto; background: rgb(219, 234, 254); color: rgb(29, 78, 216);">12</span></div><div style="height: 6px; background: rgb(219, 234, 254); border-radius: 99px; margin-top: 10px;"><div style="width: 35%; height: 100%; background: rgb(37, 99, 235); border-radius: 99px;"></div></div></div></div></div></div></div></main></div></div></div>

</body></html>
````
