# Scalenow Bd — Data Retention, AI Processing & Meta Compliance Policy Notes

- **Updated:** 2026-12-22
- **Applies to:** Phase 5 Meta Compliance Endpoints (`POST /api/meta/data-deletion`, `GET /meta/data-deletion/{code}`, `POST /api/meta/deauthorize`), Seller-Initiated Contact Deletion, and `php artisan ai:delete-contact`.

---

## 1. Automated Retention Windows
- **Raw Webhook Payloads (`webhook_events.payload_enc`):** Purged after **30 days** via `php artisan ai:purge-retention`.
- **Encrypted AI Context Snapshots (`ai_runs.context_snapshot_enc`):** Purged after **90 days** via `php artisan ai:purge-retention`.
- **Conversation Summaries (`conversation_summaries.summary_json_enc`):** Stored encrypted at rest (`Crypt`), versioned on every seller/admin edit, and audit-logged in `ai_audit_logs`.

## 2. Contact Data Deletion Scope (Meta Callback, Seller Action, CLI)
When a valid Meta `signed_request` arrives at `POST /api/meta/data-deletion`, or a seller/admin invokes contact deletion:

### Deleted or Anonymized Immediately
1. **`conversation_summaries`** — all rows for the contact's conversations are deleted.
2. **`ai_runs`** — `context_snapshot_enc` is cleared (`NULL`), and customer PII (`customer_name`, `phone`, `address`, `area`) inside `understanding_json.entities` is nulled.
3. **Contact-tied knowledge (`knowledge_entries` & `knowledge_chunks`)** — any entry or chunk referencing that contact's external ID, conversation tag, or phone number is deleted.
4. **`webhook_events`** — encrypted raw payloads matching the contact's `external_user_id` are redacted (`{"redacted": true, "confirmation_code": "..."}`).
5. **`context_sources`** — conversation-level context sources are deleted.
6. **`conversations` & `chat_messages`** — customer name replaced with `Deleted User`, phone/address/staff notes nulled, message text replaced with `[deleted]`, `normalized_text` nulled, AI automation paused.

### Retained as Required by Law & Accounting
- **`orders` (and associated financial/accounting ledger rows)** are **strictly retained untouched**. Under Bangladesh tax, VAT, commercial accounting, courier COD reconciliation, and dispute-resolution rules, sellers are required to preserve historical sales invoices and financial records. The public deletion status page (`/meta/data-deletion/{code}`) and `/privacy-policy` disclose this explicitly.

## 3. Security & Verification (`signed_request`)
- Meta `signed_request` (`{base64url(sig)}.{base64url(payload)}`) is verified using `HMAC-SHA256` with the encrypted Meta App Secret stored in platform settings (`meta.app_secret_enc` or per-shop `channel_connections.app_secret_enc`).
- **Fail-closed:** If no Meta App Secret is configured, callbacks return `HTTP 503` (`app_secret_not_configured`). Invalid or malformed signatures return `HTTP 400/403`.
- **Replay protection:** A SHA-256 hash of each verified request is stored in `data_deletion_requests.request_hash` and cached; exact replays return `HTTP 409` (`replayed_request`).
- **Secrets hygiene:** No secret is ever printed in responses, logs, CLI output, or status pages.
