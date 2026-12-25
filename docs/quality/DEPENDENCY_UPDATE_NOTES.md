# Dependency Security Update Notes (`Q4-003` & `Q4-004`)

- **Date:** 2026-12-25
- **Policy (Owner Decision 0.1(f)):** Safe patch and minor updates only; zero major version upgrades without explicit owner approval.

## 1. NPM (`Q4-004`) — CLOSED (`0` vulnerabilities)
- Updated `axios` past `1.21.1` via `npm audit fix`, closing `GHSA-26pv-57r2-4g6r` (CWE-918).
- Verified `npm audit --omit=dev`: **`found 0 vulnerabilities`**.
- Verified `npm run build` and all `48/48` JS unit tests pass.

## 2. Composer (`Q4-003`) — 48 Advisories Resolved (Patch/Minor Only)
- Upgraded 7 packages strictly within existing semver major ranges (no Symfony 8 major jump):
  - `laravel/framework`: `v13.42.0 -> v13.49.0`
  - `guzzlehttp/guzzle`: `8.5.0 -> 8.8.1`
  - `guzzlehttp/psr7`: `3.4.0 -> 3.7.0`
  - `guzzlehttp/promises`: `3.1.0 -> 3.2.0`
  - `league/commonmark`: `2.10.7 -> 2.11.4`
  - `spomky-labs/pki-framework`: `1.6.3 -> 1.7.0`
  - `phpoffice/phpspreadsheet`: `5.11.0 -> 5.13.0`
- `composer audit` dropped from **85 advisories across 13 packages** to **37 advisories across 9 packages**.
- **Remaining 37 advisories (deferred pending owner major-upgrade approval):** Symfony `v7.4.x` components whose patched versions require a major upgrade to `symfony/* v8.x`.
