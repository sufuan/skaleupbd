# Section 25 — Dynamic Combo Quantity, Pricing & Order Creation 3,600 BDT Bug Fix Report

**প্রজেক্ট:** Scalenow Bd (`https://scalenowbd.com`, `/home/scalenow/skaleupbd`)  
**ব্রাঞ্চ:** `ui-redesign` (`origin/ui-redesign`)  
**তারিখ:** ১ জানুয়ারি ২০২৭ (Asia/Dhaka)

---

## ১. প্রোডাকশনে ঠিক কী ঘটছিল (বাস্তব লগ প্রমাণ)

সেলারে (`Sitara Fashion`, `Business #9`) প্রোডাক্ট `#16`-এর কনফিগারেশন সঠিকভাবেই সেট করা ছিল:
- **নাম:** `৩ পিস ১২০০ টাকা`
- **Price:** `1200.00` টাকা (`sale_type = combo`, `units_per_pack = 3.000`, `unit_label = পিস`, `ai_pack_meta.confirmed = true`)

তবুও লাইভ প্রোডাকশনের ৩টি বাস্তব কনভারসেশনে (`#293 / ORD-2612-0008`, `#400`, `#405`) AI অর্ডার নেওয়ার সময় ১,২০০ টাকা বললেও অর্ডার তৈরি বা আপডেট করার সময় **`qty = 3` (`3 × 1,200 = 3,600` টাকা + `150` ডেলিভারি = `3,750` টাকা)** করে দিচ্ছিল।

---

## ২. নিশ্চিতকৃত ৫টি Root Cause (কোড লোকেশন ও লাইভ প্রমাণসহ)

| # | Root Cause | কোড লোকেশন | বাস্তব লাইভ প্রমাণ |
|---|---|---|---|
| **১** | **`AiPipelineOrchestrator` কাঁচা LLM `entities['quantity'] = 3` ভাগ না করেই `GetProductDetailsTool`-এ পাঠাত** | `app/Services/Ai/Pipeline/AiPipelineOrchestrator.php` (লাইন ১১৯৫–১২৪৫) | **Conv `#400` (`Run #399` & `#400`):** কাস্টমার ভয়েস টাইপিংয়ে লেখে `"3 প্লিজ লাগবে আমার কম হলে কিন্তু আমি নেব না"` (`প্লিজ` = `পিস`-এর STT টাইপো)। `QuantityResolverService` `'none'` রিটার্ন করায় অর্কেস্ট্রেটর সরাসরি `$entities['quantity'] = 3` পাঠিয়ে `GetProductDetailsTool(qty=3)` -> **`3600 + 150 = 3750`** হিসাব করে। পরের টার্নে `"মোট কয় টাকা"` বললেও আগের `entities['quantity'] = 3` থেকে আবার `3750` বলে! |
| **২** | **`ReplyGenerator` কাস্টমারের আসল মেসেজের বদলে LLM-বানানো `normalized_text` পাস করছিল** | `app/Services/Ai/Pipeline/ReplyGenerator.php` (লাইন ১৮০ ও ২০৮) | **Conv `#293` (`ORD-2612-0008`, `Run #163`):** অর্ডার প্রথমে ঠিকই `qty = 1 (1,200 + 150 = 1,350)` তৈরি হয়েছিল। পরে কাস্টমার ৩টি কালার বলে: `"ভাইয়া গোলাপি রঙের মেরুন রঙের বেগুনি রং এর আনবেন তিনটা"`। `UnderstandingService` নিজের মতো `normalized_text`-এ `"তিনটি থ্রি-পিস বা কম্বো প্যাক"` শব্দ ঢুকিয়ে দেয়! `ReplyGenerator` ওই hallucinated `normalized_text` দিয়ে চেক করায় `UpdateOrderDetailsTool` `qty = 1` থেকে **`qty = 3 (3,600 + 150 = 3,750)`** করে দেয়! |
| **৩** | **`CreateOrderDraftTool` ও `UpdateOrderDetailsTool`-এ নিজস্ব কোনো Combo Quantity Guard ছিল না** | `app/Services/Ai/Tools/CreateOrderDraftTool.php`, `UpdateOrderDetailsTool.php` | **Conv `#405` (`Run #413`):** টার্ন ১-এ `"অর্ডার দিতে চাই"`, টার্ন ২-এ কাস্টমার শুধু নাম/ঠিকানা/ফোন দেয় (`"নাম সরিফ..."`)। টার্ন ২-এ কোনো সংখ্যা না থাকায় `ReplyGenerator`-এর গার্ড স্কিপ করে, এবং LLM প্রোডাক্টের নাম (`৩ পিস ১২০০ টাকা`) দেখে `CreateOrderDraftTool(items: [{product_id: 16, quantity: 3}])` পাঠায় -> AI `৩ সেট, ৩৬০০ + ১৫০ = ৩৭৫০ টাকা` বলে ফেলে! |
| **৪** | **`QuantityResolverService`-এ ভয়েস-টাইপিং পিস/কালার শব্দ (`প্লিজ`, `পিছ`, `কালার`) এবং নন-ওয়েট প্রোডাক্টে ভুল `কেজি` গার্ড ছিল না** | `app/Services/Ai/QuantityResolverService.php` | `"3 প্লিজ লাগবে"` এবং `"গোলাপি মেরুন বেগুনি তিনটা"` ও `"এক কেজি ১২০০ টাকা"` (ক্লথিং কম্বোতে ভয়েস টাইপো) হ্যান্ডেল হচ্ছিল না। |
| **৫** | **`PurchaseIntentClassifier` বাস্তব চেকআউট মেসেজকে `no_purchase_intent` বলে ব্লক করছিল** | `app/Services/Ai/PurchaseIntentClassifier.php` | Conv `#405`-এ `"অর্ডার দিতে চাই"` এবং Conv `#400`-এ শর্তসাপেক্ষ `"কম হলে কিন্তু আমি নেব না"` ভুলভাবে `no_purchase_intent` হয়ে `CreateOrderDraftTool` ব্লক করছিল, ফলে সার্ভার-প্রাইসড সামারি না পেয়ে LLM নিজের মতো `3 × 1200 = 3600` বলছিল। |

