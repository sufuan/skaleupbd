# Scalenow Bd — Phase 3 Step 0 Technical Audit Notes

- **Date:** 2026-12-22
- **Branch:** `ui-redesign`
- **Scope:** AI-first core pipeline Steps 1–6 (**ANALYSIS ONLY — NO customer-facing sends**, `final_action='shadow'`, legacy shops stay 100% unchanged).

---

## 1. Existing Inbound Message Storage & Async Jobs (Exact `file:line`)

| Component | Exact Location | Verified Behavior |
|---|---|---|
| **`RuleBrainService::storeIncoming()`** | `app/Services/RuleBrainService.php:4695-4723` | Creates inbound `ChatMessage` (`direction='in'`, `sender='customer'`, `body`, `external_id`, `attachment_type/path/meta`, `meta.referral`), increments `conversations.unread_count`, updates `last_message_at`, notifies `StageService::noteInbound()` inside `try/catch`. **Ideal hook point** to dispatch `RunAiPipelineJob` ONLY when `seller_settings.ai_pipeline_mode` is `shadow` or `ai_first`, wrapped in `try/catch` so it can NEVER affect legacy intake or replies. |
| **`ProcessAiReplyJob`** | `app/Jobs/ProcessAiReplyJob.php:1-49` | `ShouldQueue, ShouldBeUnique` (`$uniqueFor = 180`, `uniqueId = (string) $conversationId`). Calls `RuleBrainService::processPending($conv)` -> `MetaGraphService::dispatch($reply)`. |
| **`ProcessMediaMessageJob`** | `app/Jobs/ProcessMediaMessageJob.php:1-239` | Downloads Meta CDN image (allowlisted hosts: `fbcdn.net`, `cdninstagram.com`, `whatsapp.net`) into `public` disk, runs caption product check (`explicitProductFor`), then `ImageMatchService::identify()`. Flags non-product images (payment proof/person/doc) with `needs_human = true` (`:111-116`). |
| **`ProcessVoiceMessageJob`** | `app/Jobs/ProcessVoiceMessageJob.php:1-142` | Downloads audio from Meta CDN (cap 16 MB), calls `AiTalkerService::transcribe()`, stores `meta['transcript']`, passes transcript to `RuleBrainService::handleIncoming()`. Failures set `needs_human = true` silently (`:55-68, 82-89`). |
| **`AiTalkerService::vision()` & `transcribe()`** | `app/Services/AiTalkerService.php:825-955` | `vision()` calls Gemini Interactions API (fallback `:generateContent`) using admin-configured `vision_model` + `vision_fallback`, logs `ai_usage_logs`. `transcribe()` calls Gemini `:generateContent` using `light_model` + `light_fallback`, logs `ai_usage_logs` (`task_type = 'voice'`). |
| **`ImageMatchService`** | `app/Services/ImageMatchService.php:1-177` | Computes 64-bit GD `dHash` (`:21-52`), compares against `product_image_hashes` (trusted `gallery` / `confirmed` rows only; Hamming distance `<= 8` with margin `>= 6` = `high`), falls back to `AiVisionService` shortlist (`:130-177`). |
| **`NegotiationService::quote()`** | `app/Services/NegotiationService.php:115-154` | Deterministic discount ladder (`config()` reads `ai.{biz}.negotiation`, defaults `max=15%`, `step=5%`, `free_delivery_min=1000`). **CRITICAL NOTE:** `NegotiationService::quote()` mutates and saves `$conversation->neg_step`, `$conversation->neg_offer`, and `state_data['floor_repeats']` (`:130-132, 146-148`)! Therefore, Phase 3's read-only `QuoteNegotiationTool` MUST pass a **detached/replicated in-memory `Conversation` clone** (or compute via `floor()`, `ladder()`, `nextOfferValue()` without calling `save()`) so Phase 3 shadow runs NEVER advance or persist negotiation state! |
| **`OrderService` (Server-side order & stock reservation)** | `app/Services/OrderService.php:73, 416, 790-808, 1135-1147` | Authoritative server-side order creation (`create()`), available stock formula = `(int) $row->stock_qty - (int) $row->reserved_qty` (`:416`), atomic `reserved_qty` increment/decrement + stock ledger rows (`:1135-1147`). **Untouched in Phase 3** (no order-creating tools built in Phase 3). |
| **`AiGuardService`** | `app/Services/AiGuardService.php:1-286` | `normalizeDigits()`, `extractFigures()`, `hasAnyNumber()`, `claimViolations()` (reused for normalization helpers; full validator is Phase 4). |
| **`products` & `product_variants`** | `database/migrations/000003`, `000008`, `000017`, `000078` | `products`: `price`, `offer_price`, `offer_starts_at`, `offer_ends_at`, `cost`, `stock_qty`, `reserved_qty`, `sku`, `barcode`, `aliases`, `short_description`, `long_description`, `shipping_note`, `warranty_policy`, `max_discount_pct`. `product_variants`: `name`, `sku`, `price`, `cost`, `stock_qty`, `reserved_qty`. Effective available stock = `max(0, stock_qty - reserved_qty)`. |
| **`knowledge_entries` & `ai_rules`** | `database/migrations/000010`, `000062`; `RuleBrainService.php:2015-2040` | `knowledge_entries(business_id, title, body)` — legacy `knowledgeFor()` searched **title words ONLY**, ignoring `body`! `ai_rules(business_id, name, trigger_type, match_text, action, reply_template, channel, active)` — seller rules/Q&A to be indexed (both title/name AND body/template!) into `knowledge_chunks`. |

---

## 2. Exact Webhook Referral / Ad / Post / Comment Context Fields (Verified — Not Guessed)

