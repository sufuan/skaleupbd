# TikTok & Zernio Official Rules Verification Notes (Step 0)

**Verified Date:** 2026-12-23  
**Policy:** Where Zernio docs and TikTok official docs differ, the **stricter rule wins**. Unconfirmed details are logged in `docs/OPEN_QUESTIONS.md`.

---

## 1. Rule-by-Rule Verification Table

| # | Rule (from prompt) | Status | Verified Detail & Source |
|---|---|---|---|
| 1 | DM & comments require TikTok **Business app** connection (old developer-app returns `400 PLATFORM_LIMITATION`) | **VERIFIED** | New Zernio connections use TikTok Business app by default; legacy developer-app connections return `400 PLATFORM_LIMITATION` on DMs and comments (`https://docs.zernio.com/platforms/tiktok`, 2026-12-23). |
| 2 | Sending DMs requires Business Account + **Advanced Access** OR **Verified Business Account**; comments do NOT require a Business Account | **VERIFIED** | TikTok Business Messaging API requires a TikTok Business Account with Advanced Access (via TikTok for Business / Business Center) or Verified Business Account for programmatic DM replies; comment management does not require a Business Account (`https://docs.zernio.com/platforms/tiktok`, TikTok Business Messaging docs, 2026-12-23). |
| 3 | Account owner over 18; EEA, Switzerland, and UK accounts cannot use DM; Bangladesh is NOT excluded | **VERIFIED** | TikTok Business Messaging API strictly excludes accounts registered/operating in the EEA, Switzerland, and the UK; APAC/Bangladesh is supported (`https://docs.zernio.com/platforms/tiktok`, TikTok Business Messaging regional eligibility, 2026-12-23). |
| 4 | Business can NEVER message first; customer must initiate; no marketing messages | **VERIFIED** | User-initiated only. `POST /v1/inbox/conversations` is not supported on TikTok (`400 PLATFORM_NOT_SUPPORTED`). Cold/marketing outbound messages are prohibited (`https://docs.zernio.com/platforms/tiktok`, 2026-12-23). |
| 5 | 48-hour window + max 10 consecutive outbound messages after customer's last inbound message; resets when customer replies | **VERIFIED** | Confirmed by BOTH Zernio docs and TikTok Business Messaging API docs: 48-hour reply window and max 10 consecutive messages from the business per customer inbound anchor; both window and counter reset when the customer sends a new message (`https://docs.zernio.com/platforms/tiktok`, TikTok Business Messaging API, 2026-12-23). **Conservative reading adopted:** count every outbound message (`ai`, `human`, `system`) sent since the latest `direction='in'` timestamp; reserve last 2 sends for humans (AI max 8). |
| 6 | Text-only OR single image per message (never text + image together -> `400 PLATFORM_LIMITATION`); no outbound voice notes | **VERIFIED** | Text up to **6,000 characters** OR **1 image (JPG/PNG, max 3 MB)**; combining text and image returns `400 PLATFORM_LIMITATION`. Voice notes cannot be sent (`https://docs.zernio.com/platforms/tiktok`, 2026-12-23). |
| 7 | Zernio reply endpoint `POST /v1/inbox/conversations/{conversationId}/messages` with `accountId`, `message` (or `attachmentUrl` + `attachmentType: "image"`), `Idempotency-Key` | **VERIFIED** | Verified in Zernio inbox docs (`https://docs.zernio.com/platforms/tiktok`, `https://docs.zernio.com/products/messaging`, 2026-12-23). Reading: `GET /v1/inbox/conversations/{id}/messages`, mark read: `POST .../read`. |
| 8 | Comments: reply, hide, unhide, like, delete, pin (`POST /v1/inbox/comments/{postId}/{commentId}/pin` with `accountId`); no edit; hide/unhide triggers `comment.updated` | **VERIFIED** | Confirmed in Zernio TikTok comments docs: fetch via `GET /v1/inbox/comments/{postId}`, reply, like, hide, unhide, pin/unpin top-level comments, delete own comments/replies (`https://docs.zernio.com/platforms/tiktok`, 2026-12-23). |
| 9 | Webhook events: `message.received`, `message.sent`, `comment.received`, `comment.updated`, `comment.deleted` (+ `message.delivered`, `message.read`, `conversation.started`) | **VERIFIED** | Confirmed in Zernio webhooks docs (`https://docs.zernio.com/products/messaging`, 2026-12-23). Note: whether `message.failed` fires specifically for TikTok async failures is **UNVERIFIED** — logged in `docs/OPEN_QUESTIONS.md`; we handle synchronous HTTP errors cleanly either way. |
| 10 | Errors: `400 PLATFORM_LIMITATION`, `400 PLATFORM_NOT_SUPPORTED`, `403 message_allowance_exceeded` (10,000 free/month), `429` with `Retry-After` | **VERIFIED** | `400 PLATFORM_LIMITATION`, `400 PLATFORM_NOT_SUPPORTED`, `429 Retry-After`, and 10,000 free outbound messages/month are verified (`https://zernio.com/pricing`, `https://docs.zernio.com/platforms/tiktok`, 2026-12-23). Exact JSON `code` string `message_allowance_exceeded` on 403 will be matched defensively (both `403` + code/substring match). |

