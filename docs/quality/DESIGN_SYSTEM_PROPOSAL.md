# Scalenow Bd — Proposed Minimal Design System (Part 5.6)

> **লক্ষ্য:** বর্তমান **381টি ভিন্ন `<button>` class স্ট্রিং**, **126টি JS hex color**, **462টি CSS hex color** এবং **846টি inline color style**-এর পরিবর্তে মাত্র **১টি টোকেন সেট + ১২টি কোর কম্পোনেন্ট** ব্যবহার করলে পুরো UI-এর ৯০% একরকম হবে। *(এটি শুধুই প্রস্তাব — কোনো কোড পরিবর্তন করা হয়নি।)*

## ১. প্রস্তাবিত ন্যূনতম Color ও Typography Token Set
- **Brand Primary:** `#411550` (Scalenow Bd Purple — ইতিমধ্যে সবচেয়ে বেশি ব্যবহৃত: JS 32x, CSS 214x)
- **Brand Hover / Soft:** `#5B2370` / `#F5EFF8`
- **Surface / Border / Text:** `#FFFFFF` (BG), `#F8F7FB` (Subtle), `#E4DDEC` (Border), `#181020` (Text), `#645878` (Muted)
- **Semantic:** Success `#15803D`, Warning `#B45309`, Danger `#DC2626`, Info `#2563EB`
- **Bangla Typography:** `Hind Siliguri` অথবা `Noto Sans Bengali` + `Figtree` fallback (`line-height: 1.55` বাংলা যুক্তাক্ষর কাটা ঠেকাতে)।
- **Radius:** `sm: 6px`, `md: 8px`, `lg: 12px`, `full: 9999px` (সব `rounded-*` এবং inline radius একীভূত করতে)।

## ২. প্রস্তাবিত ১২টি Core UI Component (Mapping সহ)
| কোর কম্পোনেন্ট | বর্তমান যে ভ্যারিয়েন্টগুলো রিপ্লেস করবে |
|---|---|
| `<Button variant="primary\|secondary\|ghost\|danger" size="sm\|md" loading>` | `btn pri`, `btn primary`, `sn-btn sn-btn-pri`, `sn-btn sn-btn-primary`, `cca-btn`, `sn-auth-submit` (381টি ভিন্ন স্ট্রিং!) |
| `<Input>` / `<Select>` / `<Textarea>` | বিভিন্ন পেজের মিশ্র `form-control`, inline styled input, Breeze `TextInput` |
| `<Badge tone="success\|warning\|danger\|info\|neutral">` | `.pill`, `.badge`, inline colored pills |
| `<Card title subtitle actions>` | `.card`, `.sn-card`, `.setx-card` |
| `<Modal>` / `<Drawer>` / `<ConfirmDialog>` | বিভিন্ন পেজের নিজস্ব overlay + `ConfirmHost` |
| `<Tabs>` | Settings, Orders, Inventory ও Ads-এর ভিন্ন ট্যাব স্টাইল |
| `<DataTable>` + `<Pagination>` | Inventory (`dangerouslySetInnerHTML`), Orders, Delivery, Customers-এর ভিন্ন টেবিল |
| `<EmptyState>` | প্রতি পেজের নিজস্ব খালি-স্ক্রিন মেসেজ |
| `<Alert tone="info\|success\|warning\|error">` | ইনলাইন ব্যানার ও টোস্ট |
| `<PageHeader title subtitle breadcrumbs actions>` | ভিন্ন হেডিং সাইজ ও মার্জিন |
| `<Skeleton>` / `<Spinner>` | মিশ্র লোডিং স্টেট |
| `<FormField label error hint required>` | অসম লেবেল ও এরর টেক্সট |

## ৩. অগ্রাধিকারভিত্তিক পেজ তালিকা (ট্রাফিক ও দৃশ্যমানতা অনুযায়ী)
1. **Tier 1 (প্রতিদিন ব্যবহৃত):** `Dashboard.jsx`, `Orders/Index.jsx`, `Orders/Show.jsx`, `Orders/Create.jsx`, `Messages/Inbox.jsx`, `Delivery/ReadyToShip.jsx`, `Delivery/Parcels.jsx`
2. **Tier 2 (নিয়মিত ব্যবহৃত):** `Inventory/Products.jsx`, `Customers/Index.jsx`, `Pos/Index.jsx`, `Settings/Index.jsx`, `Billing/Index.jsx`
3. **Tier 3 (অন্যান্য):** `Ads/*`, `Marketing/*`, `Finance/*`, `Storefront/*`, `CallCenter/*`, `Platform/*`
