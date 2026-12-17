# Scalenow Bd — AI Studio redesign packs

This branch (`dashboard-refactor`) holds redesign packs for Google AI Studio. It is NOT the live branch; live deploy runs from `main` only.

## How to use
1. In AI Studio, connect this repository and choose branch `dashboard-refactor`.
2. Work on ONE module pack at a time. Start with `ai-studio-packs/dashboard/`.
3. Read that pack's `00-INSTRUCTIONS.md` first, then its checklist, data contract, business rules, design system, reference code and rendered HTML.
4. The owner will say "Step 1 করো", "Step 2 করো", and so on. Stop after each step and show the result. Update the same AI Studio project; never start a new one for the same module.

## Hard rules
- Brand is exactly **Scalenow Bd**. No emojis. SVG line icons only.
- Redesign only: keep every screen, field, column, filter, button, modal and action in the pack checklist. Invent no feature, field, statistic or business rule.
- Sample data only. No real seller data, passwords, tokens or credentials are in these packs.
- Money, points and status rules come from the real backend, never from mock calculations.
- Do not change the Laravel application code in this branch as part of a redesign step; produce the redesigned module prototype as instructed in the pack.

## Packs
- `dashboard/` — Shell (sidebar + header) + Dashboard. First pack.
- Later, one by one: Orders List, Order Details, Create Order, Inventory / Products, Delivery / Courier, Messages, Finance, Settings (by section), then Reports, Customers, Purchase, HRM, Ads, POS, Billing.
- Call Center and Storefront are deliberately excluded until the owner says otherwise.

## Screenshots
Screenshot image files are listed in each pack's `screenshots/SCREENSHOT-MAP.md`. If an image file is not present in the branch yet, the owner uploads the step's images directly in AI Studio; the map says which image belongs to which screen and step. Never guess a screen that the map lists but you have not seen — ask for that image.
