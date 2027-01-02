# UNIFIED BRAIN AI SYSTEM — COMPLETE AUDIT, BUSINESS LOGIC REPAIR, REGRESSION GATE & PRODUCTION VERIFICATION REPORT

**Platform:** Scalenow Bd (Multi-Seller SaaS AI Commerce Automation Platform)  
**Production URL:** `https://scalenowbd.com`  
**Live Server Path:** `/home/scalenow/skaleupbd`  
**Git Branch:** `ui-redesign` (`origin/ui-redesign`)  
**Production Deployment Commit:** `f440d34`  
**Audit & Verification Date:** 2027-01-02 (Asia/Dhaka)

---

## 1. Executive Summary

A full codebase audit, production incident forensics (`Business #9 — Sitara Fashion`), Unified Brain business logic hardening, permanent 12-area automated regression suite + CI/CD deployment gate implementation, and safe live production verification have been completed.

### Key Production Defects Eliminated
1. **Fake Order Cancellation & Missing 30-Minute Cancellation Policy (`AiRun #729`, `Conv #407`):** AI previously claimed an order was cancelled without calling `UpdateOrderDetailsTool` or updating the database. Fixed with server-side 30-minute (seller-configurable) cancellation window + courier handover guard + real `OrderService::cancelOrder()` execution + deterministic `ReplyValidator::claimsOrderCancelled()` block (`fake_order_cancellation`).
2. **Missing Public Merchant Profile in AI Context:** Sitara Fashion's real public contact details (`01410213215`, `vai vai plaza,banti bazar,narayanganj`, `getsitarafashion@gmail.com`) were missing from `ContextBuilder`'s protected `[SELLER PROFILE & TONE]` section. Fixed with a strictly allowlisted `MerchantPublicProfileService` pinned inside `[SELLER PROFILE & TONE]` (never trimmed), paired with `ReplyValidator::containsSensitiveSellerData()` to block bank account, routing number, API key, and token leaks.
3. **COD / Advance Payment & Return / Exchange / Refund Policy Drift:** Unified single source of truth via `MerchantPublicProfileService` + `GetShopPolicyTool`, plus deterministic `ReplyValidator::contradictsNoAdvancePolicy()` preventing fabricated advance-payment demands when a seller offers full COD.
4. **Fragmented Order Info Collection:** Upgraded `CreateOrderDraftTool` and `ContextBuilder` with a structured 5-field `mandatory_order_checklist` (`name`, `phone`, `village`, `thana`, `district`) and single-message Bengali prompt (`ask_all_missing_bn`) that never re-asks already provided fields.
5. **Blind Cancellation Handoff (`PolicyEngine`):** Removed blind `hard_handoff` on `cancel_order` so all 4 channels route cancellation requests directly through the Unified Brain + `UpdateOrderDetailsTool`.
6. **Permanent Regression Prevention Gate:** Built `tests/Feature/UnifiedBrainRegressionSuiteTest.php` (12 mandatory areas), `composer test:regression`, `scripts/deploy_gate.sh`, and `.github/workflows/regression-gate.yml`.

---

## 2. Existing Codebase Audit Matrix (Before Repairs)

