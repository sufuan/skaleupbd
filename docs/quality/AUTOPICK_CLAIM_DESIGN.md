# Auto Pick Claim Lock Design Note (`Q3-005` — DEFERRED)

**Date:** 2026-12-24
**Finding:** `Q3-005` (P2, Medium effort, Medium risk)
**Status:** **DEFERRED** (requires explicit owner approval before introducing a claim persistence table or schema change; zero changes made to `orders` table in this program).

---

## 1. Current Problem
In `OrderToolsController::autopickNext(Request $request, string $status)`, clicking "Pick Next" runs:
```php
$order = $this->autopickQueue($this->biz($request), $status)->oldest()->first();
```
Because there is no claim lock per order, two call-center or order-processing staff clicking "Pick Next" within the same few seconds receive the exact same oldest `Pending` / `Incomplete` order, causing duplicate customer calls and conflicting edits.

## 2. Constraint
The `orders` table MUST NOT be modified in this QA Fix Program (no `picked_by` / `picked_at` columns on `orders`).

## 3. Recommended Design (Zero Changes to `orders` Table)

### Option A (Recommended): Dedicated `order_pick_claims` Table
Create one small additive table that never touches `orders`:
- `id` (bigint PK)
- `business_id` (unsignedBigInteger, indexed)
- `order_id` (unsignedBigInteger, **unique** — guarantees at most one active claim per order at the DB level!)
- `user_id` (unsignedBigInteger, indexed)
- `claimed_at` (timestamp)
- `expires_at` (timestamp, indexed — e.g. `now()->addMinutes(10)`)

**Claim Algorithm (`autopickNext`):**
1. Delete expired claims for this shop (`where('business_id', $biz)->where('expires_at', '<', now())->delete()`).
2. Query the oldest unclaimed order (or an order already claimed by the same `$user->id`) using `whereNotExists` on `order_pick_claims` (`whereColumn('order_pick_claims.order_id', 'orders.id')->where('expires_at', '>=', now())->where('user_id', '!=', $user->id)`), limiting to candidate batch (e.g. 5).
3. Attempt atomic `INSERT` into `order_pick_claims` (`order_id` unique constraint). If another staff wins the race on candidate #1 (`QueryException` 23000), seamlessly try candidate #2.
4. Automatically release the claim inside `OrderService::approve()` and `OrderService::changeStatus()` (or when the agent leaves/releases manually).
5. Show a small non-blocking badge on `Orders/Show.jsx` if another agent holds an active unexpired claim ("Worked on by {name} · expires in {m}m"), with an owner/admin override button to take over.

**Pros:** Zero `orders` table locking or migration risk; works identically on MySQL/cPanel with database or file cache; strictly atomic via unique index; trivially rollbackable (`Schema::dropIfExists('order_pick_claims')`).

### Option B (Lightweight Interim Alternative): Cache Lock Only
Use `Cache::add("autopick:claim:{$biz}:{$order->id}", $user->id, now()->addMinutes(10))`.
- **Pros:** Zero migrations.
- **Cons:** Cache flush drops all claims; cannot be queried cleanly inside SQL `whereNotExists` so high-volume queues must scan candidates in PHP; file cache on shared cPanel has weaker atomicity than MySQL unique index.

## 4. Rollout Preconditions
1. Owner approves the additive `order_pick_claims` migration (Option A).
2. Add concurrency test proving two simultaneous `autopickNext` requests return two distinct orders.
3. Add a scheduled cleanup or lazy expiry sweep so stale claims never strand orders beyond 10 minutes.
