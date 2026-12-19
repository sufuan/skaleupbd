# Messages & Comments Module — Backend Contract

- **Scope:** Unified Messenger/Instagram/WhatsApp inbox, AI reply drafts (approve/reject/edit), per-conversation AI toggle, platform-global AI panic switch, Facebook/Instagram post comments inbox (reply, AI draft, private reply, like, hide, done, delete, approve/reject comment replies), AI activity audit log, and public Meta webhook endpoints.
- **Total routes:** 20 (17 authenticated routes + 1 redirect `/messages` + 2 public Meta webhooks).
- **Inertia pages (3):** `Messages/Inbox`, `Messages/Comments`, `Messages/AiActivity`.
- **Controllers:** `MessagesController` (`app/Http/Controllers/MessagesController.php`), `CommentsController` (`app/Http/Controllers/CommentsController.php`), `MetaWebhookController` (`app/Http/Controllers/MetaWebhookController.php`).

---

## 1. Routes & Permissions

| Method | URI | Route Name | Registry (`context · key · tick`) | Response | Controller |
|---|---|---|---|---|---|
| ANY | `/messages` | `messages.redirect` | `public` | Redirect → `/messages/inbox` | `RedirectController` |
| GET | `/messages/inbox` | `messages.inbox` | `shop · messages · view` | Inertia `Messages/Inbox` | `MessagesController@inbox` |
| POST | `/messages/conversations/{conversation}/reply` | `messages.reply` | `shop · messages · edit` | Redirect | `MessagesController@reply` |
| POST | `/messages/conversations/{conversation}/toggle-ai` | `messages.toggleAi` | `shop · messages · edit` | Redirect | `MessagesController@toggleAi` |
| POST | `/messages/drafts/{message}/approve` | `messages.drafts.approve` | `shop · messages · edit` | Redirect | `MessagesController@approveDraft` |
| POST | `/messages/drafts/{message}/reject` | `messages.drafts.reject` | `shop · messages · edit` | Redirect | `MessagesController@rejectDraft` |
| POST | `/messages/panic` | `messages.panic` | `platform · messages · edit` | Redirect | `MessagesController@panic` |
| GET | `/messages/activity` | `messages.activity` | `shop · messages · view` | Inertia `Messages/AiActivity` | `MessagesController@activity` |
| GET | `/messages/comments` | `messages.comments` | `shop · messages · view` | Inertia `Messages/Comments` | `CommentsController@index` |
| POST | `/messages/comments/{comment}/reply` | `messages.comments.reply` | `shop · messages · edit` | Redirect | `CommentsController@reply` |
| POST | `/messages/comments/{comment}/ai-draft` | `messages.comments.aiDraft` | `shop · messages · edit` | Redirect | `CommentsController@aiDraft` |
| POST | `/messages/comments/{comment}/private-reply` | `messages.comments.private` | `shop · messages · edit` | Redirect | `CommentsController@privateReply` |
| POST | `/messages/comments/{comment}/like` | `messages.comments.like` | `shop · messages · edit` | Redirect | `CommentsController@like` |
| POST | `/messages/comments/{comment}/hide` | `messages.comments.hide` | `shop · messages · edit` | Redirect | `CommentsController@hide` |
| POST | `/messages/comments/{comment}/done` | `messages.comments.done` | `shop · messages · edit` | Redirect | `CommentsController@done` |
| DELETE | `/messages/comments/{comment}` | `messages.comments.destroy` | `shop · messages · delete` | Redirect | `CommentsController@destroy` |
| POST | `/messages/comment-replies/{reply}/approve` | `messages.commentReplies.approve` | `shop · messages · edit` | Redirect | `CommentsController@approveReply` |
| POST | `/messages/comment-replies/{reply}/reject` | `messages.commentReplies.reject` | `shop · messages · edit` | Redirect | `CommentsController@rejectReply` |
| GET | `/api/webhooks/meta` | `api.webhooks.meta.verify` | `public` (CSRF exempt) | Plain text challenge / 403 | `MetaWebhookController@verify` |
| POST | `/api/webhooks/meta` | `api.webhooks.meta` | `public` (CSRF exempt) | JSON `200` | `MetaWebhookController@receive` |

---

## 2. Inertia Pages, Query Params & Props

### `Messages/Inbox` (`GET /messages/inbox`, `messages.inbox`)
- **Query params:** `c: int=0` (selected `conversation.id`; defaults to first conversation if `0`)
- **Props:**
  - `conversations[]`: `{id, channel, customer_name, customer_handle, avatar: ?string, unread_count, last_message: ?string, last_at: ?string, ai_paused: bool, has_pending_draft: bool}`
  - `active`: `?object` (selected conversation + `messages[]`: `{id, direction, sender_type, body, status, created_at, is_draft: bool, ai_meta: ?object}`, plus matched customer/recent orders summary)
  - `ai`: `{enabled: bool, panic: bool, can_panic: bool, mode: string}`
  - `channels`: connected Meta/WhatsApp channel status summary

