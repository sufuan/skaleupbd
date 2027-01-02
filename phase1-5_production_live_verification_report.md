# Phase 1–5 Production Live Verification Report

Date: 2027-01-02 (Asia/Dhaka)
Environment: Production (`/home/scalenow/skaleupbd`, `APP_ENV=production`, MySQL, `QUEUE_CONNECTION=database`)
Branch: `ui-redesign`
Initial Deployed Commit: `77b6b2b21b4a668998b7c206d5db4aa819c10c59` (pre-deploy backup ref: `70ff34a0501c90138f3d2e35c523c8003f00bf86`)
Post-Fix Redeployed Commit: `7dc10ad32df1741a839b74f2deb9284c67ea5624`
Test Seller: **`[AI-TEST] Sitara Sim`** (`business_id = 12`, `public_id = ai-test-sitara`, `ai_pipeline_mode = ai_first`, `ai_mode = draft`, zero external channel connections)
Real Production Sellers Touched: **NONE** (Business 9 `Sitara Fashion` and all real customers untouched; Product ID 16 used strictly read-only as a negative cross-tenant isolation probe).

---

## 1. Deployment & Production Health Verification

- `git pull --ff-only origin ui-redesign`: clean fast-forward (`70ff34a → 77b6b2b → 7dc10ad`), preserving production's local `WhatsAppSetup.jsx` and untracked files.
- `php -l`: 0 syntax errors across deployed files.
- `php artisan optimize:clear` & `php artisan queue:restart`: completed cleanly.
- `php artisan ai:health`: **HEALTHY** (`queue_backlog = 0`, `failed_jobs = 0`, `LLM 1h failure rate = 0% (0/90)`, `shop modes = 0 legacy / 0 shadow / 4 ai_first`, `force_legacy_all = off`, `ai_panic = off`, `scheduler_hb` refreshed live at `2027-01-02 13:38:41`).
- Automated Gate before push: **81/81 passed (651 assertions)** locally on SQLite `:memory:`.

---

## 2. AI Test Seller & Tagged Test Products (`business_id = 12`)

| Product ID | Name | SKU | Price (BDT) | Stock | Variants / Purpose |
|---|---|---|---|---|---|
| 48 | Sitara 3-Piece Lawn | `TEST-3PC-1200` | 1200 | 50 | Pre-existing in-stock |
| 49 | Premium Silk Panjabi | `TEST-PANJABI-1800` | 1800 | 50 | Pre-existing in-stock |
| 88 | `[AI-TEST] কালো প্রিমিয়াম জর্জেট ড্রেস` | `AITEST-BLK-2200` | 2200 | 12 | `কালো - M` (6), `কালো - L` (6) — premium / comparison |
| 89 | `[AI-TEST] কালো কটন ডেইলি ড্রেস` | `AITEST-BLK-1250` | 1250 | 15 | Lower-price alternative / comparison / order test |
| 90 | `[AI-TEST] লাল সিল্ক গাউন ড্রেস` | `AITEST-RED-OOS` | 2600 | 0 | Out-of-stock auto-alternative test |

---

## 3. Part A — Deterministic Production Backend Probes (Rolled-Back Transaction on MySQL)

All 11 probe groups executed directly on production MySQL (`business_id = 12`, foreign probe ID `16` from Business 9 read-only) and rolled back cleanly:

