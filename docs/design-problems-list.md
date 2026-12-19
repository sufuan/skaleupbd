# Design problems list - LIST ONLY, do not fix here

Owner rule (2026-12-19): design problems, skipped pages and old-design pages are
recorded here only. Nobody fixes design in this merge. The owner will take this
list to AI Studio himself. The redesign was merged exactly as delivered
(sufuan/skaleupbd-redesign-ui_ai_studio commit 4b88819, resources/js and
resources/css verbatim, 220/220 files byte-identical), so everything below is
as AI Studio shipped it.

## Never seen in a browser (unverified design)

- Storefront Builder - `resources/js/Pages/Storefront/Builder.jsx`
- Storefront Branding - `resources/js/Pages/Storefront/Branding.jsx`
- Storefront Domains - `resources/js/Pages/Storefront/Domains.jsx`
- Storefront Subdomain - `resources/js/Pages/Storefront/Subdomain.jsx`

These four were never browser-seen during the redesign rounds. They build, but
nobody has seen them rendered. First live check must screenshot all four,
desktop and mobile.

- Storefront Editor shrank hard: `Editor.jsx` +291/-861 lines vs main. Check
  that no editor feature was dropped, not just restyled.

## Call Center

- `resources/js/Components/CallCenter/CallCenterShell.jsx`: `mockCall` session
  timer. The talking timer is a client-side second counter
  (`mockCall.sec`, timerText at line 283-285) and hangup posts
  `elapsed_sec: snap.sec` to `/call-center/session/{id}/hangup` (line 243-246).
  A mock/simulated call path with its own timer is still wired into the real
  shell next to the SIP path, including `previewActions` while ringing
  (line 503). Must be proven on a real call: ring, answer, timer starts on
  answer only, charge only after answer. Not touched in this merge.

## Pages AI Studio left old / effectively untouched (evidence: diff vs main de5fa58)

Markup diffs this small mean the page was not really redesigned, whatever the
shared CSS does to it. Verify each one visually before accepting the round.

| File | Change vs main |
|---|---|
| `Pages/Platform/CallCenter/AdminShell.jsx` | identical, 0 lines |
| `Pages/Platform/CallCenter/Numbers.jsx` | +2/-1 |
| `Pages/Platform/CallCenter/Pricing.jsx` | +2/-1 |
| `Pages/Platform/CallCenter/Approvals.jsx` | +8/-4 |
| `Pages/Platform/CallCenter/Sellers.jsx` | +17/-10 |
| `Pages/Platform/CallCenter/Audit.jsx` | +25/-3 |
| `css/callcenter-admin.css` | +3/-2 |
| `Pages/Settings/PaymentGatewayForm.jsx` | +2/-2 |
| `Pages/Settings/StaffRoles.jsx` | +9/-6 |
| `Pages/Storefront/DomainLocked.jsx` | +11/-3 |
| `Pages/Marketing/parts.jsx` | +12/-8 |

So platform-admin Call Center in particular looks skipped: its shell is
byte-identical to main and its CSS moved 5 lines.

Byte-identical shared components (may be fine, listed so nothing hides):
`Layouts/AuthenticatedLayout.jsx`, `Components/CallCenter/PaymentBlock.jsx`,
`Components/CallCenter/Primitives.jsx`, `Components/ApplicationLogo.jsx`,
`Components/Barcode128.jsx`, `Components/LanguageSwitcher.jsx`,
`Components/NavLink.jsx`, `Components/PushControl.jsx`,
`Components/ResponsiveNavLink.jsx`, `Components/Spinner.jsx`.
(`app.jsx`, `bootstrap.js`, `lib/phone.js`, `lib/i18n.js`, `lib/push.js`,
`lib/confirm.js`, `lib/code128.js`, `lib/withI18n.jsx` are also identical -
those are logic, correctly untouched. phone.js unchanged was a requirement.)

## Not part of the redesign at all (preserved from main, old design family)

- Landing: `Pages/Landing.jsx` + `resources/js/Landing/` (25 files, 19
  components) - intentionally preserved verbatim, this is the approved
  landing, not a problem.
- `Pages/Pricing.jsx` and `Pages/PrivacyPolicy.jsx` were also absent from the
  redesign repo and were preserved from main so `/pricing` and
  `/privacy-policy` do not break. They still carry their own old inline
  styles. Decide with AI Studio whether they should join the new design.

## Broken / missing images the redesign references

The redesign code points at image files that exist in neither repo:

- `/images/courier/pathao.webp`, `steadfast.webp`, `redx.webp`,
  `carrybee.webp` - `Pages/Orders/Show.jsx` lines 53-56 and 716-722 renders
  them as plain `<img>` with NO onError fallback, so the order-details courier
  cards will show broken images until real logo files are supplied.
  `Components/Delivery/CourierBadge.jsx` does fall back to a monogram.