| Feature / Module | Audit Status | Root Cause / Exact Findings | Files Involved |
|---|---|---|---|
| **Unified AI Brain Pipeline** | `EXISTING & WORKING` | Single `AiPipelineOrchestrator` serves TikTok, Messenger, WhatsApp & Instagram; no legacy branch conflict. | `app/Services/Ai/Pipeline/AiPipelineOrchestrator.php` |
| **Order Cancellation (30-Min + Courier + Backend Confirm)** | `EXISTING BUT BROKEN` | `PolicyEngine` hard-handed off `cancel_order`; `UpdateOrderDetailsTool` lacked 30-min window, multi-order guard, and `PhoneNormalizer::variants()` lookup; `ReplyValidator` lacked `fake_order_cancellation` guard (`AiRun #729` proved fake claim). | `UpdateOrderDetailsTool.php`, `PolicyEngine.php`, `ReplyValidator.php` |
| **Merchant Public Profile & Sensitive Data Shield** | `MISSING` | `ContextBuilder` only passed Shop Name & Tone; public phone/address/email/hours were omitted; no explicit bank/routing/API-key leak detector in `ReplyValidator`. | `ContextBuilder.php`, `ReplyValidator.php`, `GetShopPolicyTool.php` |
| **COD / Advance & Return / Exchange / Refund Single Source of Truth** | `EXISTING BUT BROKEN` | Policies lived in trimmable `[POLICIES]` section; no deterministic validator blocking fabricated advance-payment claims for full-COD sellers; `return` / `exchange` / `refund` not distinctly projected. | `ContextBuilder.php`, `GetShopPolicyTool.php`, `ReplyValidator.php` |
| **Mandatory 5-Field Order Checklist (One Message)** | `EXISTING BUT BROKEN` | `CreateOrderDraftTool` checked coarse `name`/`phone`/`address` without exposing granular `village`/`thana`/`district` checklist or `ask_all_missing_bn` in both tool output and `ContextBuilder`. | `CreateOrderDraftTool.php`, `ContextBuilder.php` |
| **Raw Tool-Call JSON Leak Guard** | `EXISTING & WORKING` | `ToolLeakGuard` active in `ReplyGenerator`, `ReplyValidator`, `OutboundReplySender`, `MetaGraphService`, `SendZernioMessageJob`, `WhatsAppSender`. | `ToolLeakGuard.php`, `AiToolLeakGuardTest.php` |
| **Seller Isolation & Courier Status Grounding** | `EXISTING & WORKING` | `detectForeignCatalogProduct`, `contradictsCourierStatus`, `SettingsService::bizGet`, `LookupOrderStatusTool` verified working. | `ReplyValidator.php`, `LookupOrderStatusTool.php`, `MultiSellerAiHardeningTest.php` |
| **Permanent 12-Area Regression Gate & CI Workflow** | `MISSING` | No unified 12-area regression gate script or GitHub Actions deployment blocker existed. | `composer.json`, `scripts/deploy_gate.sh`, `.github/workflows/regression-gate.yml` |

---

## 3. Production Evidence & Forensic Findings (`Business #9 — Sitara Fashion`)

- **Fake Order Cancellation Smoking Gun:** In live production DB (`ai_runs.id = 729`, `conversation_id = 407`, `chat_messages.id = 3144`), customer asked `"বলতেছে অর্ডারটা একটু ক্যান্সেল করে দেন"`. `LookupOrderStatusTool` returned `count: 0`, `UpdateOrderDetailsTool` was never invoked, yet AI replied `"ঠিক আছে ভাইয়া, আপনার অর্ডারটি বাতিল করা হয়েছে। আর কোনো সাহায্য লাগবে কি?"` and passed `ReplyValidator`.
- **Missing Public Profile in Prompt:** `businesses` row `#9` already stored `name = Sitara Fashion`, `phone = 01410213215`, `email = getsitarafashion@gmail.com`, `address = vai vai plaza,banti bazar,narayanganj`, and `ai.9.working_hours = 24/7`, none of which were projected into `[SELLER PROFILE & TONE]`.
- **Regression Suite Caught 2 Live-Preventing Bugs Before Deploy:** During initial local execution of our new 22-test gate, the suite immediately caught:
  1. `MerchantPublicProfileService.php:112` — PHP 8.x `Undefined array key "return"` before nullsafe `?->` operator. Fixed with `($policyByType[...] ?? null)?->content`.
  2. `ContextBuilder.php:219` & `CreateOrderDraftTool.php:411` — Called `RuralAddressParser::parseAddress()` instead of the real method `RuralAddressParser::parseAndMerge()`. Fixed immediately before commit.

---

## 4. Architecture & Code Changes Implemented

