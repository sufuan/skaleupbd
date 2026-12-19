# Simulation deployment — simulation.scalenowbd.com

Owner order (2026-12-19): an exact production-level copy of the UI-redesign
build on a NEW simulation subdomain for testing, with the AI Studio preview
toolbar ONLY there, never in production. Separate database, dummy data only,
no real seller secrets / courier credentials / customer data. The owner tests
everything there and approves before any live update. (This supersedes the
2026-12-13 deletion of the old sim site, for this testing only.)

Nothing in this document has been done on the server yet. It is the package
and the exact steps, for approval first.

## What is in the code

Branch `ui-redesign`. Redesign pages and CSS are untouched by the simulation
work; the toolbar is an overlay in its own React root.

- `config/simulation.php` — `SIMULATION_MODE` flag + the whitelist of seeded
  test accounts.
- `app/Support/Simulation.php` — shared Inertia `simulation` prop; null
  unless the flag is on AND a user is signed in.
- `app/Http/Controllers/SimulationController.php` + one route in
  `routes/web.php`, registered only when the flag is on. Signed-in only,
  whitelisted test accounts only, seller gates lifted for that one route so
  the toolbar also works from the locked / zero-points shops.
- `resources/js/simulation/SimulationToolbar.jsx` — the bar, styled like the
  AI Studio preview bar. `resources/js/app.jsx` downloads it by dynamic
  import only when the server shares the prop, so a production browser never
  loads it and the production design is unchanged.
- `database/seeders/SimulationSeeder.php` — refuses to run unless
  `SIMULATION_MODE=true` and a strong `SIM_TEST_PASSWORD` is set.

## Toolbar: what is real, what is limited (no faking)

The AI Studio preview was a mock: `preview/main.jsx` fed pages fake props
from `preview-data/`, `mock-inertia.jsx` replaced Inertia, and
`mock-phone.js` replaced `lib/phone` at build time. The simulation is the
real Laravel app with a real database, so the same controls map to real
things where they honestly can:

