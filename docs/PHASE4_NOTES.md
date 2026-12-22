# Scalenow Bd — Phase 4 Technical Notes (Part A Root Causes & Provider Facts)

- **Date:** 2026-12-22
- **Branch:** `ui-redesign`
- **Scope:** Root-cause analysis for the 8 Phase 3 shadow-test errors on Demo Shop (Catalog: `Cotton Panjabi` ids 1 & 2, `Silk` id 3), plus verified Zernio/Meta post-DM & interactive-message protocol specs.

---

## 1. Exact Root Causes of the 8 Phase 3 Shadow-Test Errors

### Root Cause 0 — Why `discussed_product_ids` Stayed Stuck on Silk (`id = 3`) in ALL 8 Cases
1. **`app/Services/Ai/Pipeline/HybridRetriever.php:276-318` (`collectDiscussedProductIds`)**:
   Unconditionally pulled `$conversation->product_id` (previously set to Silk `id = 3` by legacy `RuleBrainService` or an earlier turn) AND `conversation_summaries.products_discussed` (also carrying stale `id = 3`) into `$discussedProductIds` BEFORE checking whether the current message explicitly named another product.
2. **`app/Services/Ai/Pipeline/HybridRetriever.php:156-180` & `:325-351` (`findExactProductMatches`)**:
   - `findExactProductMatches()` ONLY checked `sku`, `barcode`, and `aliases` via raw `str_contains` — it NEVER checked `products.name`, NEVER normalized Bangla/Banglish spellings, and had zero typo tolerance (`"panjbi"`, `"পাঞ্জাবি"`, `"cotton panjabi"` all missed `$exactProductIds`).
   - `usort()` sorted `$b['priority'] <=> $a['priority']` ahead of relevance score, where `$priority = in_array(source_id, $priorityProductIds)`. Because Silk `id = 3` sat in `$discussedProductIds` while Cotton Panjabi `id = 1, 2` missed `$exactProductIds`, Silk stayed pinned at index 0 on every turn.
3. **`app/Services/Ai/Pipeline/AiPipelineOrchestrator.php:372-399` (`executeReadOnlyTools`)**:
   - Prepended `$retrieval['discussed_product_ids']` (stale Silk `id = 3`) at the front of `$productIds`.
   - Checked `if ($productIds === [] && $productRefs !== [])` (`:387`) — because `$productIds` was already `[3]`, `SearchProductsTool` was **completely skipped**, and `GetProductDetailsTool` / `CheckStockTool` always ran on Silk (`id = 3`).
4. **`app/Services/Ai/Pipeline/UnderstandingService.php:196-286` & `prompts/understanding/v2.md`**:
   - There was NO deterministic `ProductResolver` in PHP. The prompt told the LLM to leave `product_id = null` unless a verified `product_id=...` appeared in context, while the LLM still output `confidence = 0.95-1.0`. Model confidence alone was therefore meaningless for product grounding.

---

### Per-Case Root Cause Breakdown