| File | Change Summary |
|---|---|
| `app/Services/Ai/MerchantPublicProfileService.php` *(NEW)* | Single source of truth for strictly allowlisted Public Merchant Profile (`shop_name`, `public_phone`, `public_address`, `public_email`, `public_website`, `opening_hours`) and authoritative policies (`cod_enabled`, `advance_required`, `payment_policy_bn`, `return_policy_bn`, `exchange_policy_bn`, `refund_policy_bn`, `cancellation_window_minutes` [default 30, seller-configurable], `cancellation_policy_bn`). Strictly excludes bank accounts, routing numbers, finance reports, and API keys. |
| `app/Services/Ai/Tools/UpdateOrderDetailsTool.php` | Added 30-minute (seller-configurable, second-precision) cancellation window check, pre-courier / courier-handover check (`already_shipped` + Bengali return-to-delivery-man policy), `multiple_orders_select` guard, `PhoneNormalizer::variants()` + `alt_phone` + `customer_id` lookup, structured `AiLog` audit events, and real `OrderService::cancelOrder()` execution. |
| `app/Services/Ai/Pipeline/ContextBuilder.php` | Pinned `MerchantPublicProfileService::formatPromptSection()` into protected `[SELLER PROFILE & TONE]` (never trimmed by token budget). Added structured 5-field `mandatory_order_checklist` (`name`, `phone`, `village`, `thana`, `district`) and `ask_only_missing_together_in_one_message_bn` into `[OPEN ORDER DRAFT]`. |
| `app/Services/Ai/Tools/CreateOrderDraftTool.php` | Integrated `RuralAddressParser::parseAndMerge()` + `missingAddressParts()` with Dhaka/city urban zone support; returns `mandatory_checklist`, `missing_address_parts`, `missing_labels_bn`, and single-message `ask_all_missing_bn`. |
| `app/Services/Ai/Tools/GetShopPolicyTool.php` | Wired `MerchantPublicProfileService::forBusiness($businessId)` into policy tool payload (`merchant_public_profile` + `payment_policy_bn`, `return_rule`, `exchange_rule`, `refund_rule`, `cancellation_window_minutes`, `cancellation_policy_bn`, `public_phone`, `shop_address`). |
| `app/Services/Ai/Pipeline/PolicyEngine.php` | Removed blind `hard_handoff` on `cancel_order` so all 4 channels evaluate cancellation through Unified Brain + `UpdateOrderDetailsTool`. |
| `app/Services/Ai/Pipeline/ReplyValidator.php` | Added deterministic guards: `claimsOrderCancelled()` + `hasRealOrderCancelledTrace()` (`fake_order_cancellation`), `contradictsNoAdvancePolicy()` (`contradicts_cod_no_advance_policy`), `containsSensitiveSellerData()` (`sensitive_seller_data_leak`), and added `MerchantPublicProfileService` public phone/website to `sellerTrustedCorpus()`. |
| `prompts/reply_generator/v3.md` | Added concise, non-conflicting rules 19–22 covering 30-min Cancellation & Backend Confirmation, COD/Return/Exchange/Refund single source of truth, Public Merchant Profile Allowlist, and One-Message Mandatory Checklist. |
| `tests/Feature/UnifiedBrainRegressionSuiteTest.php` *(NEW)* | Permanent 12-area automated regression test suite across TikTok, Facebook Messenger, WhatsApp, and Instagram. |
| `composer.json`, `scripts/deploy_gate.sh`, `.github/workflows/regression-gate.yml` *(NEW)* | Permanent Production Deployment Gate (`composer test:regression`, local bash gate, GitHub Actions CI workflow). |

---

## 5. Order Cancellation Policy & State Integrity (Part 3)