### `Messages/Comments` (`GET /messages/comments`, `messages.comments`)
- **Props:**
  - `comments[]`: `{id, platform, post_id, post_caption: ?string, author_name, body, status, is_hidden: bool, is_liked: bool, created_at, replies: Array<{id, body, status, is_ai: bool, created_at}>}`
  - `counts`: `{open, replied, pending_drafts, done}`

### `Messages/AiActivity` (`GET /messages/activity`, `messages.activity`)
- **Props:** `logs[]` (AI reply/comment decision history with `id`, `kind`, `conversation_id: ?int`, `comment_id: ?int`, `prompt_summary`, `reply_text`, `outcome`, `created_at`), `stats`, `panic: bool`, `canPanic: bool`.

---

## 3. Mutations, Validation Rules, Flash Keys & Side Effects

- **`POST /messages/conversations/{conversation}/reply`** (`messages.reply`):
  - **Validation:** `body: required|string|max:4000`
  - **Flash:** `success` | `error`
  - **Side effects:** Sends outbound reply through connected Meta/WhatsApp provider, stores `Message` row, clears unread count.
- **`POST /messages/conversations/{conversation}/toggle-ai`** (`messages.toggleAi`):
  - **Side effects:** Flips `conversations.ai_paused` boolean for this conversation.
- **`POST /messages/drafts/{message}/approve`** (`messages.drafts.approve`):
  - **Input:** `body: ?string` (optional edited text overriding the AI draft)
  - **Flash:** `success` | `error`
  - **Side effects:** Dispatches approved draft message to customer channel, marks draft `sent`, logs AI approval.
- **`POST /messages/drafts/{message}/reject`** (`messages.drafts.reject`):
  - **Flash:** `success` | `error`
  - **Side effects:** Marks AI draft `rejected` (never sent to customer).
- **`POST /messages/panic`** (`messages.panic`) — **Platform Admin Only**:
  - **Flash:** `success`
  - **Side effects:** Toggles platform-global `ai.panic` kill switch, immediately halting all automated AI replies across shops.
- **`POST /messages/comments/{comment}/reply`** (`messages.comments.reply`):
  - **Validation:** `body: required|string|max:2000`
  - **Flash:** `success` | `error`
  - **Side effects:** Posts public reply via Graph API and stores `CommentReply` row.
- **`POST /messages/comments/{comment}/ai-draft`** (`messages.comments.aiDraft`):
  - **Flash:** `success` | `error`
  - **Side effects:** Generates AI draft reply for the comment and saves it with `pending` status.
- **`POST /messages/comments/{comment}/private-reply`** (`messages.comments.private`):
  - **Input:** `body: string=''` (required non-empty in controller)
  - **Flash:** `success` | `error`
  - **Side effects:** Sends Facebook/IG private DM reply to commenter via Graph API.
- **`POST /messages/comments/{comment}/like` / `hide` / `done` / `DELETE`**:
  - **Flash:** `success` / `error` (on `done` / `destroy`)
  - **Side effects:** Calls Graph API like/hide/delete or marks comment `done` locally.
- **`POST /messages/comment-replies/{reply}/approve` / `reject`**:
  - **Input (approve):** `body: string=''` (optional edited reply)
  - **Flash:** `success` | `error`
  - **Side effects:** Publishes approved AI comment reply to Graph API or discards it.

---

## 4. Public Webhooks

- **`GET /api/webhooks/meta`** (`api.webhooks.meta.verify`): Query `hub_mode`, `hub_verify_token`, `hub_challenge`. Returns plain-text `hub_challenge` if token matches, else `403`.
- **`POST /api/webhooks/meta`** (`api.webhooks.meta`): Verifies `X-Hub-Signature-256`, ingests Messenger/IG DMs and page comments, triggers AI draft/auto-reply pipeline.

---

## 5. Database Tables & Enums

- **`conversations`**: `business_id`, `channel` (`messenger`, `instagram`, `whatsapp`), `external_id`, `customer_name`, `ai_paused`, `unread_count`, `last_message_at`.
- **`messages`**: `conversation_id`, `direction` (`in`, `out`), `sender_type` (`customer`, `staff`, `ai`), `status` (`sent`, `draft`, `rejected`, `failed`), `body`.
- **`social_comments`**: `business_id`, `platform` (`facebook`, `instagram`), `external_id`, `post_id`, `author_name`, `body`, `status` (`open`, `replied`, `done`), `is_hidden`, `is_liked`.
- **`social_comment_replies`**: `comment_id`, `body`, `status` (`pending`, `sent`, `rejected`, `failed`), `is_ai`.
- **`ai_activity_logs`**: audit log of AI generations, approvals, rejections, and rule matches.
