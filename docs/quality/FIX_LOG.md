# Scalenow Bd QA Fix Program — Remediation Log

| Finding ID | Step | Re-verification Result | Tests Added / Updated | Commit Hash | Status | Notes |
|---|---|---|---|---|---|---|
| `Q9-001` | 0.4a | Confirmed real bug: `AiPipelineOrchestrator::runForConversation()` re-dispatched `RunAiPipelineJob` even on `SyncQueue`, causing in-stack recursion until the 60s lock expired and creating a duplicate `AiRun`. | Updated `AiPhase3PipelineTest::test_per_conversation_cache_lock_prevents_concurrent_runs` to verify both `SyncQueue` (immediate null, 0 runs) and async `Queue::fake()` (null + re-queued). | pending-commit | FIXED | Skips self-dispatch when queue connection is `SyncQueue`; preserves async delayed re-queue on `database`/async drivers. |
