# Scalenow Bd — Phase 6 Live Server Test & Hygiene Log (Stage S)

- **Status:** NOT STARTED (Stage L / Gate L in progress; zero SSH contact performed yet).
- **Target:** Simulation server ONLY (`simulation.scalenowbd.com`, `/home/scalenow/simulation`, `scalenow_scalenow_sim`, `APP_ENV=simulation`).
- **Hard-Refuse Production Guard:** `https://scalenowbd.com`, `scalenow_skaleup`, `/home/scalenow/skaleupbd`, `APP_ENV=production` — FORBIDDEN.
- **Secrets Policy:** Zero secrets, passwords, API keys, `.env` values, or non-Demo customer PII logged.
