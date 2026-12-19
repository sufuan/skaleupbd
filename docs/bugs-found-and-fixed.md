# Bugs found and fixed

Started 2026-12-19 with the UI redesign merge (branch `ui-redesign`, main
de5fa58 + redesign 4b88819, resources/js and resources/css verbatim).
Design problems live in `docs/design-problems-list.md` and are list only.

## Pending - backend round after the merge build (NOT fixed in the merge step)

Owner-reported; a separate backend round fixes these after the merge. No
backend code was touched in the merge (0 PHP files changed).

1. Billing returns 403 for the owner.
2. User & Role page is blank.
3. Permission leak: a seller can see platform package pricing controls.
   Seller must never see or reach platform pricing controls; check both the
   page props/UI and the backend authorization on the save routes.
4. `/support` returns 404.
5. `/call-center/agents` returns 404.
6. Auto Pick count is wrong.
7. Duplicate Pathao (courier appears twice).

Each fix in the backend round gets: root cause, files changed, regression
test, and live re-check result recorded here before it moves to Fixed.

## Pending - found during the merge, not fixed in the merge step

8. Missing courier logo files: `/images/courier/{pathao,steadfast,redx,carrybee}.webp`
   are referenced by `Pages/Orders/Show.jsx` (plain img, no fallback, broken
   image icons on order details) and `Pages/Delivery/deliveryHelpers.js`;
   `/images/scalenow-logo.png` referenced by platform settings. None of these
   files exist in main or in the redesign repo. Supply real files or add a
   fallback - owner/AI Studio decision, design-adjacent.
9. `CallCenterShell.jsx` mockCall path: client-side session timer posts
   `elapsed_sec` on hangup. Prove on a real call that minutes are charged
   from the server/SIP truth, only after answer, never from a mock counter.
   Detail in the design problems list.
10. Storefront Builder, Branding, Domains, Subdomain were never browser-seen;
    Editor.jsx lost 861 lines vs main. Functional CRUD pass needed on live
    before calling Storefront done.

## Fixed

Nothing yet in this round. The merge itself needed no code fix:

