# Scalenow Bd — Part 0: Inventory & Baseline

- **Repository / Branch / HEAD:** `sufuan/skaleupbd` · `ui-redesign` · `2efcf50`
- **Environment:** Local Windows (`PHP 8.4.26`, `Composer 2.8.12`, `Node v25.4.0`, `npm 11.7.0`)
- **Config Snapshot (no secrets):** `APP_ENV=local`, `DB_CONNECTION=mysql`, `SESSION_DRIVER=database`, `QUEUE_CONNECTION=database`, `CACHE_STORE=database`

## ১. ফোল্ডার ও কোডবেস সংখ্যা (আসল স্ক্যান)
| Folder | Files | Size (KB) |
|---|---:|---:|
| `app/` | 473 | 4,220.5 |
| `resources/` | 301 | 5,297.9 |
| `tests/` | 198 | 2,662.2 |
| `database/` | 134 | 339.6 |
| `docs/` | 51 | 499.0 |
| `public/` (excl. build) | 33 | 394.4 |
| `config/` | 20 | 61.3 |
| `routes/` | 3 | 110.3 |
| `lang/` | 2 | 874.0 |

- **Translation Keys:** `lang/bn.json`: **4,897 keys**, `lang/en.json`: **4,488 keys** (409টির পার্থক্য)
- **Routes:** **626** (POST: 357, GET/HEAD: 191, DELETE: 36, PATCH: 27, PUT: 9, ANY: 6)
- **Migrations:** **112** (`no_down: 0`, FK refs: 130, `softDeletes`: 2, index/unique refs: 297)
- **Models:** **141** (`$guarded=[]`: 122, no fillable/guarded: 4, `business_id` without global scope: 38)
- **Controllers:** 78 · **Services:** 172 · **Jobs:** 21 · **Commands:** 28 · **Inertia Pages:** 161 · **Policies:** 0

## ২. Baseline Health Checks
| চেক | ফলাফল | নোট |
|---|---|---|
| `php -l app/` | **PASS** | 473 ফাইল চেক করা হয়েছে, **0 syntax error** |
| `composer validate --no-check-publish` | **PASS** | `./composer.json is valid` |
| `npm run build` | **PASS (11.83s)** | বড় chunks: `app.js` 400.22 kB, `AppLayout.js` 359.10 kB, `Landing.js` 238.56 kB, `Settings/Index.js` 121.62 kB |
| JS Unit Tests (`node --test`) | **1 FAIL** | 5টি টেস্ট ফাইলের মধ্যে `orderHelpers.test.mjs:100` ফেইল (`null !== 100` — পুরনো টেস্ট assertion) |
| `composer audit` | **85 Advisories** | **17 HIGH, 56 MEDIUM, 12 LOW, 0 abandoned** (13 packages) |
| `npm audit` | **1 Moderate** | `axios` 1.21.1 (`GHSA-26pv-57r2-4g6r`, CWE-918) |
| `php artisan schedule:list` | **Not verified** | লোকাল MySQL (`127.0.0.1:3306`) বন্ধ থাকায় `cache_locks` কোয়েরি ব্যর্থ |
| Full PHPUnit Suite | **4 FAIL, 1 ERR** | **1,408 tests · 16,298 assertions · 524.9s** — **1,402 PASS · 4 FAIL · 1 ERROR (known Windows OpenSSL `WebPushTest`) · 1 SKIPPED · 1 DEPRECATION** |

## ৩. Top 10 PHP ও Top 10 JSX Hotspots
| Lines | PHP File | Lines | JSX File |
|---:|---|---:|---|
| 6,379 | `app/Services/RuleBrainService.php` | 3,834 | `resources/js/Pages/Settings/Index.jsx` |
| 2,440 | `app/Http/Controllers/SettingsController.php` | 2,107 | `resources/js/Pages/Orders/Show.jsx` |
| 1,801 | `app/Http/Controllers/OrderController.php` | 2,095 | `resources/js/Pages/Messages/Inbox.jsx` |
| 1,643 | `app/Http/Controllers/MessagesController.php` | 2,090 | `resources/js/Pages/Dashboard.jsx` |
| 1,498 | `app/Services/StorefrontService.php` | 1,827 | `resources/js/Pages/Pos/Index.jsx` |
| 1,482 | `app/Services/OrderService.php` | 1,541 | `resources/js/Pages/Settings/AiSettingsWorkspace.jsx` |
| 1,388 | `app/Http/Controllers/InventoryController.php` | 1,336 | `resources/js/Pages/Storefront/Setup.jsx` |
| 1,328 | `app/Http/Controllers/CallCenterController.php` | 1,268 | `resources/js/Pages/Inventory/Products.jsx` |
| 1,292 | `app/Services/AiTalkerService.php` | 1,191 | `resources/js/Pages/Orders/Index.jsx` |
| 1,249 | `app/Support/RouteRegistry.php` | 1,191 | `resources/js/Pages/Delivery/Parcels.jsx` |

সংশ্লিষ্ট ম্যাপ ফাইল: [ROUTES_MATRIX.md](ROUTES_MATRIX.md) · [PAGES_MAP.md](PAGES_MAP.md) · [SETTINGS_MAP.md](SETTINGS_MAP.md)
