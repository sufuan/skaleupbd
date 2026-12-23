# Scalenow Bd — Phase 0 Decisions Log (Approved 2026-12-22)

All Phase 0 questions have been resolved by the owner (Abu Sufian) on 2026-12-22:

1. **Git Branch & Tags:** Work directly on `ui-redesign` in small commits; create a git tag at the end of every phase. Never touch `main`. Never deploy to production.
2. **Order of Work:** Phase 0 approved; proceed immediately with **Phase 1** (Security first with tests + missing-secret shop audit report + rate limits + additive foundations + 50-case eval harness).
3. **Models & Infrastructure:**
   - Never hardcode model names inside business logic — always read from Admin Settings (`platform_settings.ai_integration`). Heavy model `gemini-4-hydrogen` is proven and active.
   - Use ONE single consistent embedding model everywhere (`embedding_model` from admin settings, canonical default `gemini-embedding-001`).
   - Stay on MySQL + cPanel ($0 extra infra). Propose a near-continuous queue worker setup for the owner to install on the server (agent does not touch server).
4. **Context & Eval Scale:** Keep the **last 30 messages** verbatim in context (plus structured rolling summary). Start eval harness with **50 seed cases**, expanding to **300+ cases** in Phase 6.
5. **Packages, Comments & Zernio Lifecycle:**
   - Package & pricing decisions deferred for now.
   - Direct Meta comments remain free for all sellers.
   - Seller explicit Disconnect or Subscription expiry -> delete Zernio connected account **after 7 days**. Token expiry -> **NEVER delete**, show reconnect notice only.
6. **AI Modes, UI & Protected Areas:**
   - Keep existing AI mode names (`off / draft / auto / full_auto`).
   - Zero UI redesign — do NOT alter existing design and do NOT remove the Platform AI Quota card.
   - Do NOT touch WooCommerce one-click connect, `orders` table (schema or UI), or points logic. Legacy sellers keep 100% identical behavior.
7. **Data Retention & 24h Window:**
   - Raw webhook payloads: **30 days**; encrypted AI context snapshots: **90 days**.
   - Enforce strict **24-hour Meta messaging window**.

## Open Owner Research Items (Phase 4 -> Phase 5)
- **Bot disclosure reply (`"tumi ki robot?"` / `"are you a bot?"`):** Keep current honest reply behavior for now; owner (Abu Sufian) will research the exact desired wording/policy before changing it.

## TikTok (via Zernio) Step 0 Unconfirmed Items (2026-12-23)
1. **Advanced Access check via read-only API:** Zernio's public docs do not guarantee a read-only `tiktokAccessLevel` field on `GET /api/v1/accounts/{accountId}`. Will be verified empirically in Step 2 via the live probe on `@scalenowbd5`.
2. **Async `message.failed` webhook for TikTok:** Zernio documents `message.received`, `message.sent`, `message.delivered`, `message.read`, `message.edited`, `message.deleted`; whether `message.failed` is emitted asynchronously for TikTok is unconfirmed (we handle synchronous HTTP failures cleanly either way).
3. **Exact per-minute TikTok rate limit on Zernio:** Public docs confirm `429` with `Retry-After` but do not publish a fixed per-minute integer; our client honors `Retry-After` with the same `Idempotency-Key`.
