# Scalenow Bd — Production `.env` & Security Checklist (`Q4-010`)

Before deploying to production (`https://scalenowbd.com`), verify every item below in the server's `.env` file. Never commit real secret values to Git.

## 1. Core Application & Environment
- `APP_NAME="Scalenow Bd"`
- `APP_ENV=production`
- `APP_DEBUG=false`
- `APP_URL=https://scalenowbd.com`
- `SIMULATION_MODE=false` (never enable on production)

## 2. Session & Cookie Security (`Q4-010`)
- `SESSION_DRIVER=database`
- `SESSION_ENCRYPT=true` (also defaults to `true` automatically when `APP_ENV=production`)
- `SESSION_SECURE_COOKIE=true` (also defaults to `true` automatically when `APP_ENV=production`)
- `SESSION_HTTP_ONLY=true`
- `SESSION_SAME_SITE=lax`
- `SESSION_LIFETIME=120`

## 3. Database & Queue
- `DB_DATABASE=scalenow_skaleup` (production only; simulation uses `scalenow_scalenow_sim`)
- `QUEUE_CONNECTION=database`
- Confirm cPanel cron runs `* * * * * php /home/scalenow/skaleupbd/artisan schedule:run` and queue worker stays healthy.

## 4. Webhooks & Encrypted Secrets
- Configure Global Meta App Secret (`meta.app_secret_enc`) in Platform Admin -> Settings -> Meta App Webhook & Channels.
- Verify `php artisan webhooks:check-secrets` reports all live connections `PROTECTED`.
- Run `php artisan app:preflight` after every deploy.

## 5. Security Headers (`Q4-005`)
- `App\Http\Middleware\SecurityHeaders` is active globally on web routes and emits `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, `Strict-Transport-Security` (HTTPS production), and `Content-Security-Policy-Report-Only`.