---

## 2. Additional Verified Specifications

- **Text length limit:** Up to **6,000 characters** on TikTok via Zernio (our AI will still keep replies short & crisp — under 800–1,000 chars — to match natural chat UX and conserve the 10-message budget).
- **Supported inbound message types:** Text and image (JPG/PNG) are verified; other TikTok inbound types (video, sticker, share, voice) may arrive as unsupported/media attachments — our processor will never drop them silently and will reply honestly within budget if unsupported.
- **Sender username & display name:** `message.received` provides `message.sender.name` (and username/picture where TikTok exposes them); comment authors may arrive initially as ID and be enriched with username/name/picture. Always handle nullable `username`, `name`, and `avatar_url`.
- **Read / delivery statuses:** Zernio webhooks support `message.sent`, `message.delivered`, and `message.read` (stored in `chat_messages.delivery_status`).
- **How Advanced Access is checked:** **UNVERIFIED via read-only account endpoint** — Zernio account metadata shows connection/platform details, but TikTok does not guarantee a read-only "has_advanced_access" boolean prior to sending. Therefore Step 2's live probe (`php artisan tiktok:verify-connection --send-test` to the owner's allowlisted test DM) is the authoritative proof.
- **Rate limits:** Exact per-minute TikTok DM rate limit is not published as a fixed number in Zernio's public summary; we respect HTTP `429` + `Retry-After` reusing the exact same `Idempotency-Key` (already built into `ZernioClient`), plus Laravel route throttles.
- **Zernio Pricing Structure (Verified 2026-12-23, `https://zernio.com/pricing`):**
  - **Graduated (tiered) volume model** (NOT whole-volume):
    - Accounts **1–2:** **$0 / month** (free)
    - Accounts **3–10:** **$6 / account / month**
    - Accounts **11–100:** **$3 / account / month**
    - Accounts **101+:** **$1 / account / month**
  - **Messaging allowance:** First **10,000 outbound messages/month free**, then **$1 per 10,000 additional messages**.
  - Example graduated cost formula for $N$ active connected accounts:
    - $N \le 2 \Rightarrow \$0$
    - $3 \le N \le 10 \Rightarrow (N - 2) \times \$6$
    - $11 \le N \le 100 \Rightarrow (8 \times \$6) + (N - 10) \times \$3$
    - $N > 100 \Rightarrow (8 \times \$6) + (90 \times \$3) + (N - 100) \times \$1$

---

## 3. TikTok Automated / AI Reply Policy (Verified 2026-12-23)

- **Allowed:** Customer-initiated support, product Q&A, welcome messages, order assistance, and AI/automated replies inside the **48-hour / 10-message** window on eligible Business Accounts (outside EEA/CH/UK) with Advanced Access or Verified Business Account status.
- **Forbidden:** Cold-messaging / business-initiated DMs, promotional/marketing blasts, unsolicited spam, circumventing the 48-hour or 10-message cap, or automating personal/non-eligible accounts.
- **Compliance in Scalenow Bd:** Enforced structurally via `TikTokSendLedger` / `WindowGuard`, customer-first check, 8-AI / 2-human reserve, human handoff (`"মানুষের সাহায্য দরকার"`), and zero marketing blasts.