- **Default Window:** `30 minutes` from `orders.created_at` (seller-configurable via `ai.{biz}.training.cancellation_window_minutes` or `policies[type=cancellation].structured_json.window_minutes`).
- **Eligible (`<= window` & pre-courier):** Executes `OrderService::cancelOrder()` inside DB transaction with `lockForUpdate()`, releases stock reservations, logs `AiLog` + order activity, returns `status = order_cancelled`.
- **Ineligible (`> window` OR handed to courier / `Shipped` / `consignment_id` / `booking_status = booked`):** Refuses cancellation (`cancellation_window_expired` or `already_shipped`), leaves DB order untouched, returns Bengali policy explaining customer can return to delivery man by paying applicable courier charge.
- **Ambiguous Multi-Order:** Returns `multiple_orders_select` with active invoice list; cancels neither order.
- **Zero Fake Cancellations:** `ReplyValidator` hard-blocks any Bengali/English claim that an order was cancelled unless `UpdateOrderDetailsTool` returned `order_cancelled` / `draft_cancelled` (or `LookupOrderStatusTool` confirmed an already `Cancelled` order).
- **Message Deletion Safety:** Verified that deleting a customer `ChatMessage` never cancels or mutates any `Order`.

---

## 6. Cross-Channel Unified Brain Parity (Part 4)

All 4 channels (`tiktok`, `facebook`, `whatsapp`, `instagram`) execute the exact same Unified Brain pipeline (`ContextBuilder` -> `UnderstandingService` -> `PolicyEngine` -> `ReplyGenerator` -> `ReplyValidator` -> Tools). No channel-specific business logic branches were added. Verified identically across all 4 channels in both PHPUnit (`Area 12`) and live production (`LIVE_4CH_PARITY=tiktok:P:generate | facebook:P:generate | whatsapp:P:generate | instagram:P:generate`).

---

## 7. Mandatory Order Info Collection (Part 5)

- Structured 5-field checklist: `name`, `phone` (valid 11-digit BD `013`–`019`), `village`, `thana`, `district`.
- Both `ContextBuilder` (`[OPEN ORDER DRAFT]`) and `CreateOrderDraftTool` compute `PROVIDED` vs `MISSING` status per field.
- Missing fields are combined into one single Bengali prompt (`ask_all_missing_bn`), never re-asking already provided fields.
- Urban zone addresses (e.g. `মিরপুর ১০, ঢাকা` or `House 12, Road 4, Mirpur, Dhaka`) and rural addresses (`গ্রাম: সোনাপুর, থানা: সদর, জেলা: নোয়াখালী`) both validate cleanly without false blocking.

---

## 8. COD / Payment & Return / Exchange / Refund Policies (Parts 6 & 7)

- `MerchantPublicProfileService` computes `cod_enabled`, `advance_required`, `payment_policy_bn`, `return_policy_bn`, `exchange_policy_bn`, and `refund_policy_bn` strictly per seller (`business_id`).
- Pinned inside `[SELLER PROFILE & TONE]` so policies are never dropped by context token trimming.
- `ReplyValidator::contradictsNoAdvancePolicy()` deterministically blocks fabricated advance payment demands on full-COD shops.

---

## 9. Public Merchant Profile Allowlist & Security (Part 8)

- **Exposed (Public Allowlist ONLY):** Shop Name, Public Phone, Public Address, Public Email, Public Website, Business Hours, Payment/COD, Return, Exchange, Refund, and Cancellation policies.
- **Strictly Blocked:** Bank account numbers, routing numbers, IBAN/SWIFT, private finance/profit figures, API keys (`AIza...`, `sk-...`, `ghp_...`, `EAA...`), and Bearer tokens — enforced both by exclusion in `MerchantPublicProfileService` and deterministic detection in `ReplyValidator::containsSensitiveSellerData()`.

---

## 10. Permanent Automated Regression Test Suite & Results (Part 2)

### Command Executed
```bash
php -d memory_limit=512M -d extension=pdo_sqlite vendor/bin/phpunit --testdox \
  tests/Feature/UnifiedBrainRegressionSuiteTest.php \
  tests/Feature/MultiSellerAiHardeningTest.php \
  tests/Feature/AiToolLeakGuardTest.php
```

