# Reference code — read, do not run
Verbatim copies from the live app at commit 8cd2113. This is NOT runnable code: it depends on Laravel + Inertia (`usePage`, `router`, server props, `route()`). Ignore the Inertia/Laravel parts; use it to know exactly what exists — every field, button, function, label and conditional. CHECKLIST.md is the contract if anything is ambiguous.

- `Dashboard.jsx` — all 8 dashboard views, date picker, basis switch, earnings load.
- `AppLayout.jsx` — shell: sidebar, header, Quick Search, notifications, Ask drawer (incl. exact ASK_TOPICS texts), banners, toasts, booking modal, icon SVG paths.
- `sidebar.css` — 268px sidebar, plan card, 64px rail.
- `skaleup-css-tokens.css` — current app CSS variables (light + dark).
- `skaleup-dashboard-shell-extract.css` — shell/dashboard selector lines from the ~2,000-line skaleup.css with original line numbers (reference extract, not standalone).
- `LanguageSwitcher.jsx`, `ConfirmHost.jsx`, `PushControl.jsx` (notification allow row; push internals are not to be rebuilt), `i18n.js`, `confirm.js`.
- Not included on purpose: PhoneHost/CallPanel (Call Center is out of scope — reserve its mount space only), backend PHP, any credential or real data. Menu tree and prop shapes are documented in CHECKLIST.md / DATA-CONTRACT.md.