| # | Message / Input | Shadow-Test Error | Exact Root Cause (`file:line`) | Part A Fix |
|---|---|---|---|---|
| **1** | `"কটন পাঞ্জাবির দাম কত?"` | `language = banglish` (wrong, must be `bn`); `product_id` empty; stuck on Silk | `UnderstandingService.php:205-208` trusted raw LLM `language` without Bangla script-ratio check; no deterministic `ProductResolver` to match Bangla `"কটন পাঞ্জাবি"` against `Cotton Panjabi` (ids 1 & 2) and override Silk focus. | `LanguageDetector` (`bn` via Unicode `U+0980–U+09FF` ratio) + `ProductResolver` (explicit Bangla/Banglish match overrides focus; 2 close Cotton Panjabi matches -> `product_id = null` + `needs_clarification` with candidates `[1, 2]`). |
| **2** | `"vai panjabi ta ki available ache?"` | `product_id` empty; stuck on Silk | No deterministic `ProductResolver`; `findExactProductMatches()` (`HybridRetriever.php:325-351`) never matched product `name` (`Cotton Panjabi`) or Banglish `"panjabi"` with suffix `"ta"`. | `ProductResolver` matches `"panjabi"` -> candidates `[1, 2]`, overrides Silk focus, emits `needs_clarification` when 2 Cotton Panjabi SKUs tie closely (or resolves single product if unambiguous). |
| **3** | `"What is the price of cotton panjabi?"` | `product_id` empty; stuck on Silk | Same as #2: English product name `"cotton panjabi"` never matched in `findExactProductMatches()`, while stale `conversation.product_id = 3` dominated. | `ProductResolver` matches normalized `"cotton panjabi"` -> overrides Silk focus; validator drops any LLM `product_id` outside resolver candidates. |
| **4** | `"cotton panjbi dam kto"` | Invented `entities.color = "blue"` | `UnderstandingService.php:247-252` accepted all LLM `entities` without verifying verbatim customer evidence; `"panjbi"` typo missed exact match. | `EntityEvidenceVerifier` requires verbatim quote in a customer message of this conversation (drops `"blue"`); `ProductResolver` trigram/Levenshtein tolerance matches `"panjbi"` -> `Cotton Panjabi`. |
| **5** | `"dam?"` | `language = en` (wrong, must be `banglish`); `product_id` empty | `UnderstandingService.php:205-208` trusted LLM label on short 3-letter Latin token `"dam?"`; focus product only applied if recent and valid. | `LanguageDetector` + maintained `config/ai_banglish_lexicon.php` classifies `"dam?"` deterministically as `banglish`. `ProductResolver` uses recent conversation focus ONLY when the message names no product; if no recent focus -> `needs_clarification`. |
| **6** | Voice message | Not transcribed | **Two bugs:** (a) `RoutedLLMClient.php:58-61` routed `transcribeAudio()` through `describeImage()` (`vision_model` instead of `light_model`!), and `GeminiClient::multimodal()` (`:76-127`) failed if `vision_model` was unset/incompatible or received `video/mp4` / `application/octet-stream` from `.mp4`/`.m4a`/`.aac` Messenger audio; (b) `MessageNormalizer.php:30-36, 105-127, 242-286` had a narrow media host allowlist, defaulted unknown audio to `.ogg`, did NOT try `light_model` fallback, and did NOT store `transcript_status = 'failed'` + reason + `voice_transcription_failed` risk flag. | Route `transcribeAudio()` through `light` model slot first (fallback `light_fallback`, then `vision`), normalize audio MIME types (`audio/ogg`, `audio/mp4`, `audio/aac`, `audio/mpeg`, `audio/wav`, `audio/webm`; map `video/mp4` voice clips -> `audio/mp4`), broaden verified CDN hosts, support authenticated WhatsApp/Zernio fetches, and on failure persist `meta.transcript_status = 'failed'`, `meta.transcript_error`, placeholder text, and `voice_transcription_failed` risk flag. |
| **7** | Product photo | No product recognized | **Three bugs:** (a) `ImageMatchService.php:85-96` (`seedProductHashes`) exits early if ANY 1 hash row exists for the shop, so newly added products are NEVER hashed; (b) `ImageMatchService::hashOf()` (`:63-70`) fails when `products.image` has a leading `/storage/` prefix; (c) `MessageNormalizer::analyzeImage()` (`:327-388`) did not pass the shop's product shortlist to vision when hash missed, nor emit `image_no_match` / `needs_clarification`. | Fix `ImageMatchService` to hash all missing product images & normalize `/storage/` paths; add `php artisan ai:backfill-image-hashes {--dry-run} {--business=}` (zero-cost local GD pHash backfill); on no confident match set `needs_clarification = true` (never guess); preserve `payment_proof` flag. |
| **8** | DM from a post, text `"eta ache?"` | Post / product not detected | (a) `ZernioWebhookProcessor.php:356-369` did not extract `message.attachments[0].title`, `payload.url`, `payload.post_id`, or `metadata.ad` / `metadata.post` / `referral`; (b) `MessageNormalizer::captureContextSources()` (`:425-489`) only checked `context_sources`, never checked `products.post_ids`, never parsed `story_fbid` / `posts/{id}` / `pfbid...` from shared post URLs, and never emitted a `post_unmapped` signal when a post ID had no product mapping. | Extract all documented Zernio & Meta post/ad/share fields, parse Facebook post IDs from shared URLs, resolve via `context_sources` AND `products.post_ids`, override stale focus with post context, and when unmapped record `post_unmapped` + `post_id` in `context_sources` & `ai_runs` so the reply asks and Phase 5 surfaces unmapped posts. |

