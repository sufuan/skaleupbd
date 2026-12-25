# Module 9 Local Gate Report — Storefront, WooCommerce & Gemini AI Integration

- **Date:** 2026-12-25
- **Branch:** `ui-redesign`
- **Before Tag:** `qa-module-9-before` (`57206f9`)
- **After Tag:** `qa-module-9-done`

## Summary of Changes
1. **Storefront Products Sub-menu (`/storefront/products`, `Products.jsx`, `StorefrontController`, `StorefrontService`, Migration `2026_12_25_000160_add_storefront_catalog_fields_to_products_table.php`):**
   - Auto-pulls all Inventory products with `ProductCategory` sync (zero manual re-entry; empty Inventory prompts seller directly to Inventory).
   - Supports **All Active Inventory Products** vs **Selected Products Only** (`settings.product_catalog_mode`), per-product `show_on_storefront`, `featured` toggle, bulk show/hide, inline category editing (auto-creating `ProductCategory` rows), and live enforcement on public storefront & product pages.
2. **Unified Pages & Store Editor (`/storefront/pages`, `Pages.jsx`, `Editor.jsx`, `StorefrontService`):**
   - Merged `Edit Store` and `My Pages` into ONE real `storefront_pages` system (removed orphan prototype `design.pages` flow when embedded).
   - Added **Page Type** (`Landing / Offer`, `Standard Info`, `Product Showcase`), **auto-generated + editable Custom URL slugs** (`PATCH /storefront/pages/{page}/meta`) with reserved system slug protection (`checkout`, `cart`, `track`, `api`, `admin`, `order`, etc.), and an Editor topbar Page Switcher + New Page modal.
3. **Real Gemini AI Integration (`StorefrontAiController`, `AssistantController`, `StorefrontTheme`, `StorefrontBuilderFrame`, `scalenow-bd-storefront-v2.html`, `AppLayout.jsx`):**
   - **Storefront AI (`POST /storefront/ai/command`):** Wired `"এআই-কে বলুন"` + click-to-select element tagging across all 7 wizard steps and Editor to the platform's existing `LLMClient` (Gemini), with strict price/stock/delivery guardrails, whitelisted `styleTokens` emitted as `--sf-*` CSS variables in `StorefrontTheme` + `layout.blade.php`, and deterministic Bangla/English fallback.
   - **Header `"Ask Scalenow Bd"` (`POST /assistant/ask`):** Upgraded `AskDrawer` in `AppLayout.jsx` from a static 6-FAQ popup to a real Gemini AI chat drawer grounded in the signed-in user's own shop context with allowed-path navigation buttons.
4. **4-Case Storefront Setup & Mobile 390px Overlap Fix (`Q5-003`):**
   - Preserved all 4 Setup cases (`builder`, `woo`, `custom_api`, `domain`) in `Setup.jsx`.
   - Fixed `Q5-003` in `public/scalenow-bd-storefront-v2.html` by scoping embedded desktop 2-column `.wizard-grid` rules inside `@media (min-width: 881px)` and enforcing 1-column full-width layout at `<= 880px`.
5. **Security, Polling, Deduplication & Queue Hardening:**
   - `Q4-002`: Added `throttle:` middleware to `/api/webhooks/woo/{token}/{type}/{event}`, `/api/webhooks/woo-auth`, `/order`, `/storefront/ai/command`, and Storefront webhook/integration routes.
   - `Q4-008`: Fixed UTF-8 Bangla handling in `StorefrontService::sanitizeHtml()`, added render-time re-sanitization in `home.blade.php`, and `@js()` escaping in `layout.blade.php` & `success.blade.php`.
   - `Q8-002`: Added `document.hidden` pause & `visibilitychange` refresh + calmer polling intervals across `WooConnectSection.jsx`, `WebhookSection.jsx`, and `ConnectionHealthCard.jsx`.
   - `Q1-002`: Extracted shared `resources/js/lib/storefrontApi.js` (`xsrf`, `createStorefrontApi`) across all 5 Storefront partials + `Setup.jsx`.
   - `Q2-006` & `Q2-007`: Added `$timeout`/`$backoff`/`failed()` across WooCommerce jobs (`ImportWooHistoryJob::failed()` resets stuck `'running'` -> `'failed'`) and `withoutOverlapping(10)` on `storefront:lapse-sweep`.

## Verification Results (Local Gate)
- **Vite Production Build:** PASS (`npm run build`, 2,698 modules, 0 errors, 9.53s)
- **JavaScript Unit Tests:** PASS (all `.test.mjs` files, 0 failures)
- **PHPUnit Suite (27 files: Wave0 + Modules 1–9 + All Storefront + All WooCommerce):** **188/188 PASS** (0 failures, 0 errors)
  - `tests/Feature/Module9StorefrontTest.php`: 4/4 PASS
  - `tests/Feature/StorefrontCrudPartATest.php` + `StorefrontWizardAlwaysOpenTest.php`: 22/22 PASS
- **AI Eval Validation (`php artisan ai:eval --validate`):** **320/320 golden cases PASS**
- **Database Migration (`2026_12_25_000160_add_storefront_catalog_fields_to_products_table.php`):** Additive-only (`show_on_storefront`, `storefront_sort` on `products`), migrated cleanly.
