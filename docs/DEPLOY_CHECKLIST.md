# Scalenow Bd — Safe Deploy Checklist

Run these steps in **exact order** on simulation (and later when you approve production). Never skip `migrate --pretend`, `migrate`, or `app:preflight`.

> **Simulation server-only files note:** Remember that `simulation.scalenowbd.com` keeps untracked/modified server-only files (`public/dev-autofill.js`, `resources/js/Pages/Auth/Login.jsx`, `resources/js/Components/PhoneHost.jsx`, `resources/js/Layouts/AppLayout.jsx`, `public/.htaccess`, `public/.user.ini`, `public/php.ini`). Stash tracked local overrides before pulling and pop them after.

---

## Exact Deploy Order

1. **Pull latest code**
   ```bash
   # On simulation only: stash server-only tracked files first
   git stash push -m "sim-server-only"
   git pull origin ui-redesign
   ```

2. **Install PHP dependencies (if `composer.lock` changed)**
   ```bash
   composer install --no-dev --optimize-autoloader
   ```

3. **Preview database migrations (dry-run)**
   ```bash
   php artisan migrate --pretend
   ```
   Confirm every statement is additive and expected.

4. **Apply database migrations**
   ```bash
   php artisan migrate --force
   ```

5. **Build frontend assets**
   ```bash
   # On cPanel/simulation, ensure Node 22 (/opt/alt/alt-nodejs22/root/usr/bin) is on PATH
   npm run build
   ```

6. **Clear Laravel caches**
   ```bash
   php artisan optimize:clear
   ```

7. **Run deploy preflight verification (MUST exit 0)**
   ```bash
   php artisan app:preflight
   ```
   Exits non-zero if any migration is pending, any required column/table is missing, or required settings are absent.

8. **Verify webhook signing secret coverage (read-only)**
   ```bash
   php artisan webhooks:check-secrets
   ```
   Confirm zero `UNPROTECTED` live connections before production traffic.

9. **Restore simulation server-only stash (simulation only)**
   ```bash
   git stash pop
   ```

---

## Emergency Rollback Notes

- **Code deployed before migration accidentally ran:** Defensive `SchemaGuard` keeps Settings, Channels, Inbox, and Webhooks responding without HTTP 500 (treating un-migrated Phase 2 features as OFF) until you run `php artisan migrate --force`.
- **Rolling back Phase 2 migration (`000131`):** `php artisan migrate:rollback --step=1` removes only `seller_settings.zernio_connect_enabled` and `seller_settings.zernio_profile_id`.
- **Never touch production without explicit owner release approval.**
