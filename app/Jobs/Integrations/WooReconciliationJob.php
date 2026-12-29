<?php

declare(strict_types=1);

namespace App\Jobs\Integrations;

use App\Models\IntegrationConnection;
use App\Services\Integrations\IntegrationHost;
use App\Services\Integrations\WooCommerceClient;
use App\Services\Integrations\WooCommerceConnectService;
use App\Services\Integrations\WooCommerceOrderImporter;
use App\Services\Integrations\WooCommerceStockPushService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * WooCommerce reconciliation job — runs every 15 minutes via scheduler.
 *
 * Place in: app/Jobs/Integrations/WooReconciliationJob.php
 *
 * What it does for each active WooCommerce connection:
 *  1. Re-registers any webhooks WooCommerce auto-disabled (after 5 failures).
 *  2. Fetches orders of ANY status modified since `woo_orders_cursor`,
 *     imports any that are missing from our system (covers the gap from
 *     a suspension) and syncs the raw status — plus any mapped workflow
 *     move — of the ones we already hold.
 *  3. After points restoration, calls OutboundWebhookService::resumeForBusiness().
 *  4. Pushes any changed stock quantities (zero-points: skipped).
 *  5. Advances the cursor after a successful pass.
 *
 * Zero-points rule:
 *  - Orders are NOT imported while points are zero.
 *  - Webhook re-registration IS attempted regardless (so when points return
 *    the webhooks are ready immediately).
 *  - Stock push is skipped at zero points.
 */