### Meta Direct Webhooks (`app/Http/Controllers/MetaWebhookController.php`)
- **Messenger referral (`:445-458`):** `$event['referral'] ?? ($event['postback']['referral'] ?? null)` containing:
  - `ref` (e.g. `product:123`), `source` (`ADS`, `SHORTLINK`, etc.), `type` (`OPEN_THREAD`), `ad_id`, `ads_context_data` (`ad_title`, `photo_url`, `video_url`, `post_id`, `product_id`).
- **Messenger attachments (`:396-429`):** `$message['attachments'][0]` -> `type` (`image`, `audio`, `video`, `file`, `location`, `share`, `story_mention`, `fallback`), `title`, `payload.url`, `payload.sticker_id`, `payload.coordinates.{lat, long}`. Also `$message['sticker_id']` and `$message['reply_to']['story']` (`id`, `url`) for story replies.
- **Feed comments (`:734-766`):** `$change['value']` -> `item='comment'`, `verb='add'`, `comment_id`, `post_id`, `message`, `from.{id, name}`.

### Zernio Webhooks (`docs/zernio_docs/webhooks_inbox_*.md` & `ZernioWebhookProcessor.php`)
- **`message.received`:**
  - `message.attachments[]`: `type` (`image`, `video`, `file`, `sticker`, `audio`, `share`, `location`), `url`, `mimeType`, `payload.voice` (boolean).
  - `metadata.referral`: exact Meta referral object forwarded verbatim (`ref`, `source`, `type`, `referer_uri`, `ad_id`, `ads_context_data.{ad_title, photo_url, video_url, post_id, product_id, flow_id}`).
  - `metadata.standby` (`bool`: true when another app owns conversation — MUST skip!), `metadata.interactiveType`, `metadata.interactiveId`.
- **`referral.received`** (standalone click without message): top-level `referral` (`ref`, `source`, `type`, `ad_id`, `ads_context_data.*`), `sender.id`, `conversation.id`, `account.accountId`, `profiles[].externalId`.
- **`comment.received`:** `comment.id`, `comment.platformPostId`, `comment.postId`, `comment.text`, `comment.author.{id, name, isOwnAccount}`, `comment.ad.{id, title, isDarkPost, promotionStatus}`, `post.{platformPostId, content, imageUrl, permalink}`.

---

## 3. MySQL FULLTEXT Verification for Bangla Script & Banglish (Finding & Recommendation)

- **Observed Environment:** Local Laragon binary is **MySQL 8.4.3** (cPanel hosting runs MySQL 8.0 / MariaDB 10.6+ with InnoDB `utf8mb4_unicode_ci`).
- **How InnoDB FULLTEXT behaves on Bangla (`U+0980–U+09FF`) vs Banglish (`a–z0–9`):**
  1. **`innodb_ft_min_token_size` default is `3`:** Short high-value F-commerce tokens (`xl`, `sm`, `tk`, `কত`, `দাম`, `নাই`, `রং`, `কম`, `হাঁ`, `না` — 2 characters!) are **silently dropped** from the InnoDB FULLTEXT index unless server `my.cnf` is modified (impossible on shared cPanel!).
  2. **Bangla combining vowel signs & virama (`া ি ী ু ূ ে ৈ ো ৌ ্`):** Standard InnoDB word parser splits or mis-tokenizes certain Unicode `Mn`/`Mc` combining marks depending on MySQL/MariaDB collation version, and has **zero Bengali stemming** (so `পাঞ্জাবি` vs `পাঞ্জাবির` vs `পাঞ্জাবিটা`, or `শাড়ি` vs `শাড়িটা` will NOT match in `NATURAL LANGUAGE MODE`!).
  3. **`ngram` parser (`WITH PARSER ngram`):** Primarily designed for CJK scripts (`ngram_token_size=2`); on Bangla Unicode with combining marks it splits mid-syllable across matras/hasanta, bloating index size and generating noisy false positives, AND requires `ALTER TABLE` + `ngram_token_size` server config.
- **Concrete Recommendation (Adopted in Phase 3 `HybridRetriever`):**
  - **Do NOT rely solely on MySQL `MATCH ... AGAINST` for Bangla!**
  - Use a **Dual-Path Lexical Signal** inside `HybridRetriever` (zero extra infrastructure, works identically on MySQL 8.x, MariaDB, and SQLite tests):
    1. **Normalized-Token Matching + Banglish/Bangla Canonical Expansion (`config/ai_banglish.php`):** Tokenize query & `knowledge_chunks.search_text` on Unicode whitespace/punctuation, normalize Bengali digits + repeated letters + common Bangla suffixes (`টা/টি/র/এর/গুলো`) and Banglish synonyms (`daam/dam/দাম -> price`, `panjabi/punjabi/পাঞ্জাবি -> panjabi`, `shari/saree/শাড়ি -> saree`), and compute TF/IDF-like token overlap + substring/prefix score across **both title AND body** per seller (typical shop has `10–500` chunks -> `<5ms` in PHP 8.4!).
    2. **MySQL `MATCH(search_text) AGAINST(... IN BOOLEAN MODE)` boost** (when `DB::getDriverName() === 'mysql'` and Latin/Banglish tokens `>= 3` chars exist), gracefully falling back to normalized-token matching on Bangla script, short tokens (`<3` chars), and SQLite tests!
  - Combine with **Exact Signal** (post-to-product `context_sources`, SKU, barcode, alias) and **Semantic Signal** (cosine similarity on `knowledge_chunks.embedding_json` using the single admin-configured `embedding_model`), with configurable weights in `config/ai_retrieval.php`.