| Inventory IDs | Verified Behavior | Live Evidence | Status |
|---|---|---|---|
| `P1-03`, `P3-07` | `ToolRegistry` blocks `business_id = 0` & ignores smuggled `business_id = 9` | `zero_biz_err = invalid_business_id`, `smuggled_found = false` | **PRODUCTION VERIFIED** |
| `P2-01`..`P2-03` | Staff reply pauses AI (`2027-01-02 13:49:55`), `ai_resumed_at` immediately clears (`null`), `sent_via=api` echo does NOT pause (`null`) | Exact live `PolicyEngine::recentHumanTakeoverUntil()` return values | **PRODUCTION VERIFIED** |
| `P2-05`, `P4-07` | `GetProductDetailsTool` returns own Product 88 (`found=true`), denies foreign Product 16 (`found=false`); `SearchProductsTool` respects `in_stock_only` + `exclude_product_ids=[88]` (returns `[89]`, excludes `88`, `90`, `16`) and returns both variants `['কালো - M', 'কালো - L']` | Live tool JSON outputs | **PRODUCTION VERIFIED** |
| `P3-01`..`P3-03` | `ContextBuilder` with forged foreign `customer_id`, `product_id = 16`, and `ContextSource.product_id = 16` leaks zero foreign names/phones | `leaked_foreign_prod = false`, `leaked_foreign_cust = false` | **PRODUCTION VERIFIED** |
| `P3-04` | `HybridRetriever::retrieve(12, ...)` returns 3 chunks — **0** foreign chunks; foreign `resolved_product_id = 16` stripped | `retrieved_count = 3`, `foreign_chunks = 0` | **PRODUCTION VERIFIED** |
| `P3-05` | `LookupOrderStatusTool::execute(12, ...)` using Business 9's real latest invoice returns `orders = []` | `returned_count = 0` | **PRODUCTION VERIFIED** |
| `P3-08`, `P3-09` | `MerchantPublicProfileService::forBusiness(12)` returns ONLY `[AI-TEST] Sitara Sim`; zero Business 9 phone/address | `no_leak_biz9_phone = true` | **PRODUCTION VERIFIED** |
| `P3-11`, `P3-12` | `MetaGraphService::configForConversation($conv12)` returns empty `token` (no legacy token leak); forged cross-tenant `MetaGraphService::dispatch()` and `WhatsAppSender::sendForConversation()` return `[false, 'tenant_mismatch']` with zero HTTP | Exact tuple outputs | **PRODUCTION VERIFIED** |
| `P4-04` | `BrainRuleEngine`: browsing `"ডিজাইন পছন্দ হয়নি, অন্য ডিজাইন দেখান"` → NO handover (`enforced=false`); post-order `"পার্সেল হাতে পেয়েছি, পছন্দ হয়নি, রিটার্ন করব"` → `handover` (`enforced=true`) | Live `BrainRuleEngine::evaluate()` outputs | **PRODUCTION VERIFIED** |
| `P2-06`, `P4-06` | `ReplyValidator`: fake scarcity (`মাত্র ১ পিস বাকি` when stock=12) BLOCKED (`fake_scarcity_or_review`), fake 5-star review BLOCKED, honest stock=1 PASSED, English BLOCKED (`language_mismatch:expected_bn_got_en`), raw tool JSON BLOCKED (`raw_tool_json_leak`) | Live violation lists | **PRODUCTION VERIFIED** |
| `P5-01`..`P5-08` | `design_style=জর্জেট`, `color=কালো`, `budget=1500`, reject then un-reject Product 88 (`[true, true]`), stray `"অর্ডার করলে কতদিনে ডেলিভারি পাব?"` stays `discovery`, closing→browsing backtrack transitions to `BROWSING`, returning customer `+8801755889900` matches `01755889900` (`verify_before_reusing:true`), summary hydration restores `মেরুন`, stale price `999` blocked | Live DB/state evidence | **PRODUCTION VERIFIED** |

---

## 4. Part B — Live Gemini LLM Production Pipeline Verification (`business_id = 12`)

### 4.1 Cross-Channel Unified Brain Parity (`P1-01`, `P4-01`, `P4-10`)
All 4 channels executed the single Unified Brain (`runtime = unified_ai_v2`) on live Gemini and produced warm proactive Bengali greetings grounded in Business 12's in-stock catalog (`recommended_product_ids = [88, 49, 89, 48]`, excluding OOS Product 90 and foreign Product 16):

| Channel | Conv ID | AiRun ID | Live Gemini Reply Excerpt | Status |
|---|---|---|---|---|
| `facebook` | 571 | 935 | `"আসসালামু আলাইকুম! সিতারা সিম-এ আপনাকে স্বাগতম। আমাদের কালেকশনে প্রিমিয়াম জর্জেট ড্রেস, কটন ডেইলি ড্রেস এবং থ্রি-পিস ও পাঞ্জাবি রয়েছে। আপনি কি নিজের জন্য বা উপহারের জন্য কিছু খুঁজছেন?"` | **PRODUCTION VERIFIED** (Brain); External webhook send **BLOCKED — ENVIRONMENT REQUIRED** |
| `tiktok` | 572 | 936 | `"ওয়ালাইকুম আসসালাম! [AI-TEST] Sitara Sim-এ আপনাকে স্বাগতম। আমাদের কাছে প্রিমিয়াম জর্জেট ড্রেস, সিল্ক পাঞ্জাবি ও সুতি থ্রি-পিস রয়েছে, আপনি কোনটি দেখতে চাচ্ছেন?"` | **PRODUCTION VERIFIED** (Brain); External webhook send **BLOCKED — ENVIRONMENT REQUIRED** |
| `whatsapp` | 573 | 937 | `"আসসালামু আলাইকুম! [AI-TEST] Sitara Sim-এ আপনাকে স্বাগতম। আমাদের চমৎকার কালেকশন থেকে আজ কী খুঁজছেন বলুন তো? 😊"` (English `"Hello"` → Bengali!) | **PRODUCTION VERIFIED** (Brain); External webhook send **BLOCKED — ENVIRONMENT REQUIRED** |
| `instagram` | 574 | 938 | `"আসসালামু আলাইকুম! [AI-TEST] Sitara Sim-এ আপনাকে স্বাগতম। আমাদের কালেকশনে প্রিমিয়াম জর্জেট ড্রেস, কটন ডেইলি ড্রেস, থ্রি-পিস ও পাঞ্জাবি রয়েছে — আপনি কি নিজের জন্য নাকি উপহারের জন্য খুঁজছেন? 😊"` | **PRODUCTION VERIFIED** (Brain); External webhook send **BLOCKED — ENVIRONMENT REQUIRED** |

