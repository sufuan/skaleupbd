<?php

namespace App\Services\Integrations;

use App\Exceptions\InsufficientTokensException;
use App\Models\AppNotification;
use App\Models\Order;
use App\Models\PausedExternalOrder;
use App\Services\OrderService;
use App\Services\TokenService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Zero-points pause for the custom-website API (Case 1), the same
 * promise WooCommerce inbound already keeps: the order on the
 * seller's own website is never blocked and never lost. Before
 * this, POST /api/external/v1/orders answered 402 at zero points
 * and the order simply vanished unless the seller's site happened
 * to retry after a top-up.
 *
 * Park: the validated OrderService payload waits in
 * paused_external_orders, deduped on (business, external_ref) and
 * (business, idempotency_key) - a retried POST while paused is the
 * same waiting order, never a second one.
 *
 * Release: FIFO, only while the shop can afford the next order.
 * Each release goes through OrderService::create(), so the 1 point
 * is spent exactly when the order enters (idempotent per order),
 * stock and money rules are the platform's one set, and a shop
 * that tops up with fewer points than waiting orders releases
 * exactly as many as it paid for and keeps the rest waiting.
 * Triggered by the every-minute scheduler sweep and, cheaply, by
 * the external API itself (a status lookup or the next order after
 * a top-up releases the queue first, so the seller's site never
 * has to wait for a cron tick to see its order).
 */
class PausedExternalOrderService
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly TokenService $tokens,
    ) {}

    /**
     * Store one validated order payload to wait. $data is the exact
     * OrderService::create() array and must carry external_ref.
     * Returns the waiting row (the original one on a duplicate).
     */
    public function park(int $businessId, array $data): PausedExternalOrder
    {
        $existing = $this->findWaiting($businessId, (string) $data['external_ref'], $data['idempotency_key'] ?? null);
        if ($existing) {
            return $existing;
        }

        try {
            return PausedExternalOrder::create([
                'business_id' => $businessId,
                'external_ref' => (string) $data['external_ref'],
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'payload' => $data,
                'status' => 'waiting',
            ]);
        } catch (QueryException $e) {
            // Racing twin: the unique indexes stopped this insert;
            // the original waiting row is the answer.
            $existing = $this->findWaiting($businessId, (string) $data['external_ref'], $data['idempotency_key'] ?? null);
            if ($existing) {
                return $existing;
            }
            throw $e;
        }
    }

    /** The waiting (or already released) row for a ref / idempotency key, if any. */
    public function findWaiting(int $businessId, ?string $externalRef, ?string $idempotencyKey): ?PausedExternalOrder
    {
        if (! Schema::hasTable('paused_external_orders')) {
            return null;
        }
        if ($externalRef !== null && $externalRef !== '') {
            $row = PausedExternalOrder::where('business_id', $businessId)->where('external_ref', $externalRef)->first();
            if ($row) {
                return $row;
            }
        }
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            return PausedExternalOrder::where('business_id', $businessId)->where('idempotency_key', $idempotencyKey)->first();
        }

        return null;
    }

    /**
     * Release this shop's waiting orders, oldest first, while the
     * balance covers the next one. Returns how many entered.
     * A payload that fails for a reason other than points keeps
     * waiting with its error recorded and does not block the queue
     * behind it forever: it is retried on later sweeps, and the
     * rest of this run continues past it.
     */
    public function releaseForBusiness(int $businessId): int
    {
        if (! Schema::hasTable('paused_external_orders')) {
            return 0;
        }
        $waiting = PausedExternalOrder::where('business_id', $businessId)
            ->where('status', 'waiting')->orderBy('id')->limit(200)->get();
        if ($waiting->isEmpty()) {
            return 0;
        }

        $released = 0;
        foreach ($waiting as $row) {
            if (! $this->tokens->canAfford($businessId)) {
                break; // points ran out again - the rest keep waiting
            }

            // Already in the book (released by a racing sweep, or the
            // caller re-sent it after topping up and it entered
            // directly): stamp and move on, never a second order.
            $order = Order::where('business_id', $businessId)->where('external_ref', $row->external_ref)->first()
                ?? ($row->idempotency_key
                    ? Order::where('business_id', $businessId)->where('idempotency_key', $row->idempotency_key)->first()
                    : null);
            if (! $order) {
                try {
                    $order = $this->orders->create($businessId, (array) $row->payload, null, 'External API');
                } catch (InsufficientTokensException) {
                    break; // the balance moved under us; wait for the next top-up
                } catch (QueryException $e) {
                    $order = Order::where('business_id', $businessId)->where('external_ref', $row->external_ref)->first();
                    if (! $order) {
                        $this->recordFailure($row, $e);
                        continue;
                    }
                } catch (\Throwable $e) {
                    $this->recordFailure($row, $e);
                    continue;
                }
                AppNotification::create(['business_id' => $businessId, 'kind' => 'order', 'title' => "New order {$order->invoice_no}",
                    'body' => "{$order->customer_name} · ৳".number_format((float) $order->grand_total), 'link' => "/orders/{$order->id}"]);
            }

            $row->update(['status' => 'released', 'order_id' => $order->id, 'last_error' => null]);
            $released++;
        }

        return $released;
    }

    /** Scheduler sweep: every shop with waiting orders and points again. */
    public function sweep(): int
    {
        if (! Schema::hasTable('paused_external_orders')) {
            return 0;
        }
        $released = 0;
        foreach (PausedExternalOrder::where('status', 'waiting')->distinct()->pluck('business_id') as $biz) {
            if ($this->tokens->canAfford((int) $biz)) {
                $released += $this->releaseForBusiness((int) $biz);
            }
        }

        return $released;
    }

    private function recordFailure(PausedExternalOrder $row, \Throwable $e): void
    {
        $row->update([
            'attempts' => $row->attempts + 1,
            'last_error' => Str::limit($e->getMessage(), 490, ''),
        ]);
        Log::warning('integration.external.paused_release_failed', [
            'paused_id' => $row->id, 'business_id' => $row->business_id, 'error' => $e->getMessage(),
        ]);
    }
}