final class WooReconciliationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1; // Scheduled command handles re-scheduling; no retries.
    public int $timeout = 300; // 5 minutes max per run.

    public function __construct(
        private readonly int $connectionId,
    ) {}

    // -------------------------------------------------------------------------

    public function handle(
        IntegrationHost $host,
        WooCommerceClient $client,
        WooCommerceConnectService $connectService,
        WooCommerceOrderImporter $orderImporter,
        WooCommerceStockPushService $stockPush,
    ): void {
        $conn = IntegrationConnection::find($this->connectionId);

        if (! $conn || $conn->platform !== 'woo') {
            return;
        }

        // Update connection status to reflect last reconciliation attempt.
        $conn->update(['last_synced_at' => now()]);

        $hasPoints = $host->pointsAvailable($conn->business_id);

        // --- Step 1: Re-register dead webhooks (or verify & recover a failed connection) ---
        // Always attempt even at zero points so delivery resumes immediately
        // after top-up without waiting for next reconciliation cycle.
        $this->reRegisterWebhooks($conn, $client, $connectService);

        $conn->refresh();
        if ($conn->status !== 'active') {
            return;
        }

        // --- Step 2: Pull missing orders ----------------------------------------
        if ($hasPoints) {
            $this->reconcileOrders($conn, $client, $orderImporter);
        } else {
            Log::info('WooReconciliation: zero points, skipping order import.', [
                'connection_id' => $this->connectionId,
            ]);
        }

        // --- Step 3: Push any changed stock -------------------------------------
        if ($hasPoints) {
            try {
                $stockPush->pushAll($conn);
            } catch (\Throwable $e) {
                Log::error('WooReconciliation: stock push error.', [
                    'connection_id' => $this->connectionId,
                    'error'         => $e->getMessage(),
                ]);
            }
        }

        // --- Step 4: Backfill missing Woo product images & details --------------
        // If any linked product is missing its image or description, queue a
        // product import (throttled once per 6 hours per connection) so existing
        // Inventory items automatically receive their WooCommerce photos.
        $this->maybeBackfillProductMedia($conn);

        // Mark last reconciliation time on the connection.
        $conn->update(['woo_reconciled_at' => now()]);
    }

    private function maybeBackfillProductMedia(IntegrationConnection $conn): void
    {
        // Only queue asynchronously on real queue workers (never block a sync
        // reconciliation run on a multi-page product HTTP crawl).
        if (config('queue.default') === 'sync') {
            return;
        }

        $throttleKey = 'woo:media_backfill:' . $conn->id;
        if (Cache::has($throttleKey)) {
            return;
        }

        $missingMedia = DB::table('external_products')
            ->join('products', 'products.id', '=', 'external_products.product_id')
            ->where('external_products.connection_id', $conn->id)
            ->where('external_products.external_variation_id', '')
            ->where(function ($q) {
                $q->whereNull('products.image')
                    ->orWhere('products.image', '');
            })
            ->exists();

        if (! $missingMedia) {
            return;
        }

        try {
            Cache::put($throttleKey, true, now()->addHours(6));
            ImportWooProductsJob::dispatch($conn->id);
            Log::info('WooReconciliation: dispatched product media backfill.', [
                'connection_id' => $conn->id,
            ]);
        } catch (\Throwable $e) {
            Log::warning('WooReconciliation: media backfill dispatch failed.', [
                'connection_id' => $conn->id,
                'error'         => $e->getMessage(),
            ]);
        }
    }

    /** @return array{0:string,1:string} consumer key + consumer secret */
    private function credentials(IntegrationConnection $conn): array
    {
        $creds = $conn->credentials_enc ?? [];

        return [(string) ($creds['ck'] ?? ''), (string) ($creds['cs'] ?? '')];
    }

    // -------------------------------------------------------------------------

    private function reRegisterWebhooks(
        IntegrationConnection $conn,
        WooCommerceClient $client,
        WooCommerceConnectService $connectService,
    ): void {
        [$ck, $cs] = $this->credentials($conn);
        $wasFailed = $conn->status === 'failed';

        try {
            // Stored as a JSON string (see WooCommerceConnectService) —
            // decode it the same way; a bare (array) cast of the string
            // turned the ids into [0] and re-registered every run.
            $wooWebhookIds = json_decode((string) ($conn->woo_webhook_ids ?? '[]'), true) ?? [];

            if (empty($wooWebhookIds)) {
                // No webhooks on record — run full test + fresh webhook registration.
                RegisterWooWebhooksJob::dispatchSync($conn->id);
                return;
            }

            if ($wasFailed) {
                // Verify credentials with a real light API call first.
                $client->testConnection((string) $conn->site_url, $ck, $cs);
            }

            // Fetch current webhook list from WooCommerce (throws on 5xx/508).
            $liveWebhooks = $client->listWebhooks((string) $conn->site_url, $ck, $cs);
            $expectedIds  = array_map('intval', $wooWebhookIds);
            $liveIds      = collect($liveWebhooks)->pluck('id')->map(fn ($id) => (int) $id)->toArray();

            $missingIds = array_diff($expectedIds, $liveIds);

            // Also check for any webhooks WC reports as "disabled".
            $disabledIds = collect($liveWebhooks)
                ->filter(fn ($wh) => ($wh['status'] ?? '') === 'disabled'
                    && in_array((int) ($wh['id'] ?? 0), $expectedIds, true))
                ->pluck('id')
                ->toArray();

            if (! empty($missingIds) || ! empty($disabledIds)) {
                Log::warning('WooReconciliation: webhooks missing or disabled in WC, re-registering.', [
                    'connection_id' => $this->connectionId,
                    'missing'       => array_values($missingIds),
                    'disabled'      => array_values($disabledIds),
                ]);
                // Delete disabled ones from WC then re-register.
                foreach ($disabledIds as $wid) {
                    try {
                        $client->deleteWebhook((string) $conn->site_url, $ck, $cs, (int) $wid);
                    } catch (\Throwable) {
                        // Ignore — it may already be gone.
                    }
                }
                RegisterWooWebhooksJob::dispatchSync($conn->id);
                return;
            }

            if ($wasFailed) {
                // Real testConnection() and listWebhooks() succeeded and all
                // stored webhooks still exist on the store: mark active only —
                // never delete working webhooks or re-import products.
                $conn->update([
                    'status'          => 'active',
                    'failure_count'   => 0,
                    'last_error'      => null,
                    'last_success_at' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            if ($wasFailed) {
                $conn->update([
                    'last_error'    => $connectService->friendlyError($e),
                    'failure_count' => $conn->failure_count + 1,
                ]);
            }
            Log::error('WooReconciliation: webhook check failed.', [
                'connection_id' => $this->connectionId,
                'error'         => $e->getMessage(),
            ]);
        }
    }

    private function reconcileOrders(
        IntegrationConnection $conn,
        WooCommerceClient $client,
        WooCommerceOrderImporter $importer,
    ): void {
        try {
            // `woo_orders_cursor` stores the ISO timestamp of the last-seen order.
            // On first run it is null; we default to 24 hours ago to avoid a huge backfill.
            $cursor = $conn->woo_orders_cursor
                ?? now()->subHours(24)->toIso8601String();

            // The client's modified-after query asks for orders of ANY
            // status (the owner's no-filter rule): missing orders are
            // imported, and known orders are re-presented so their raw
            // status — and any mapped workflow move — stays in sync.
            [$ck, $cs] = $this->credentials($conn);
            $orders = $client->getOrdersModifiedAfter((string) $conn->site_url, $ck, $cs, $cursor, 1, 50);

            if (empty($orders)) {
                return;
            }

            // The map the connection runs with: platform defaults
            // merged under its stored map, so defaults added after the
            // connection was saved still apply to it.
            $statusMap = WooCommerceConnectService::effectiveStatusMap($conn->woo_status_map);

            $latestModified = $cursor;
            $imported       = 0;
            $synced         = 0;

            foreach ($orders as $wooOrder) {
                $wooId = (int) ($wooOrder['id'] ?? 0);
                if (! $wooId) {
                    continue;
                }

                // Check if already in our system via external_orders table.
                $exists = DB::table('external_orders')
                    ->where('connection_id', $conn->id)
                    ->where('external_order_id', (string) $wooId)
                    ->exists();

                try {
                    // Missing orders are created; known orders are
                    // re-presented so the importer can apply the one
                    // inbound status move an update may make (Woo
                    // 'shipping' → our Shipped). Anything else about a
                    // known order is a no-op inside importOrder.
                    $importer->importOrder($conn, $wooOrder, $statusMap);
                    $exists ? $synced++ : $imported++;
                } catch (\Throwable $e) {
                    Log::error('WooReconciliation: order import error.', [
                        'connection_id' => $this->connectionId,
                        'woo_order_id'  => $wooId,
                        'error'         => $e->getMessage(),
                    ]);
                }

                // Track latest modified timestamp.
                $modified = $wooOrder['date_modified_gmt'] ?? $wooOrder['date_modified'] ?? null;
                if ($modified && $modified > $latestModified) {
                    $latestModified = $modified;
                }
            }

            // Advance cursor to just after the last item we processed.
            $conn->update(['woo_orders_cursor' => $latestModified]);

            Log::info('WooReconciliation: orders done.', [
                'connection_id' => $this->connectionId,
                'imported'      => $imported,
                'synced'        => $synced,
                'cursor'        => $latestModified,
            ]);
        } catch (\Throwable $e) {
            Log::error('WooReconciliation: order reconcile failed.', [
                'connection_id' => $this->connectionId,
                'error'         => $e->getMessage(),
            ]);
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error('WooReconciliationJob failed permanently', [
            'connection_id' => $this->connectionId,
            'error' => $e->getMessage(),
        ]);
    }
}