- `npm ci` (main's package.json and lockfile) and `npm run build` passed
  first run, 0 errors, 0 warnings, 2674 modules. No import, case-sensitivity
  or landing-import fix was needed: `app.jsx` was already identical in both
  repos, and `Pages/Landing.jsx` imports `../Landing/landing.css` itself, so
  the redesign `app.css` (which only adds the design-system import) breaks
  nothing. Zero non-design fixes, zero design edits.
- Landing (26 files), Pricing, Privacy Policy, `public/dev-autofill.js`,
  `package.json` and `resources/js/lib/phone.js` preserved byte-identical
  from main. That is merge care, not a bug fix, and it is not live-verified.

Local build verification only. Nothing here is live-verified until it is
pushed on the owner's order, pulled on the server, and re-checked on the
live site.

## Backend fix round 2026-12-19 (supersedes the pending list above where noted)

Design untouched: zero files under `resources/js` or `resources/css` edited.
Backend/PHP/docs only, not pushed, not deployed. Verification available in
this workspace: PHP syntax check on every edited file (clean) and a written
regression suite `tests/Feature/RedesignBackendFixRoundTest.php` - NOT run
here (no `vendor/` in this checkout), so nothing below is test-proven or
live-proven until the suite runs and the simulation site is checked.

### Fixed in code

- **B1 Single courier send.** `POST /delivery/{order}/send`
  (`delivery.sendOne`, registry shop/delivery/edit) delegates to the same
  BookingService path as `POST /delivery/send`; `tracking_id` = manual CN,
  display-only `method_label`/`invoice` ignored, own-shop 404 via
  ShopContext, courier method already scoped to the order's shop inside
  BookingService (seller's own credentials only).
- **B11 Billing 403.** All actions resolve `ShopContext::id()`: view-as shows
  and works on that shop's wallet, admin outside a shop redirects to
  `/admin/claims`, claim create/pay/submit inside view-as audit-logged in
  `platform_view_logs` with the real admin. Points still move only on claim
  approval; zero-balance gate untouched.
- **B10 User & Role blank.** ShopContext scope for page data and every write;
  owner = `isShopOwner()` OR legacy role `admin` (an `is_owner` owner whose
  role string is not `admin` got the blank page); platform admin in view-as
  has full power. Hard rules kept and widened to both owner spellings: last
  active owner cannot be deactivated, owner access not editable here,
  owner-only ticks never delegable, deactivation/password reset kills
  sessions, `role_change_logs` keeps the real actor.
- **B8/B9 Aliases.** `GET /support` -> `/module/support`, `/account` ->
  `/profile`, `/inventory` -> `/inventory/dashboard` (shop/inventory/view),
  `/call-center/agents` -> `/call-center/setup` inside the Call Center gate.
  All registered in RouteRegistry.
- **B5 Order filters.** `tried_1/tried_2/tried_3p` and `tried1/2/3` both work;
  Processed By accepts staff id or exact name resolved inside the shop
  (unknown name = no rows, never all); `/orders/export?ids=` exports exactly
  those own-shop orders, cap 5000, filters do not widen it; `/orders/next`
  honours `?from=<status>` (whitelisted, else Pending), excluding POS and
  archived.
- **B13 Auto Pick (queue only).** One shared queue query for counts and
  next: own shop, Pending/Incomplete, non-POS, unarchived, non-history;
  unknown queue status 404; `myToday` by `actor_id` (name only for legacy
  rows with no id). **Claim lock NOT done:** `orders` has no
  `picked_by`/`picked_at` column - that migration plus expiry rules is its
  own round; two staff can still open the same order.
- **B12 Hardening (no admin power reduced).** Verified in code: seller
  Settings props carry `platformDynamic`, `packagesData` and
  `platformPaymentGateway` as null; platform settings POSTs are platform
  context in the registry. Regression test asserts seller nulls + 403s AND
  that an admin in view-as still receives `platformDynamic`. No access
  change was made.
- **B15 Scoring rules storage.** `scoring_rules` prop on the report and
  `POST /call-center/report/scoring-rules` (owner-only, gate + registry,
  shop settings JSON `callcenter.{biz}.scoring_rules`, validated, no score
  computed or invented). Honest limit: the redesign Save button only toasts
  and never posts, so this is ready, not yet usable - design list item.
- **B16 Props.** Orders/PosIndex now receives `products` (same catalogue
  shape as POS, extracted to `PosController::catalogueFor`) and
  `paymentMethods`, so exchange/due have real data. Login/Register receive
  `maintenance` / `registrationOpen` from platform branding settings,
  Register also real `paymentInstructions`.

Files: Delivery, Billing, StaffRoles, Order, OrderTools, Pos, CallCenter,
Auth/AuthenticatedSession, Auth/RegisteredUser controllers,
CallCenterSetupGate, ShopContext (comment), RouteRegistry, routes/web.php,
the new test, these docs.

### Still pending - deliberately not attempted

- **B3/B6/B7 Storefront prototype schema** - owner decision (builder is a
  312 KB iframe prototype; no schema invented behind it).
- **B2 Call-modal order edit (405, wrong fields)** - medium; needs the real
  editable field list and money/stock rules agreed, not guessed tonight.
- **B4 Order status transitions** beyond the safe domain (UI shows 10, domain
  allows 5 working moves) - owner decision; server rules unchanged.
- **B13 claim lock** (above), **B14 duplicate Pathao cleanup / unique index
  on live data** (no data cleanup, no index, and no upsert guard added this
  round - courier create paths need their own audit before a guard),
  **B17 platform settings enforcement** beyond what already enforces
  (maintenance/registration).
- Missing courier/logo image files, mockCall timer proof on a real call,
  and the never-browser-seen Storefront pages stay open as listed above.
- Nothing here is live: suite run + simulation CRUD/screenshots + owner OK
  come first, then push, server pull, live re-check.
