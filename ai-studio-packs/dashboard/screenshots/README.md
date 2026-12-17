# Screenshots — Shell + Dashboard (current, real code, sample data)

29 real PNG renders of the current Scalenow Bd shell + Dashboard. Full filename-by-filename map with the images embedded: `SCREENSHOT-MAP.md` in this folder.

## How these were made (method)

- **Real code, not a redraw.** A local Vite harness imported the app's own files unchanged from commit `8cd2113`: `resources/js/Pages/Dashboard.jsx`, `resources/js/Layouts/AppLayout.jsx` (+ `sidebar.css`), `resources/js/Components/ConfirmHost.jsx`, `LanguageSwitcher.jsx`, `PushControl.jsx`, `resources/js/lib/i18n.js`, `resources/css/app.css` (which pulls `skaleup.css` + Tailwind with the app's own `tailwind.config.js`). No app file was edited, nothing was deployed, no live site was opened and nobody logged in anywhere.
- **Only three things were stubbed**, because there is no Laravel server in a harness: (1) `@inertiajs/react` — `usePage` returns the sample props, `Link` renders a plain link/button, `router.*` are no-ops, so navigation does not happen; (2) `fetch` — `/sidebar-counts` and `/dashboard/earnings` return the sample JSON in `../sample-data.json`, everything else 404; (3) `PhoneHost` — the real component renders only a hidden `<audio>` until a PBX seat is ready (`if (!st.ready) ...`), and the sample shop has no live seat, so the stub renders nothing, same as the real code would here. Call Center is out of this pack anyway.
- **Data is fully fabricated** (`../sample-data.json`): "Sample Fashion Shop", "Sample Owner", `owner@example.com`, Sample Customer 1-6, invoices `SAMPLE-10xx`, invented money/counts. No real seller, customer, phone, address, credential or token anywhere (grepped). Shapes, field names and label strings were copied from `DashboardController`, `DashboardStatsService`, `HandleInertiaRequests` and `RouteRegistry::MENU` — shop-owner context, Call Center setup complete, Storefront = Overview/My Pages/Store Settings, Settings children incl. Staff & Roles. Anchor day 2026-12-17 (Dhaka); the header clock in the images is the real capture-time clock.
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

## Files

| File | Screen / state | Viewport | Capture | Image px |
|---|---|---|---|---|
| `01-my-dashboard-desktop-fullpage.png` | Shell + My Dashboard (default landing view, Today, normal sample shop, incl. conditional "Before Scalenow Bd" history card) | 1440x1000 | full page | 1440x2246 |
| `02-my-dashboard-mobile-fullpage.png` | Shell + My Dashboard, mobile, Today, normal sample shop | 390x844 | full page | 390x3865 |
| `03-sidebar-desktop-expanded.png` | Desktop sidebar with Orders and Settings sub-menus opened, badges, plan/points card, collapse + log out (tall viewport so the whole fixed sidebar fits) | 1440x1950 | viewport | 1440x1950 |
| `04-sidebar-desktop-collapsed-rail.png` | Desktop sidebar collapsed to the 64px icon rail (Collapse button) | 1440x1000 | viewport | 1440x1000 |
| `05-sidebar-mobile-open.png` | Mobile sidebar drawer open over the dashboard (hamburger) | 390x844 | viewport | 390x844 |
| `06-header-notifications-desktop.png` | Header notifications panel open (unread + read items, Mark all read, call-alerts row as this browser reports it) | 1440x1000 | viewport | 1440x1000 |
| `07-header-user-menu-desktop.png` | Header avatar user menu open (name, email, My Profile, Points & Billing, Log out) | 1440x1000 | viewport | 1440x1000 |
| `08-quick-search-modal-desktop.png` | Quick Search modal (Ctrl K / sidebar search / header Search), page index from the nav | 1440x1000 | viewport | 1440x1000 |
| `09-ask-scalenow-drawer-desktop.png` | "Ask Scalenow Bd" help drawer open with a common question answered | 1440x1000 | viewport | 1440x1000 |
| `10-date-range-picker-open-desktop.png` | Dashboard date / date-range calendar popover open (one picker: click a day, then another; same day twice = single date) | 1440x1000 | viewport | 1440x1000 |
| `11-my-dashboard-last-7-days-desktop.png` | My Dashboard with Last 7 days range selected (range labels, 7-day Web Order Report bars, previous-period deltas) | 1440x1000 | full page | 1440x2228 |
| `12-my-dashboard-controls-alt-state-desktop.png` | My Dashboard alternate control states together: Incomplete Orders tab, Orders by Source = Channel + Table, Earning Reports LOADED (year table from /dashboard/earnings sample) | 1440x1000 | full page | 1440x2283 |
| `13-header-notifications-mobile.png` | Header notifications panel, mobile | 390x844 | viewport | 390x844 |
| `14-view-overview-desktop.png` | Dashboard tab: Overview (Today, normal sample shop) | 1440x1000 | full page | 1440x1000 |
| `15-view-decision-desktop.png` | Dashboard tab: Decision (Today, normal sample shop) | 1440x1000 | full page | 1440x1000 |
| `16-view-operations-desktop.png` | Dashboard tab: Operations (Today, normal sample shop) | 1440x1000 | full page | 1440x1000 |
| `17-view-products-desktop.png` | Dashboard tab: Products (Today, normal sample shop) | 1440x1000 | full page | 1440x1000 |
| `18-view-marketing-desktop.png` | Dashboard tab: Marketing (Today, normal sample shop) | 1440x1000 | full page | 1440x1000 |
| `19-view-customers-team-desktop.png` | Dashboard tab: Customers & Team (Today, normal sample shop) | 1440x1000 | full page | 1440x1000 |
| `20-view-activity-desktop.png` | Dashboard tab: Activity (Today, normal sample shop) | 1440x1000 | full page | 1440x1000 |
| `21-view-overview-mobile.png` | Dashboard tab: Overview, mobile | 390x844 | full page | 390x2221 |
| `22-view-operations-mobile.png` | Dashboard tab: Operations, mobile | 390x844 | full page | 390x1397 |
| `23-empty-shop-desktop-fullpage.png` | Empty / brand-new shop: My Dashboard with zero data, no history card, all real empty branches (dashed empty, No orders in this period, No products sold) | 1440x1000 | full page | 1440x1770 |
| `24-empty-activity-desktop.png` | Empty shop: Activity tab (No activity yet) | 1440x1000 | full page | 1440x1000 |
| `25-empty-shop-mobile-fullpage.png` | Empty / brand-new shop, mobile | 390x844 | full page | 390x2985 |
| `26-zero-balance-view-only-desktop.png` | Zero balance / view-only: red AppLayout top strip "Points finished - your shop is view-only" + 0 points in header and plan card (dashboard itself still renders; blocking of writes is server-side) | 1440x1000 | full page | 1440x2287 |
| `27-low-points-desktop.png` | Low points: amber AppLayout strip plus the Dashboard "Points are running low" banner with Top up link | 1440x1000 | viewport | 1440x1000 |
| `28-my-dashboard-dark-theme-desktop.png` | Dark theme (header theme toggle, data-theme=dark), My Dashboard | 1440x1000 | full page | 1440x2203 |
| `29-my-dashboard-bangla-desktop.png` | Bangla locale (real lang/bn.json translations), My Dashboard | 1440x1000 | full page | 1440x2204 |
