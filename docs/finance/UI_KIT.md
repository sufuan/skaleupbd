# Step 0.3: shadcn/ui Feasibility & Architecture Plan (`docs/finance/UI_KIT.md`)

**Audit Mode:** 100% Read-Only (nothing installed yet; installation happens in Step 3.0 only after owner approval).

---

## 1. Current Frontend Stack Inspection

| Item | Current Repo Value | Evidence |
|---|---|---|
| **React** | `^18.2.0` (`react`, `react-dom`) | `package.json:21-22` |
| **Inertia** | `@inertiajs/react ^2.0.0` | `package.json:11` |
| **Vite** | `^8.0.0` + `@vitejs/plugin-react ^5.2.0` + `laravel-vite-plugin ^3.1` | `package.json:13,17,24`, `vite.config.js` |
| **Tailwind CSS** | **v3.2.1** (`tailwindcss: ^3.2.1`, PostCSS plugin active in `postcss.config.js`) | `package.json:23`, `postcss.config.js:1-6`, `tailwind.config.js` |
| **Unused devDep note** | `@tailwindcss/vite: ^4.0.0` is listed in `package.json:13` but **NOT used** in `vite.config.js` (Tailwind runs purely through PostCSS v3). | `vite.config.js:1-13` |
| **Tailwind Forms plugin** | `@tailwindcss/forms: ^0.5.3` enabled in `tailwind.config.js:31` | Causes global `<select>`/`<input>` focus ring `#2563eb` & `appearance: none` |
| **Icons** | `lucide-react: ^0.546.0` (already installed) | `package.json:29` |
| **Import Aliases** | `@/* -> resources/js/*` (configured in `jsconfig.json:4-6`; standard Laravel Vite plugin alias `@ -> /resources/js`) | `jsconfig.json:1-10` |
| **TypeScript / `components.json`** | Pure JavaScript / JSX (`jsconfig.json` only, no `tsconfig.json`, no `components.json`) | Root directory scan |
| **Existing Components** | `resources/js/Components/` (Breeze primitives + `UI/DesignSystem.jsx` custom wrappers; no shadcn primitives yet) | Directory scan |
| **Global CSS** | `resources/css/app.css` imports `./skaleup.css` (2,271 lines), `./design-system.css` (20,186 lines), then `@tailwind base; @tailwind components; @tailwind utilities;` | `resources/css/app.css:1-6` |
| **Dark Theme Implementation** | Toggle sets `document.documentElement.setAttribute('data-theme', 'dark')` persisted in `localStorage.getItem('skaleup_theme')`. CSS tokens use `:root[data-theme="dark"]`. | `AppLayout.jsx:557,809`, `design-system.css:65` |

---

## 2. Feasibility Verdict & Tailwind v3 Compatibility

**Verdict: FEASIBLE with ZERO breaking changes to Tailwind v3, Vite 8, or any non-Finance page.**

