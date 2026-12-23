# TikTok Step 2 Live Connection Probe Result (`@scalenowbd5`)

**Date:** 2026-12-23  
**Environment:** `simulation.scalenowbd.com` (Demo Shop, `business_id = 1`)  
**Command:** `php artisan tiktok:verify-connection 1`

## Verified Account Facts (from Zernio `GET /api/v1/accounts`, IDs masked)

- **Connected Zernio Accounts:** `2 / 2` free accounts (Facebook `Scalenow Bd Test` + TikTok `Scalenowbd`)
- **TikTok Account:** `Scalenowbd` (`@scalenowbd5`)
- **Account ID (masked):** `6b2***234`
- **Profile ID (masked):** `6b28***` (`Scalenow Bd`)
- **Connection Type (`metadata.apiFlavor`):** **`business_app`** (GOOD — connected through TikTok Business App, NOT the old developer app)
- **Granted Permissions (18 scopes):** includes `message.list.read`, `message.list.send`, `message.list.manage`, `comment.list`, `comment.list.manage`, `user.info.profile`, `user.info.username`, `user.account.type`
- **TikTok Account Type (`tiktokAccountType` / `isBusinessAccount`):** **`personal`** (`isBusinessAccount: false`)

## Key Finding & Required Owner Action Before DM Send Test

1. **Good news:** Zernio connected `@scalenowbd5` via the **Business app** (`apiFlavor: business`) with full DM and comment scopes (`message.list.read`, `message.list.send`, `comment.list`, `comment.list.manage`).
2. **Action needed on TikTok app (for DMs):** `@scalenowbd5` is currently still a **Personal account** (`tiktokAccountType: personal`, `isBusinessAccount: false`). By TikTok's rules:
   - **Comments** work right now even on a Personal account.
   - **Direct Messages (DMs)** require switching `@scalenowbd5` to a **Business Account** in the TikTok app (`Profile > Menu > Settings and privacy > Account > Switch to Business Account`) and linking to TikTok for Business / Business Center (for Advanced Access), plus setting `Direct messages = Everyone`.
3. **Next live DM probe step:** Once switched to Business Account (and if needed re-synced in Zernio), send ONE DM from **`michaelclements63`** to **`@scalenowbd5`**, then run:
   ```bash
   php artisan tiktok:verify-connection 1 --send-test
   ```
   to confirm Outcome A (`200 OK`, Advanced Access active) vs Outcome B (`400 PLATFORM_LIMITATION`).