- `/images/scalenow-logo.png` - default in
  `Pages/Settings/PlatformDynamicSettings.jsx` and `lib/step14Modules.js`;
  no such file in `public/`.

Main `public/` has no `images/` directory at all. Nothing was invented or
copied in this merge; real logo files are needed.

## Global CSS risk to the preserved landing (check visually, not fixed here)

`resources/css/app.css` now imports `design-system.css` on every page.
`design-system.css` lines 113-123 set global `html, body` font, colour,
background, line-height and `overflow-x: clip`, plus a global
`:focus-visible` outline. The landing is scoped under `.scalenow-landing`
with its own font/colour/background, so it should mostly hold, but body
background behind it, focus rings and horizontal clipping changed under it.
Pricing and Privacy Policy are less scoped. Landing, pricing and privacy
must be screenshot-compared against the current live site before this merge
is called safe. No CSS was edited in the merge to pre-empt this.

Other evidenced risks, list only:

- `tailwind.config.js` (main's, identical to redesign's) scans `.jsx/.tsx/.ts`
  only, not `.js`. Any Tailwind class that appears only inside a `.js` helper
  (`lib/step10Modules.js` ... `step15Modules.js`, `finalStepModules.js`,
  page helpers) will be purged from the build. Verify those screens visually.
- One global CSS bundle is now 566 kB (95 kB gzip): `skaleup.css` (254 kB
  source) and `design-system.css` (354 kB source) both ship on every page,
  including the landing. Performance question for AI Studio, not fixed here.
- Four `*.test.mjs` files ship inside `resources/js/Pages/` (Delivery,
  Inventory, Messages, Orders helpers). Harmless to the build, but test files
  in production source.
- No overflow/visual issue is listed beyond the above, because nothing in
  this merge step was rendered in a browser. Live screenshots are the gate.

## Audit findings 2026-12-19 (AI Studio tomorrow - LIST ONLY)

Backend round the same day fixed what a server can fix without touching
design (see `docs/bugs-found-and-fixed.md`); everything below needs a
frontend/design decision and was NOT edited here.

### Skipped / old / dead pages (similarity to main)

- Platform Call Center: `AdminShell.jsx` identical, Numbers 99.4%,
  Pricing 99.3%, Approvals 97.3%, Sellers 95.9% - effectively not redesigned.
- `Settings/StaffRoles.jsx` 97.2%, `Settings/PaymentGatewayForm.jsx` 97.5%,
  Call Center Setup 94.1%, Call Center Orders 89.3%.
- Dead redesigned files no route renders: `Ads/Index.jsx` and Storefront
  Branding / Builder / Domains / Subdomain. Work was spent on pages a seller
  can never open; the real routes render other components.

### Fake success (shows done, server never did it) - worst class

- Storefront Setup: custom-site "test" is a `setTimeout`, plus a "Simulate
  wrong key" button shipped in production UI.
- Domain DNS check: timers that always end "live", with a hardcoded TXT
  record - a seller can be told a domain is live when nothing was verified.
- Connect flow ignores the server result; Editor says "draft saved" on error.
- Call Center scoring rules: Save only toasts (backend endpoint
  `POST /call-center/report/scoring-rules` now exists and `scoring_rules`
  prop is sent - the button must actually post), and a fabricated AI score /
  criteria are shown for calls that were never scored.
- Ring mode saved to localStorage with a success toast; wizard subdomain
  availability result discarded; preview checkout does not exist.
- Demo identity fallbacks in production code: "Ruposhi", `01712345678`,
  `app.scalenowbd.com` appear when real data is missing instead of an honest
  empty state.

### Invented / wrong contracts with the backend

- Courier send endpoint was invented (`POST /delivery/{id}/send`); backend
  now accepts it, but the modal also sends display-only label/invoice.
- Call-modal order edit posts to a route that answers 405, with fields the
  backend does not have (backend item B2, still pending - needs the real
  field list agreed, not guessed).
- 10 order statuses in the UI vs 5 working transitions the domain allows;
  "Approve & Next" shown when the order is not Pending.
- Wrong filter keys (`tried_1/tried_2/tried_3p`, staff name instead of id) -
  backend now accepts both spellings; frontend should still send ids.
- "Export Selected" exported everything (backend now honours `ids`).
- Broken links `/support`, `/account`, `/inventory`, `/call-center/agents`
  (backend redirects added; shell should link the real homes).
- Missing courier logo images and `/images/scalenow-logo.png` (above).
- Storefront builder is a 312 KB iframe prototype, not the real builder.
- Courier on/off toggle dropped from the redesign.
- Avatar / HRM photo kept in localStorage; POS held bills in localStorage
  (lost on another device/browser, invisible to the shop).
- 2,345 Bangla labels missing from the translation set.
- Preview hooks left in production code; global CSS under the preserved
  landing (above); Tailwind purge risk for classes only in `.js` helpers
  (above).