---

## ৩. স্থায়ী, Multi-Seller Generic সমাধান (কোনো হার্ডকোডিং ছাড়া)

সব লজিক প্রতিটি সেলারের নিজস্ব প্রোডাক্ট কনফিগারেশন (`sale_type`, `units_per_pack`, `unit_label`, `volume_discounts`, `stock_unit_mode`) থেকে ডাইনামিকভাবে চলে—কোনো `3` বা `1200` হার্ডকোড করা হয়নি:

1. **`QuantityResolverService::resolveOrderQuantityForConversation()` (নতুন কেন্দ্রীয় অথরিটেটিভ স্যানিটাইজার):**
   - `effectiveUnitsPerPack() <= 1` (সিঙ্গেল প্রোডাক্ট): কখনোই ভাগ করে না।
   - `effectiveUnitsPerPack() > 1` (২-পিস, ৩-পিস, ৫-পিস, ৬-পিস যেকোনো কম্বো/সেট/প্যাক):
     - সর্বদা কাস্টমারের **আসল কাঁচা ইনবাউন্ড মেসেজ** (টেক্সট বা ভয়েস ট্রান্সক্রিপ্ট; কখনোই LLM-বানানো `normalized_text` নয়!) দিয়ে রিজলভ করে।
     - বর্তমান টার্নে সংখ্যা না থাকলে (নাম/ঠিকানা/ফোন/কনফার্মেশন বা `"মোট কয় টাকা?"`) শেষ ৮টি কাঁচা কাস্টমার মেসেজ থেকে সর্বশেষ পরিমাণ রিজলভ করে।
     - পুরো কথোপকথনে কাস্টমার একাধিক সেট/কম্বো না চাইলে LLM-এর প্রোডাক্ট-টাইটেল থেকে অনুমান করা `qty > 1` (যেমন ৩-পিস কম্বোতে `qty = 3`, ৫-পিস কম্বোতে `qty = 5`) স্বয়ংক্রিয়ভাবে `order_qty = 1` করে দেয়।
     - অবিভাজ্য (যেমন `"৫টা জামা"`) বা অস্পষ্ট (যেমন `"২টা নিব"`) অনুরোধে অর্ডার ব্লক করে `quantity_clarification_needed` ও সঠিক বাংলা ক্ল্যারিফিকেশন ফেরত দেয়।
     - **Mixed-Cart Isolation (`isMultiItemCart: true`):** এক অর্ডারে একাধিক ভিন্ন প্রোডাক্ট থাকলে একটি প্রোডাক্টের পরিমাণ অন্য প্রোডাক্টের পরিমাণ নষ্ট করে না।