| Control | Simulation behaviour |
|---|---|
| Admin / Seller | REAL. Signs in the seeded platform admin / test seller. Counts are real route counts computed at runtime (14 admin and 99 seller parameter-less pages from the current route file, including pricing/privacy/TOTP; the preview's 14/98 were component counts). |
| Page picker, filter, prev/next | REAL routes: every parameter-less GET page of the app (admin = `/admin*`). Pages needing an id (order details, edit screens) are opened from their list pages, as a seller does. Gates apply for real — a locked seller is really locked. |
| State: Full / Zero / Empty | REAL seeded shops, not per-page fake props: Full = demo shop with orders/products, Zero = zero-points shop (real points block), Empty = store-ready shop with no orders/products. Preview-only states (Loading, Wrong Password, Suspended, Maintenance, Registration Closed) are NOT ported; maintenance/registration can be switched for real in Admin settings if wanted. |
| Seller: Ready / First-time (Locked) | REAL accounts; first-time is approved with nothing set up, so the real Store Setup lock applies. |
| Case: Builder / WooCommerce / Custom API / Custom Domain | REAL seeded records, dummy only: published builder storefront; Woo connection to `woo.example.test`, paused, no credentials, nothing syncs; dummy API key; custom domain `shop.example.test`, pending DNS. The screens are real; no external service is contacted. |
| View-as | REAL admin view-as-seller endpoints, into the demo shop. |
| Phone: Ready/Low/0/Overdue/No Package, Sim Incoming | DISABLED, shown greyed with the reason on hover. The preview faked these by swapping the phone library for a mock at build time. Simulation runs the production build with PBX off, so there is no fake call popup pretending to be real. If the owner wants the visual phone mock in simulation, that is a separate simulation-only build alias (phase 2, his decision) — it would mean simulation no longer tests the exact production phone code. |

## Test accounts (all dummy, one simulation password)

`platform@skaleup.test` (admin), `admin@skaleup.test` (full demo seller),
`sim-first@`, `sim-builder@`, `sim-woo@`, `sim-api@`, `sim-domain@`,
`sim-zero@skaleup.test`, plus the dev seeders' staff/tenant users. Every
account's password is reset to `SIM_TEST_PASSWORD` by the seeder (the dev
seeders' weak password never survives on a public subdomain). Courier
credentials are scrubbed to empty; `PlatformSeeder` is not called because it
prefills real Meta ids. Points: demo 100,000, other 50,000, case shops 5,000,
zero shop 0.

## cPanel steps (need the owner / a browser session — not done)

1. cPanel → Domains → Create a New Domain: `simulation.scalenowbd.com`,
   document root OUTSIDE the live site, e.g.
   `~/simulation.scalenowbd.com/public` (Laravel root one level above the
   document root, same shape as live). Confirm the exact home path in cPanel;
   do not guess it.
2. cPanel → MySQL Databases: new database (suggestion
   `<cpaneluser>_scalenow_sim`) + a NEW database user used only by simulation,
   all privileges on that database only. Never reuse the live DB or its user.
3. cPanel → SSL/TLS Status: run AutoSSL for the subdomain; the app forces
   HTTPS, so it will not work properly before the certificate exists.
4. cPanel → Directory Privacy: password-protect the simulation directory.
   Required, not optional — the toolbar can switch between test accounts,
   and the site must not be open to the public or indexed. Also add
   `X-Robots-Tag: noindex` / a disallow-all robots rule for this host.
5. Code: clone the repository into the simulation folder and check out branch
   `ui-redesign` (simulation gets its own clone; the live site's clone and
   its per-minute auto-deploy must never point at it). Confirm how live
   auto-deploy is scoped before cloning, so simulation is not picked up.
6. `.env` for simulation only (created on the server, never committed):
   - `APP_ENV=production`, `APP_DEBUG=false` (production shape; also stops
     the call-center seeder adding dev phone numbers)
   - `APP_URL=https://simulation.scalenowbd.com`
   - `APP_KEY=` newly generated (`php artisan key:generate`) — never copy
     the live key
   - `SIMULATION_MODE=true`
   - `SIM_TEST_PASSWORD=` strong, chosen by the owner, entered only on the
     server (never in chat, never in this repo)
   - `DB_*` = the new simulation database and user
   - `MAIL_MAILER=log`, `QUEUE_CONNECTION=sync`, `CACHE_STORE=file` (or the
     simulation DB), `SESSION_DRIVER=file` or database — nothing shared
     with live; set a distinct `SESSION_COOKIE` name (config supports it), so live and simulation logins never mix
   - NO real keys at all: no SMS (`AMARSMS_*`), no Meta, no AI provider keys,
     no courier keys, no PBX bridge secret (PBX endpoints fail closed with
     no secret), `COURIER_MOCK` left unset/false with empty credentials
   - `STOREFRONT_DOMAIN=simulation.scalenowbd.com` (never the live domain;
     see the public-shop uncertainty below)
   - Storage/public disk local to the simulation folder
7. Install and build on the server (or upload the built assets if the server
   has no Node — check first; live auto-deploy builds, so Node likely
   exists): `composer install --no-dev`, `npm ci && npm run build`,
   `php artisan storage:link`.
8. `php artisan migrate --force`, then
   `php artisan db:seed --class=SimulationSeeder --force`.
   The dev demo seeders have not been run against the current schema in this
   preparation (no database was touched), so expect to fix seeder drift on
   first run — on the simulation database only.
9. NO cron for simulation: no scheduler, no queue worker, no auto-deploy.
   Webhooks: nothing external is pointed at simulation (no Woo, Meta,
   courier or SMS webhook URLs are registered anywhere), and with no secrets
   configured they cannot act.
10. First check: open the subdomain, pass Directory Privacy, sign in as
    `platform@skaleup.test` with the simulation password, confirm the
    SIMULATION bar appears, walk Admin and Seller pickers, each case shop,
    first-time lock, zero-points block and View-as. Screenshot pages; the
    owner approves before anything goes live.

## Safety rules

- Simulation data is disposable and dummy. Never copy the live database,
  live `.env`, live storage, or any real credential into it.
- `SIMULATION_MODE` is never set on live. If it ever were, the toolbar and
  account switch would exist there — treat that as a security incident.
- Updating simulation = pull `ui-redesign` in the simulation clone, rebuild,
  migrate. Live updates happen only on the owner's approval after testing,
  through the normal live route.

## Uncertainties to confirm in cPanel

- Exact cPanel username / home path and database name prefix.
- Whether the live auto-deploy cron is scoped to the live folder only.
- Node/composer availability and PHP version for a second app; PHP version
  must match live.
- AutoSSL for the new subdomain, and whether Directory Privacy plus the
  app's HTTPS forcing behave together.
- Whether the host's subdomain limit / entry-process limits allow a second
  full Laravel app comfortably.
- First-run seeder drift against the current schema (expected, fixable on
  simulation only).
- Public storefront shops in simulation: host resolution itself is confirmed
  from code (`StorefrontService::isMainHost` treats the `APP_URL` host as the
  platform host, so `simulation.scalenowbd.com` serves the app). But a test
  shop's public address (`sim-builder.<STOREFRONT_DOMAIN>`) will not resolve
  unless `STOREFRONT_DOMAIN=simulation.scalenowbd.com` is set AND wildcard
  DNS/SSL for `*.simulation.scalenowbd.com` exists. Decide whether public
  shop testing is needed in simulation; the dashboard/builder screens work
  either way. Never leave `STOREFRONT_DOMAIN` pointing at the live domain,
  or simulation links would send testers to live hosts.