---

## 2. Verified Zernio & Meta Post-DM Payload Fields (Documented — Not Guessed)

Verified from Meta Messenger Platform Webhooks docs and Zernio `docs.zernio.com` webhook docs:

1. **Click-to-Messenger Ads & Referral Links (`message.received` -> `metadata.referral`, or standalone `referral.received`, or Meta direct `entry[].messaging[].referral` / `postback.referral`):**
   - `referral.source` (e.g. `ADS`, `SHORTLINK`, `CUSTOMER_CHAT_PLUGIN`)
   - `referral.type` (`OPEN_THREAD`)
   - `referral.ref` (optional custom ref such as `product:12`)
   - `referral.ad_id` (present on Click-to-Messenger Ads)
   - `referral.ads_context_data.post_id` (post ID of the promoted post / ad creative)
   - `referral.ads_context_data.ad_title`, `photo_url`, `video_url`, `product_id`
   - WhatsApp Click-to-Ads: `metadata.ad` / `metadata.referral` (`ctwa_clid`, `source_id`, `source_url`)
2. **Customer Shares an Organic Post into DM (`message.attachments[]`):**
   - `type`: `share` or `post` (or `story_reply` / `story_mention`)
   - `url` (Zernio) / `payload.url` (Meta): e.g. `https://www.facebook.com/permalink.php?story_fbid=<ID>&id=<PAGE_ID>` or `https://www.facebook.com/<page>/posts/<pfbid_or_numeric_id>`
   - `title` (Zernio/Meta) / `payload.title`: post title or text snippet
   - `payload.post_id` (when provided)
3. **Important Meta Platform Limitation (Documented Explicitly):**
   - When a customer taps an **organic Facebook Page post's "Send Message" button** WITHOUT a Click-to-Messenger Ad (`ad_id`) and WITHOUT a `m.me?ref=...` parameter, Meta **does NOT always include `referral.ads_context_data.post_id` or a `share` attachment** in the webhook payload — in many mobile Facebook app versions, Meta opens a plain DM with only the customer's text (`"eta ache?"`) and zero post identifier.
   - Therefore:
     - Whenever Meta/Zernio **does** deliver `referral.ads_context_data.post_id`, `referral.ad_id`, `referral.ref`, or a `share`/`post` attachment URL, we extract the `post_id`, match `products.post_ids` / `context_sources`, and if unmapped emit `post_unmapped` with `post_id`!
     - Whenever Meta/Zernio delivers **no** post identifier at all on `"eta ache?"`, our deterministic `ProductResolver` treats it as an ungrounded demonstrative pronoun with no explicit product and no post context -> if there is no recent focus (or the focus is stale), it sets `product_id = null` and `needs_clarification = true` so the reply politely asks which product (never silently guessing Silk!).

---

## 3. Verified Zernio Interactive Message Limits (For Part B2)

From `docs.zernio.com` v2 Messages docs:
- **`quickReplies`** and **`buttons`** are mutually exclusive on a single outbound message.
- **Quick Replies (`quickReplies`):** max **13** chips on Facebook Messenger / Instagram (note: Instagram does not render chips in the Message Requests folder).
- **Inline Buttons (`buttons`):** **1 to 3** buttons inside a bubble.
- **Instagram Private Replies to Non-Followers:** Meta may return non-retryable code 2 / subcode `1545133` for buttons/cards; fall back to plain text.
- **WhatsApp:** plain text + up to 3 quick reply buttons (interactive reply buttons) inside the 24h window; outside 24h requires an approved template.