2. **৪টি স্তরে একযোগে প্রয়োগ:** `AiPipelineOrchestrator`, `ReplyGenerator`, `CreateOrderDraftTool`, এবং `UpdateOrderDetailsTool` — চার জায়গাতেই একই স্যানিটাইজার বাধ্যতামূলক করা হয়েছে।
3. **Structured Price ও Volume Discount Consistency:** `CreateOrderDraftTool`-এ `$product->effectiveUnitPriceForQty($qty)` এবং `$product->availableOrderUnits()` যুক্ত করা হয়েছে, যাতে AI সামারি এবং `OrderService` ডাটাবেস রেকর্ড ১০০% এক থাকে।
4. **Purchase Intent Accuracy:** `PurchaseIntentClassifier`-এ `"অর্ডার দিতে চাই"` / `"দিতে চাচ্ছি"` যোগ করা হয়েছে এবং শর্তসাপেক্ষ বাক্য (`"কম হলে নেব না"`, `"আগে আনলে নিতে পারব না"`) যাতে অর্ডার ব্লক না করে তা ঠিক করা হয়েছে।

---

## ৪. লাইভ প্রোডাকশন ভেরিফিকেশন ফলাফল (`Business #12`, কোনো রিয়েল কাস্টমার ডেটা স্পর্শ না করে)

| টেস্ট আইডি | পরীক্ষার বিষয় | স্ট্যাটাস | বাস্তব প্রমাণ |
|---|---|---|---|
| **BUG_REPLAY_405** | Conv `#405` রিপ্লে (`"অর্ডার দিতে চাই"` + নাম/ঠিকানা/ফোন + LLM `qty=3`) | **PASS** | `status = awaiting_confirmation`, `qty = 1`, `subtotal = 1200`, `pieces_per_unit = 3`, `total_physical_items = 3` |
| **BUG_REPLAY_400** | Conv `#400` রিপ্লে (`"3 প্লিজ লাগবে কম হলে নেব না"` + `"মোট কয় টাকা"`) | **PASS** | `has_valid_purchase_intent = true`, Turn 1 `order_qty = 1`, Turn 2 `order_qty = 1` (কখনোই `3` বা `3600` নয়) |
| **BUG_REPLAY_293** | Conv `#293` রিপ্লে (অর্ডার তৈরি ও ৩ কালার আপডেটে `UpdateOrderDetailsTool(qty=3)`) | **PASS** | DB `order_items.qty = 1`, `subtotal = 1200` অক্ষুণ্ণ (৩৬০০ হয়নি) |
| **E2E_6_GARMENTS_DB_ORDER** | Section 25.21 লাইভ DB অর্ডার: `"আমি ছয়টা জামা নিব"` (LLM `qty=6`) | **PASS** | DB `order_items.qty = 2` (`6` নয়!), `unit_price = 1200`, `subtotal = 2400` |
| **MATRIX_19_CASES** | ৩-পিস কম্বো, সিঙ্গেল প্রোডাক্ট, ২/৫/৬-পিস কম্বো, ভলিউম ডিসকাউন্ট, আংশিক (`৫টা`), অস্পষ্ট (`২টা`), কোয়ান্টিটি পরিবর্তন | **PASS (19/19)** | `0 failures` |
| **MIXED_CART_ORDER** | ২×৩-পিস কম্বো (`২৪০০`) + ১×সিঙ্গেল (`৭০০`) + ২×২-পিস সেট (`১৬০০`) | **PASS** | `subtotal = 4700`, একক ডেলিভারি চার্জ, প্রতিটি লাইনের `pieces_per_unit` ও `total_physical_items` নির্ভুল |
| **PARTIAL_COMBO_BLOCKED** | `"আমি পাঁচটা জামা নেব"` (৩-পিস কম্বোতে অর্ডার কনফার্ম চেষ্টা) | **PASS** | `status = quantity_clarification_needed`, `reason = not_divisible` — আন্দাজে দাম বানায়নি |

---

## ৫. পরিবর্তিত ফাইল ও ডিপ্লয়মেন্ট নোট

- `app/Services/Ai/QuantityResolverService.php`
- `app/Services/Ai/PurchaseIntentClassifier.php`
- `app/Services/Ai/Pipeline/AiPipelineOrchestrator.php`
- `app/Services/Ai/Pipeline/ReplyGenerator.php`
- `app/Services/Ai/Tools/CreateOrderDraftTool.php`
- `app/Services/Ai/Tools/UpdateOrderDetailsTool.php`

> **গুরুত্বপূর্ণ নোট (বিদ্যমান অর্ডার):** গতকালের (`2026-12-31 12:54`) তৈরি হওয়া বাস্তব কাস্টমার অর্ডার **`ORD-2612-0008`** (`Sitara Fashion`, `qty = 3`, `grand_total = 3750`) নিরাপত্তার কারণে আমরা অটোমেটিক পরিবর্তন করিনি—প্রয়োজনে সেলার প্যানেল থেকে সেটি `qty = 1` (`1,350` টাকা) করে নিতে পারবেন।