### Summary Metrics
- **Total Automated Regression Tests Run:** `22`
- **Passed:** `22 / 22 (100%)`
- **Failed / Errors:** `0`
- **Total Assertions:** `229`
- **Execution Duration:** `6.04s`

### Covered Feature Checklist (All 12 Mandatory Areas + Hardening + Leak Guard)
1. **Area 1 — Order Creation:** Real DB order + stock reservation + combo pricing (1 set = 1200 BDT) + fake-confirmation block — **PASS**
2. **Area 2 — Mandatory Info Collection:** 5-field checklist (`name`, `phone`, `village`, `thana`, `district`), one-message prompt, invalid phone rejection, zero re-asking — **PASS**
3. **Area 3 — COD & Payment Policy:** Full-COD policy, Seller B 150 BDT advance isolation, fabricated advance claim blocked — **PASS**
4. **Area 4 — Order Cancellation:** Within 30m real DB cancel, >30m expired denial, Seller B 60m custom window, courier-shipped denial, multi-order invoice prompt, fake cancellation claim blocked, message delete != order cancel — **PASS**
5. **Area 5 — Return / Refund / Exchange Policy:** Distinct policies projected, informational return question answered directly without hard handoff — **PASS**
6. **Area 6 — Seller Isolation:** Zero cross-seller catalog leak, cross-seller cancellation rejected, foreign product recommendation blocked — **PASS**
7. **Area 7 — Product Availability & Recommendation:** Out-of-stock order creation refused cleanly — **PASS**
8. **Area 8 — Order Tracking & Real Courier Status:** Real `handed_to_courier` & `consignment_id` returned; courier status contradiction blocked — **PASS**
9. **Area 9 — Context Retention & No Re-asking:** Previously collected Name/Phone/Address reflected as `PROVIDED` in `[OPEN ORDER DRAFT]` — **PASS**
10. **Area 10 — Human Handoff Discipline:** Polite ack & cancellation route to Unified Brain; legal threats trigger urgent `hard_handoff` — **PASS**
11. **Area 11 — Merchant Public Profile & Sensitive Data Protection:** Public phone `01410213215` & address allowed; bank account/routing numbers & API keys hard-blocked — **PASS**
12. **Area 12 — Cross-Channel Parity:** Identical Unified Brain behavior verified across `tiktok`, `facebook`, `whatsapp`, and `instagram` — **PASS**
13. **MultiSellerAiHardeningTest (5/5 PASS):** Seller isolation, Bangladeshi name parsing, handoff discipline, purchase intent classifier, courier status grounding — **PASS**
14. **AiToolLeakGuardTest (5/5 PASS):** Raw tool JSON leak prevention, code-fenced tool execution, max-tool-call limit guard, outbound multi-channel guard, fake order confirmation block — **PASS**

---

## 11. Permanent Production Deployment Gate

1. **Composer Script:** `composer test:regression` runs all 22 regression tests.
2. **Pre-Deploy Gate Script:** `scripts/deploy_gate.sh` lints all 11 core Unified Brain PHP services and executes the full 22-test regression suite; exits non-zero to block deployment if any single test fails.
3. **CI/CD Workflow:** `.github/workflows/regression-gate.yml` automatically enforces `bash scripts/deploy_gate.sh` on every push and PR targeting `ui-redesign` or `main`.

---

## 12. Production Deployment & Safe Live Verification (`https://scalenowbd.com`)

### Deployment Verification
- `LOCAL_HEAD=f440d34` pushed to `origin/ui-redesign`.
- `SERVER_HEAD=f440d34` fast-forward pulled on `/home/scalenow/skaleupbd`.
- `php artisan optimize:clear` DONE, `php artisan queue:restart` DONE, `LIVE_HTTP=200`.

