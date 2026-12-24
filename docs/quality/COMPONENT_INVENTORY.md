# Scalenow Bd — UI Component & Button Inventory (Part 5.2)

**Headline:** `resources/js` জুড়ে মোট **381টি ভিন্ন `<button>` className স্ট্রিং** পাওয়া গেছে! একাধিক ডিজাইন সিস্টেম (`btn`, `sn-btn`, `cca-btn`, `sn-auth-submit`) একসাথে চলছে।

## Top 25 `<button>` Class Combinations
| Count | `className` |
|---:|---|
| 104 | `btn pri` |
| 101 | `btn` |
| 67 | `sn-btn` |
| 62 | `sn-btn sn-btn-sm` |
| 57 | `sn-btn sn-btn-pri` |
| 44 | `sn-btn sn-btn-primary` |
| 34 | `sn-btn sn-btn-ghost sn-btn-xs` |
| 27 | `sn-btn sm` |
| 22 | `sn-icon-btn` |
| 19 | `sn-btn sn-btn-primary sn-btn-sm` |
| 18 | `sn-btn sn-btn-ghost sn-btn-sm` |
| 16 | `btn sm` |
| 16 | `btn ghost sm` |
| 15 | `btn primary` |
| 13 | `sn-btn sn-btn-secondary sn-btn-sm` |
| 12 | `ord-icon-x` |
| 12 | `sn-auth-submit` |
| 11 | `sn-btn sn-btn-ghost` |
| 10 | `btn ghost` |
| 10 | `cca-btn cca-out cca-s` |
| 9 | `cc2-btn sm2 out` |
| 9 | `pa-btn-danger` |
| 8 | `cc2-btn out` |
| 8 | `ord-act-btn` |
| 7 | `sn-btn sm is-danger` |

## Shared Unused Components (DEAD — Breeze leftovers)

- `resources/js/Components/Checkbox.jsx`
- `resources/js/Components/DangerButton.jsx`
- `resources/js/Components/InputError.jsx`
- `resources/js/Components/InputLabel.jsx`
- `resources/js/Components/PrimaryButton.jsx`
- `resources/js/Components/SecondaryButton.jsx`
- `resources/js/Components/TextInput.jsx`

## Raw Browser Dialogs & Unsafe HTML
- `window.alert/confirm/prompt`: `resources/js/lib/confirm.js`
- `dangerouslySetInnerHTML`: `resources/js/Pages/Inventory/Products.jsx:722: dangerouslySetInnerHTML={{ __html: l.label }}`
- `console.log/debug`: 0