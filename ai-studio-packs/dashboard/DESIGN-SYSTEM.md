# DESIGN-SYSTEM — Scalenow Bd (same file in every module pack)

Source of truth: the AI Studio landing page (`landing-reference/index.css`, `Header.tsx`, `Hero.tsx`, `BrandLogo.tsx`). The dashboard must feel like the same brand as the landing, adapted for dense daily work. Current app tokens (`reference-code/skaleup-css-tokens.css`) already anchor on the same plum; where they differ, landing wins for brand, app tokens guide functional states.

## Colours (landing tokens, exact)
| Token | Hex | Use |
|---|---|---|
| plum-950 | `#1C0823` | darkest ink |
| plum-900 | `#2A0D35` | deep surfaces |
| **plum-800** | **`#411550`** | **brand anchor: primary buttons, active states, brand** |
| plum-700 | `#571D6B` | hover/secondary plum |
| plum-600 | `#6F2A87` | accents, chart plum |
| plum-200 | `#E5D7EE` | borders/tints |
| plum-100 | `#F4EEF8` | chips, hover fills |
| plum-50 | `#FAF7FC` | faint fills |
| page bg | `#FCFBFD` | app background (landing base) |
| mint-700 | `#0B6E4B` | money / confirmed / delivered (single semantic accent) |
| mint-600 | `#0F8A5F` | positive deltas, success |
| mint-100 | `#E5F6EE` | success fills |

Landing text/border habits observed in components: body ink around `#3B2545`/`#4A3554`, borders often `#411550` at 12–15% opacity, white/92 blurred sticky header, soft plum shadow `0 6px 24px -16px rgba(28,8,35,.22)`. Functional states from the app (keep meanings, harmonise shades): warning amber (`#FFF6E0` fill, `#F0D48A` border, `#7A5200` ink), danger red (`#FDECEC` / `#F3B4B4` / `#8B1E1E`), muted text `#7a6f8c`, line `#d8cbee`. Chart series colours in current code (blues/greens/purples) may be harmonised to plum/mint family, but series must stay clearly distinguishable and consistent across cards (Created vs Sent, Web vs Incomplete, donut legends). Mint means money/confirmed/delivered — do not use it as decoration.

**Dark mode exists and must be designed** (header toggle): deep plum surfaces (current app dark sidebar/topbar `#1d1430`, fields `#241839`), light plum ink; see dark tokens in `skaleup-css-tokens.css`. Not an afterthought, not pure black.

## Type
- Bangla: **"Hind Siliguri"**, then "Plus Jakarta Sans", system-ui. English: **"Plus Jakarta Sans"**, then "Hind Siliguri". Mono (numbers/IDs where useful): "IBM Plex Mono".
- Bangla-first UI. Headings `text-wrap: balance`. Big readable KPI numbers; taka figures never cramped or truncated. Minimum body ~13–14px in dense tables, larger for primary labels; non-technical sellers, many on cheap phones.

## Shape, spacing, components (observed landing habits)
- Radius: `rounded-xl` (12px) is the landing workhorse, `rounded-2xl` (16px) for larger cards, `rounded-lg` (8px) for controls/chips, full only for pills/avatars. App card radius today 14px — stay in this family, one radius per level, consistent.
- Cards: white on `#FCFBFD`, 1px plum-tinted border, very soft plum shadow or none; generous padding (16–20px), clear title + muted sub-line, controls top-right. No heavy gradients, no glassmorphism in work areas.
- Primary button: plum-800 fill, white text, hover plum-700 with 1px lift; landing has a subtle light-sweep hover (`.btn-plum-sweep`) — optional for the one main CTA, never on every button. Secondary: white, plum-tinted border. Focus: 2px `#411550` outline, offset 2–4px (landing pattern) — keep visible focus everywhere.
- Segmented controls: plum-100 track, active plum-800/white or white pill (see landing language switch). Chips/pills: plum-100 fill, plum ink; status pills keep semantic colours (Pending amber, Processing blue/plum, Delivered mint).
- Sidebar: calm light surface, plum active pill, clear section titles; badges small and legible (red count). Header: sticky, white/blur like landing, one row, no clutter.
- Optional brand texture: landing architectural grid (44px, plum 4.5% lines) only in empty/hero-like areas, never behind data.
- Motion: short (180–280ms), `cubic-bezier(0.16,1,0.3,1)`, compositor-only; respect `prefers-reduced-motion` (landing does). No bouncing dashboards.

## Icons and brand
- **No emojis anywhere** — UI, empty states, toasts, buttons. SVG line icons only (Lucide-style, 1.8–2 stroke, round caps; landing uses lucide-react, app uses inline paths with the same names). Plain text symbols (✓, ›, ‹, ↗, ↘, ⋮) are acceptable where current code uses them.
- Brand exactly **"Scalenow Bd"** in all copy (never "SkaleUp BD", never "ScaleNow"). Logo reference: `landing-reference/BrandLogo.tsx`. Currency `৳`.

## Mobile rules
- Mobile is a real layout, not shrunk desktop: drawer navigation, sticky compact header (burger, search, points, bell, avatar must fit; secondary actions move into drawer/menu — but nothing becomes unreachable).
- Touch targets ≥44px, tabs scrollable with visible affordance, KPI cards 1–2 per row, charts legible at 360px (thin labels, never overlap), tables become stacked rows or scroll with sticky first column — your choice, but every column remains readable.
- Calendar popover, notifications, user menu, Ask drawer, search modal must fit small screens. Test 360×800 and 390×844.

## Ease rules (non-technical sellers)
One clear main action per screen; labels in plain Bangla first; never hide an existing control behind a new "advanced" menu; empty states say what happened and, where the current copy does, what to do; numbers first, decoration last. At least as easy as the best Bangladeshi F-commerce dashboards, never a step below.
