# Simulation Server Drift Audit (Step 0.3 — Read-Only)

**Inspected on:** 2026-12-24 (Read-only SSH inspection; zero server files modified)

## 1. Identity Check
| Field | Observed Value | Production Guard |
|---|---|---|
| `hostname` | `host2.hostnavy.net` | OK |
| `whoami` | `scalenow` | OK |
| `pwd` | `/home/scalenow/simulation` | Not `/home/scalenow/skaleupbd` |
| `git branch` | `ui-redesign` | OK |
| `git HEAD` | `9d894b6` | OK |
| `APP_ENV` | `simulation` | Not `production` |
| `APP_URL` | `https://simulation.scalenowbd.com` | Not `https://scalenowbd.com` |
| `DB_DATABASE` | `scalenow_scalenow_sim` | Not `scalenow_skaleup` |

## 2. `git status` and `git stash list` on Simulation

### Modified Tracked Files (Working Tree)
- `M resources/js/Components/PhoneHost.jsx`
- `M resources/js/Layouts/AppLayout.jsx`

### Untracked Files (Working Tree)
- `public/.htaccess`, `public/.user.ini`, `public/php.ini` (cPanel / LiteSpeed hosting config)
- `battery_inspect.out`, `battery_inspect.php`, `battery_run.out`, `battery_summary.out`, `battery_summary2.out`, `sim_backfill_and_verify.php`, `sum.out`, `sum.php`, `error_log` (old debug/test scripts & logs)
- Note: `public/dev-autofill.js` is **NOT present** in the working tree (it exists only inside `stash@{0}`).

### Stash List
- `stash@{0}: On ui-redesign: phase3-sim-server-only`
  - Touches 4 files: `public/dev-autofill.js`, `resources/js/Components/PhoneHost.jsx`, `resources/js/Layouts/AppLayout.jsx`, `resources/js/Pages/Auth/Login.jsx`

## 3. Diff Classification & Reconciliation Proposal

| File | Location | Summary of Server Diff | Classification | Recommended Reconciliation |
|---|---|---|---|---|
| `resources/js/Components/PhoneHost.jsx` | Working tree & `stash@{0}` | Adds `isPlatformAdmin = false` prop, computes `showFab = hasPackage || isPlatformAdmin`, renders `V5Fab` for platform admin even when `st.ready` is false (`connecting={!st.registered && !isPlatformAdmin}`). | **LOCAL FIX** (Owner rule 2026-12-20: admin keeps dial pad visible) | **Reconcile in repo during Step 3 (`Q7-002`):** fold the clean `isPlatformAdmin` / entitlement prop logic into git properly, then drop the manual working-tree edit on simulation after deploying Step 3. |
| `resources/js/Layouts/AppLayout.jsx` | Working tree & `stash@{0}` | Changes `{!firstTimeLocked && !current.startsWith('/call-center') && <PhoneHost />}` to `{!firstTimeLocked && <PhoneHost isPlatformAdmin={isPlatform} />}` (also removes `!current.startsWith('/call-center')` guard — note: removing that guard can mount a duplicate `PhoneHost` on `/call-center` pages). | **LOCAL FIX (partial regression risk)** | **Reconcile cleanly in repo during Step 3 (`Q7-002`):** pass the server-computed phone entitlement prop (including platform admin) while keeping `!current.startsWith('/call-center')` to prevent duplicate phone instances on Call Center pages. Drop server working-tree edit after deploy. |
| `public/dev-autofill.js` | `stash@{0}` only (not in working tree) | Updates simulation host check to include `simulation.scalenowbd.com` and substitutes `<REDACTED_SIM_PASSWORD>` for `platform@skaleup.test` and `admin@skaleup.test`. | **DEV-ONLY (and contains hardcoded credentials!)** | **DROP from stash and NEVER commit secrets.** In Step 1.4, ensure `public/dev-autofill.js` is strictly gated/absent in production and never contains live credentials. |
| `resources/js/Pages/Auth/Login.jsx` | `stash@{0}` only (not in working tree) | Cache-busts `/dev-autofill.js` to `/dev-autofill.js?v=20261220`. | **DEV-ONLY** | **DROP from stash.** In Step 1.4, gate loading of `/dev-autofill.js` strictly to `APP_ENV` in `['local', 'simulation']`. |
| `public/.htaccess` | Untracked on server | Standard Laravel rewrite rules + cPanel MultiPHP `ea-php84` handler + `X-Robots-Tag: noindex, nofollow` + no-cache headers. | **DEV-ONLY / HOST CONFIG** | Keep simulation's cPanel PHP handler intact; in Step 6.5 (`Q0-002`), commit standard Laravel `public/.htaccess` cleanly per owner approval without breaking cPanel handler. |
| `public/.user.ini`, `public/php.ini` | Untracked on server | cPanel-generated MultiPHP INI (`error_log`, `log_errors = On`). | **DEV-ONLY / HOST CONFIG** | Leave untouched on server (keep untracked in `.gitignore` or out of repo). |
| `battery_*.{php,out}`, `sim_backfill_and_verify.php`, `sum.{php,out}`, `error_log` | Untracked on server | Old Phase 4 / backfill test scripts and PHP CLI error log. | **DEV-ONLY (stale artifacts)** | Safe to delete from simulation root once owner approves cleanup. |

## 4. Action Taken
- **Zero changes made on the simulation server** (strictly read-only per Step 0.3).
- Awaiting owner approval on the reconciliation proposal above before Step 3 modifies `PhoneHost.jsx` / `AppLayout.jsx`.