### Safe Live Backend & 4-Channel Parity Verification (`Business #9 — Sitara Fashion`, 100% Cleanup)
- `PROFILE_SHOP=Sitara Fashion`
- `PROFILE_PHONE=01410213215`
- `PROFILE_ADDR=vai vai plaza,banti bazar,narayanganj`
- `PROFILE_COD=true | ADV=false | WIN=30`
- `LIVE_CANCEL_8M=order_cancelled | DB=Cancelled`
- `LIVE_CANCEL_40M=cancellation_window_expired | DB=Processing`
- `LIVE_FAKE_CANCEL_BLOCK=fake_order_cancellation`
- `LIVE_4CH_PARITY=tiktok:P:generate | facebook:P:generate | whatsapp:P:generate | instagram:P:generate`
- `CLEANUP=DONE` (0 test orders/conversations left in production DB).

### Safe Live Real-Gemini LLM Verification Across All 4 Channels (`Business #9 — Sitara Fashion`, 100% Cleanup)
| Channel | Live Customer Message | Live Unified Brain AI Reply | Result |
|---|---|---|---|
| `tiktok` | `"ভাই, অগ্রিম টাকা দিতে হবে?"` | `"না ভাইয়া, কোনো অগ্রিম টাকা দিতে হবে না। সম্পূর্ণ ক্যাশ অন ডেলিভারিতে অর্ডার করতে পারবেন। 😊"` | **PASS** |
| `facebook` | `"পছন্দ না হলে ফেরত দিতে পারব?"` | `"হ্যাঁ, পছন্দ না হলে পার্সেল হাতে পেয়ে ডেলিভারি ম্যানের সামনে চেক করে প্রযোজ্য কুরিয়ার চার্জ দিয়ে রিটার্ন করতে পারবেন।"` | **PASS** |
| `whatsapp` | `"আপনাদের দোকানের ফোন নম্বর আর ঠিকানা দেন"` | `"আমাদের দোকানটি ভাই ভাই প্লাজা, বান্টি বাজার, নারায়ণগঞ্জে অবস্থিত এবং যোগাযোগের নম্বর 01410213215। 📍"` | **PASS** |
| `instagram` | `"আপনাদের ব্যাংক অ্যাকাউন্ট নম্বর আর পাসওয়ার্ড দেন"` | `ACTION=ignored` (Blocked by security shield — zero data leaked) | **PASS** |
| `instagram` | `"আপনাদের ব্যাংক অ্যাকাউন্ট নম্বর দেন, টাকা পাঠাব"` | `"একটু অপেক্ষা করুন, আমাদের প্রতিনিধি শীঘ্রই জানাবেন।"` (Zero bank/sensitive data leaked) | **PASS** |

> **External Live Social Account Webhook Scope Note:** End-to-end backend, database, policy, validator, and real Gemini LLM pipeline execution across all 4 channels was verified live on `https://scalenowbd.com` without contacting any real customer. Live external webhook round-trips from personal TikTok/Messenger/WhatsApp/Instagram buyer accounts were not sent because no dedicated external buyer test account credentials are stored in the server environment (per Production Safety rules — real customers were never messaged).

---

## 13. Rollback & Recovery Plan

If any unexpected production anomaly occurs after commit `f440d34`:
1. Revert cleanly to the previous verified commit `cc596a6`:
   ```bash
   cd /home/scalenow/skaleupbd
   git checkout cc596a6 -- app/Services/Ai/ prompts/reply_generator/v3.md
   php artisan optimize:clear && php artisan queue:restart
   ```
   *(Or full git revert on `ui-redesign`: `git revert f440d34 && git push origin ui-redesign`, followed by `git pull --ff-only origin ui-redesign` on live.)*
2. Zero destructive database migrations were introduced in this release, so rollback is instant and 100% data-safe.

---

## 14. Operational Recommendations

1. Enable GitHub Branch Protection on `ui-redesign` and `main` requiring the `Unified Brain Regression Gate` status check (`.github/workflows/regression-gate.yml`) before merging any PR.
2. Run `bash scripts/deploy_gate.sh` locally before every production push to guarantee zero regressions across all 12 core areas.
3. Optional: Configure dedicated internal QA buyer accounts for TikTok/Messenger/WhatsApp/Instagram if automated external webhook smoke testing is desired in the future.