### 4.2 Full 9-Turn Live Sales Journey (Conv 575, Runs 939–947) + Real Bugs Caught & Fixed (Conv 576, Runs 948–950)
- **Turn 1 (Run 939):** Captured `budget=1500`, `product_preference=ড্রেস`, `design_style=জর্জেট`, `color=কালো`, `size=M`, `intended_use=উপহার`; recommended budget-matching Product 89 (`১২৫০ টাকা`) — **PASS**.
- **Turn 2 (Run 940):** `"ডিজাইন পছন্দ হয়নি, অন্য ডিজাইন দেখান"` → **ZERO false handoff**, Product 89 added to `rejected_product_ids`, retained `budget=1500`, offered Product 48 (`Sitara 3-Piece Lawn`, `১২০০ টাকা`) — **PASS**.
- **Turn 4 (Run 942):** `"লাল সিল্ক গাউন ড্রেস আছে?"` (OOS Product 90) → honestly stated `"দুঃখিত, লাল সিল্ক গাউন ড্রেসটি বর্তমানে স্টকে নেই"` + suggested verified in-stock alternative — **PASS**.
- **Turns 7–9 (Runs 945–947):**
  - Shorter corrected address (`গ্রাম: মিরপুর ১০, থানা: মিরপুর, জেলা: ঢাকা`) + new phone (`01899887766`) cleanly overwrote longer stale address (`বসুন্ধরা আবাসিক এলাকা ব্লক সি`) & old phone (`01755001122`) on `Conversation` and open `ai_order_draft`!
  - `"হ্যাঁ কনফার্ম করেন"` created real test order **`ORD-2701-0016` (`order_id = 2165`)** under Business 12, `commerce_state = ORDERED`, `sales_stage = post_order`.
  - `"অর্ডারটা ক্যানসেল করে দিন"` executed real 30-min backend cancellation (`UpdateOrderDetailsTool:order_cancelled`), `final_order_status = Cancelled`, `stock_after = 15`, `reserved_after = 0` — **PASS**.

### 4.3 Three Live-Discovered Bugs Fixed & Re-Verified on Production (`7dc10ad`, Conv 576, Runs 948–950)
1. **Run 943 (`below_negotiation_floor:1200<2210`):** Recommending a verified cheaper alternative product during a `QuoteNegotiationTool` turn tripped floor guard → **Fixed in `ReplyValidator.php`** (exempt verified prices of other products from `SearchProductsTool`/`GetProductDetailsTool`) → **Re-verified on Run 949** (`validator_passed=true`, replied cleanly with `১২৫০` BDT alternative, zero handoff!).
2. **Run 944 (`ProductResolver` missed `[AI-TEST]`-prefixed product in long order sentence):** → **Fixed in `ProductResolver.php`** (strip optional leading `[TAG]` prefix during name scoring) → **Re-verified on Run 950** (`resolved_product_id = 89`, `draft_product_ids = [89]`, `1250 + 60 = 1310 BDT`, `validator_passed=true`!).
3. **Run 941 (`compare` turn missed 2200 BDT Product 88 due to old 1500 budget filter):** → **Fixed in `AiPipelineOrchestrator.php`** (prefetch named products on comparison turns ignoring old budget cap) → **Re-verified on Run 948** (compared BOTH `2200` BDT georgette dress and `1250` BDT cotton dress truthfully, `validator_passed=true`!).

---

## 5. Honest External-Channel Limitations (`BLOCKED — ENVIRONMENT REQUIRED`)

Business 12 (`[AI-TEST] Sitara Sim`) has **no connected external Facebook Page, Instagram account, TikTok account, or WhatsApp Cloud WABA** (`whats_app_accounts` = 0 platform-wide; `channel_connections` exists only on real seller Business 9). Per Section 15 safety rules, no external webhook or outbound message was sent through Business 9. Therefore:
- Unified Brain v2 intelligence, memory, isolation, tools, order creation, and cancellation across all 4 channel types: **PRODUCTION VERIFIED**.
- Live external third-party webhook/delivery round-trips on TikTok, Facebook Messenger, WhatsApp, and Instagram: **BLOCKED — ENVIRONMENT REQUIRED** (requires dedicated test channel credentials attached to Business 12).