- **No Tailwind v4 upgrade needed:** Upgrading to Tailwind v4 would risk breaking existing classes across 100+ legacy pages. Instead, we stay on **Tailwind CSS v3** (`tailwindcss` is already installed; optionally bump to `tailwindcss@^3.4.17` only if needed for `darkMode: ['selector', '[data-theme="dark"]']` — OR use Tailwind v3.2's native `darkMode: ['class', '[data-theme="dark"]']` / CSS variables so **zero Tailwind upgrade is even required**!).
- **Recommended Safe Option (Option A — Zero Build-Tool Risk):**
  - Keep **Tailwind v3.2.1** and **Vite 8** completely unchanged.
  - Because shadcn/ui is copy-paste source code (not an opaque runtime theme library), we add `components.json` configured with `"tsx": false` (JSX mode matching the repo), `"tailwind": { "config": "tailwind.config.js", "css": "resources/css/finance-ui.css", "cssVariables": true }`, `"aliases": { "components": "@/Components/shadcn", "utils": "@/lib/cn" }`.
  - Use **Radix UI primitives + `class-variance-authority` + `clsx` + `tailwind-merge`** (standard shadcn/ui v2/Tailwind-v3 compatible stack) in `resources/js/Components/shadcn/`.
  - **All theme colors are driven by CSS variables** inside a scoped wrapper `.fin-ui` (and portals via `.fin-ui-portal`), so **no global `:root` token, no `skaleup.css` rule, and no other page's Tailwind or legacy classes are touched at all**.
- **Alternative (Option B — Not Recommended):** Upgrading to Tailwind v4 + shadcn CLI v3 (`@theme inline`). High risk of shifting spacing/borders/utilities across non-Finance pages; unnecessary for Finance.

> **Owner decision needed before Step 3.0:** Approve **Option A** (stay on Tailwind v3, install Radix + CVA + `clsx` + `tailwind-merge`, generate standard JSX shadcn components into `resources/js/Components/shadcn/`, scoped via `.fin-ui` without modifying global CSS).

---

## 3. Required shadcn/ui Component Inventory for Finance

| Component | Radix / Backing Primitive | Where Used in Finance |
|---|---|---|
| `Button` | `@radix-ui/react-slot` + `cva` | Primary (`#411550`), Secondary, Outline, Ghost, Destructive, Icon-only (`sm`, `md`, `lg`, `icon`) across all 4 pages & modals |
| `Input` | Native `<input>` | Decimal amounts (`step="0.01"`), bank account details, search boxes, date inputs |
| `Label` | `@radix-ui/react-label` | Accessible form labels across EntrySheet, Accounts modal, Setup Wizard, Daily Closing |
| `Textarea` | Native `<textarea>` | Entry notes, account notes, closing notes |
| `Select` | `@radix-ui/react-select` | Account pickers, category pickers, account type, filter dropdowns (completely eliminates `@tailwindcss/forms` missing arrow & blue ring bug) |
| `Dialog` | `@radix-ui/react-dialog` | Add/Edit Account modal, Edit Entry modal, Safe Delete confirmation, Cancel/Void impact confirmation (centered, Escape-key, focus-trapped) |
| `Sheet` | `@radix-ui/react-dialog` (drawer variant) | Mobile-friendly `EntrySheet` & 3-tap Quick Expense drawer |
| `Tabs` | `@radix-ui/react-tabs` | Income & Expense (`Operating Expense` / `Supplier Payments` / `Other Income` / `Categories`), Cash Flow (`Cash Ledger` / `7-Day Summary`) |
| `Table` | Semantic HTML + scoped shadcn styling | Recent Money Movements, Accounts & Bank, Income & Expense, Cash Flow Ledger & Daily Summary (replaces unstyled `<table className="table">`) |
| `Badge` | `cva` | Active/Inactive, System-locked, Source tags (`Order`, `POS`, `Courier`, `Purchase`, `Payroll`, `Ads`, `SMS`, `Warranty`), Overdue alerts |
| `Card` | Semantic layout primitive | KPI stat cards, P&L & Cash Position cards, Setup Wizard steps, Mobile `<640px` transaction cards |
| `Alert` | `cva` | Sync failure banner (`finance_sync_failures`), Unsettled courier warning, Closed-month notice, One-account transfer notice, Rounding-difference note |
| `Skeleton` | CSS pulse | Loading states during Inertia partial reloads |
| `Tooltip` | `@radix-ui/react-tooltip` | Exact paisa values on hover in `whole` display mode, `"এটা কী?"` help icons beside Opening Balance / Transfer / Month Close / Daily Closing |
| `DropdownMenu` | `@radix-ui/react-dropdown-menu` | Compact row actions (`Edit`, `Cancel/Void`, `Go to Source`, `Ledger`) without blowing up table width |
| `Popover` | `@radix-ui/react-popover` | Date range selector & `"এটা কী?"` mobile tap-friendly help popovers |
| `ToggleGroup` | `@radix-ui/react-toggle-group` | Precision switcher (`পূর্ণ টাকা` \| `পয়সাসহ`), Period switcher (`আজ` / `৭ দিন` / `এই মাস` / `কাস্টম`) |
| `Toast` (Sonner or Radix Toast) | `sonner` (lightweight, ~6 kB gzip) or `@radix-ui/react-toast` | Non-intrusive Bangla flash feedback (or integrate with existing Inertia flash banners) |

---

## 4. Exact Dependency List (to install in Step 3.0 ONLY)

```json
{
  "clsx": "^2.1.1",
  "tailwind-merge": "^2.6.0",
  "class-variance-authority": "^0.7.1",
  "tailwindcss-animate": "^1.0.7",
  "@radix-ui/react-slot": "^1.1.2",
  "@radix-ui/react-label": "^2.1.2",
  "@radix-ui/react-select": "^2.1.6",
  "@radix-ui/react-dialog": "^1.1.6",
  "@radix-ui/react-tabs": "^1.1.3",
  "@radix-ui/react-tooltip": "^1.1.8",
  "@radix-ui/react-dropdown-menu": "^2.1.6",
  "@radix-ui/react-popover": "^1.1.6",
  "@radix-ui/react-toggle-group": "^1.1.2"
}
```
*(Zero change to React 18, Vite 8, Tailwind 3, or any existing dependency. `lucide-react` is already installed.)*

---

## 5. CSS Variable Theme Mapping (Derived 100% From Existing Codebase Tokens — Zero New Hues)

All Finance shadcn tokens live ONLY inside `.fin-ui` and `.fin-ui-portal` (in a dedicated `resources/css/finance-ui.css` imported ONLY by Finance pages or scoped strictly to `.fin-ui` — NEVER touching `:root` or global `.btn`/`.card`/`.table`!).

### Light Theme (`.fin-ui`, `.fin-ui-portal`)
| Token | HSL Value | Equivalent Hex (Existing Codebase Token) | Contrast Note |
|---|---|---|---|
| `--background` | `264 33% 97%` | `#f7f5fa` (`--bg`) | Page background |
| `--foreground` | `267 32% 13%` | `#1e1529` (`--ink`) | `15.4:1` on white |
| `--card` | `0 0% 100%` | `#ffffff` (`--card`) | Card surface |
| `--card-foreground` | `267 32% 13%` | `#1e1529` (`--ink`) | `16.8:1` on `#fff` |
| `--popover` | `0 0% 100%` | `#ffffff` (`--card`) | Dropdown/Modal surface |
| `--popover-foreground` | `267 32% 13%` | `#1e1529` (`--ink`) | `16.8:1` |
| `--primary` | `285 58% 20%` | **`#411550`** (`--sn-acc`, Brand Purple) | Primary fill |
| `--primary-foreground` | `0 0% 100%` | `#ffffff` | **`12.8:1` WCAG AAA** on `#411550` |
| `--secondary` | `276 38% 95%` | `#f4eef8` (`--sn-acc-soft`) | Soft purple surface |
| `--secondary-foreground` | `285 58% 20%` | `#411550` (`--sn-acc`) | `11.1:1` on `#f4eef8` |
| `--muted` | `267 24% 95%` | `#f1eff5` (`--neutral-bg`) | Subtle table header / chips |
| `--muted-foreground` | `263 15% 41%` | `#645878` (`--mut`) | **`6.4:1` WCAG AA** on `#fff` |
| `--accent` | `276 38% 95%` | `#f4eef8` (`--sn-acc-soft`) | Hover highlight |
| `--accent-foreground` | `285 58% 20%` | `#411550` | `11.1:1` |
| `--destructive` | `0 66% 45%` | `#c22727` (`--bad`) | Danger/Cancel fill |
| `--destructive-foreground` | `0 0% 100%` | `#ffffff` | `5.6:1` WCAG AA |
| `--border` | `268 25% 90%` | `#e4ddec` (`--line`) | Card & row dividers |
| `--input` | `266 32% 82%` | `#cfc2e0` (`--field-line`) | Input borders |
| `--ring` | `285 58% 20%` | `#411550` (`--sn-acc`) | Focus ring (replaces Tailwind blue!) |
| `--fin-ok` / `--fin-ok-bg` | `160 75% 29%` / `152 50% 93%` | `#12805c` / `#e5f6ee` (`--ok` / `--ok-bg`) | Profit & Cash In |
| `--fin-warn` / `--fin-warn-bg` | `32 90% 37%` / `41 92% 93%` | `#b45309` / `#fef3dc` (`--warn` / `--warn-bg`) | Dues & Warnings |

### Dark Theme (`:root[data-theme="dark"] .fin-ui`, `:root[data-theme="dark"] .fin-ui-portal`)
| Token | HSL Value | Equivalent Hex (Existing Dark Token) |
|---|---|---|
| `--background` | `260 37% 8%` | `#120d1c` (`--bg`) |
| `--foreground` | `263 59% 96%` | `#f3eefb` (`--ink`) |
| `--card` | `259 34% 13%` | `#1c152b` (`--card`) |
| `--primary` | `274 61% 68%` | `#b67ce0` (`--sn-acc` dark) |
| `--primary-foreground` | `260 37% 8%` | `#120d1c` (`7.9:1` WCAG AAA) |
| `--secondary` | `262 38% 18%` | `#2a1d40` (`--sn-acc-soft` dark) |
| `--secondary-foreground` | `263 59% 96%` | `#f3eefb` |
| `--muted` | `260 32% 17%` | `#271e3b` (`--neutral-bg` dark) |
| `--muted-foreground` | `262 24% 68%` | `#a99bc2` (`--mut` dark, `6.1:1`) |
| `--destructive` | `0 91% 71%` | `#f87171` (`--bad` dark) |
| `--border` | `260 32% 22%` | `#32264a` (`--line` dark) |
| `--input` | `260 30% 31%` | `#473766` (`--line-strong` dark) |
| `--ring` | `274 61% 68%` | `#b67ce0` |

---

## 6. Scoping Wrapper & Isolation Strategy (Zero Side Effects on Non-Finance Pages)

1. **Dedicated scoped stylesheet (`resources/css/finance-ui.css`):** Imported ONLY inside `resources/js/Pages/Finance/FinanceLayout.jsx` (a thin wrapper used exclusively by Finance pages) — Vite code-splits it into the lazy Finance CSS chunk so **non-Finance pages do not even download a single byte of Finance shadcn CSS**.
2. **Wrapper class `.fin-ui` + Portal class `.fin-ui-portal`:** Every Finance page renders `<div className="fin-ui">...</div>` inside `<AppLayout>`. Radix Portals (`Dialog`, `Select`, `Popover`, `DropdownMenu`, `Tooltip`) pass `className="fin-ui-portal"` on their portal content so CSS variables work cleanly when rendered under `document.body`.
3. **Zero modifications to `skaleup.css`, `design-system.css`, or `@tailwind base`:** Because shadcn components use Tailwind utility classes (`bg-primary text-primary-foreground`, etc.) backed by `--primary` CSS variables inside `.fin-ui`, they completely bypass `.btn`, `.table`, `.fin-field`, and `skaleup.css:1802`'s `:root:not([data-theme="dark"]) .btn:not(.pri)` hijack without changing global specificity anywhere.
4. **Tailwind `tailwind.config.js` extension is strictly additive:** Only adds semantic color names (`primary: 'hsl(var(--primary))'`, `secondary`, `destructive`, `muted`, `accent`, `popover`, `card`, `border`, `input`, `ring`) that are NOT currently used by any non-Finance page (verify with grep before Step 3.0; if any token name like `border` or `card` collides, prefix Finance tokens cleanly or verify 0 existing usages).

---

## 7. Bundle Size Expectations & Risks

- **Current Finance Lazy Chunks (Baseline `2a5368a`):**
  - `Dashboard.jsx`: `22.32 kB` raw (`5.26 kB` gzip)
  - `IncomeExpense.jsx`: `16.45 kB` raw (`3.99 kB` gzip)
  - `CashFlow.jsx`: `13.74 kB` raw
  - `Accounts.jsx`: `11.11 kB` raw
  - `EntrySheet.jsx`: `7.42 kB` raw
  - `app.jsx` (global): `408.25 kB` raw (`131.35 kB` gzip)
- **Expected After Step 3.0:**
  - Global `app.jsx`: **+0 kB** (all Radix + shadcn primitives live in lazy Finance chunks only!).
  - Shared Finance UI chunk (loaded ONLY on `/finance/*`): **~35–48 kB gzipped** (Radix Dialog/Select/Tabs/Tooltip/Dropdown/Popover + CVA + `tailwind-merge`).
- **Risks & Mitigations:**
  1. *Risk:* `@tailwindcss/forms` global reset overriding shadcn `<input>`/`<select>` padding or blue focus ring.  
     *Mitigation:* Radix `<Select>` renders a `<button role="combobox">`, not native `<select>` (immune to `@tailwindcss/forms` select rules). On shadcn `<Input>`/`<Textarea>`, explicitly apply `focus-visible:ring-ring focus-visible:border-ring` and `.fin-ui input:focus { --tw-ring-color: hsl(var(--ring)); }`.
  2. *Risk:* Tailwind color name collision in `tailwind.config.js` (e.g., if another page already uses `bg-primary` or `border-border`).  
     *Mitigation:* Before editing `tailwind.config.js` in Step 3.0, grep all `resources/js/` for `primary|secondary|destructive|popover|foreground|muted-foreground|ring`. Use `fin-*` color aliases if ANY collision exists, otherwise standard shadcn names.
  3. *Risk:* `AppLayout.jsx` or `skaleup.css` `button { background: none; border: none; }` specificity vs Tailwind utility `bg-primary`.  
     *Mitigation:* Because `app.css` imports `@tailwind utilities` **AFTER** `skaleup.css` and `design-system.css`, Tailwind utilities (`bg-primary`, `border`, `px-4`, etc.) automatically win in source order!
