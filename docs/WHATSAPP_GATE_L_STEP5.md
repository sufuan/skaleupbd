# WhatsApp Direct — Gate L Report (Step 5: Outbound, Window Rules & AI Replies)

- **Date:** 2026-12-23
- **Environment:** Stage L (local Windows; zero server contact, all Meta calls faked via `Http::fake`)

| Gate Check | Result | Real Numbers |
|---|---|---|
| `WhatsAppStep1–Step5` PHPUnit suite | **PASS** | `21/21` passed, `0` failed, `167` assertions (`5.2s`) |
| Node JS unit tests (`*.test.mjs`) | **PASS** | `31/31` passed, `0` failed |
| `php artisan ai:eval --validate` | **PASS** | `320/320` golden cases valid, `0` schema errors |
| `npm run build` | **PASS** | No JS/CSS changes in Step 5 |
| Local Checklist | **PASS** | Inside 24h sends & records `wamid`, interactive button limits (max 3, 20 chars), dedupe prevents double-send, outside 24h blocks & opens `window_closed_24h` handoff, draft mode zero calls, error `190` marks `needs_attention` + alerts seller without retry, simulation allowlist blocks non-allowlisted recipients |
