<?php

declare(strict_types=1);

// Goes in: app/Jobs/Integrations/ImportWooHistoryJob.php (new file).
// The one-time old-order import behind the connect wizard (owner order
// 2026-12-09): the moment a seller connects their WooCommerce store
// they choose how many days of old orders to bring in — 24 hours,
// 7 days or 30 days — and this job runs immediately, so the orders are
// in the dashboard within minutes, not on the 15-minute reconciliation
// cycle. Finished orders land as historical records through
// WooCommerceOrderImporter::importHistoricalOrder (no points, no
// stock); still-open orders (processing / on-hold) go through the
// normal live importer, exactly as if they had just arrived.

namespace App\Jobs\Integrations;

use App\Models\IntegrationConnection;
use App\Services\Integrations\WooCommerceClient;
use App\Services\Integrations\WooCommerceConnectService;
use App\Services\Integrations\WooCommerceOrderImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class ImportWooHistoryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900; // A 30-day window can hold a lot of orders.
    public int $tries = 1;     // Idempotent by external_orders; the seller can re-run it from the Connect page.

    /** Hard stop so a huge store cannot page forever: 25 pages x 100. */
    private const MAX_PAGES = 25;

    public function __construct(
        private readonly int $connectionId,
        private readonly int $days,
    ) {}

    public function handle(WooCommerceOrderImporter $importer, WooCommerceClient $client): void
    {
        $conn = IntegrationConnection::find($this->connectionId);

        if (! $conn || $conn->platform !== 'woo') {
            return;
        }

        try {
            $conn->update(['woo_history_status' => 'running']);

            [$ck, $cs] = $this->credentials($conn);
            $after = now()->subDays($this->days)->toIso8601String();
            $statusMap = json_decode((string) ($conn->woo_status_map ?? ''), true)
                ?? WooCommerceConnectService::DEFAULT_STATUS_MAP;

            $imported = 0;

            for ($page = 1; $page <= self::MAX_PAGES; $page++) {
                $orders = $client->getOrdersCreatedAfter((string) $conn->site_url, $ck, $cs, $after, $page, 100);

                if (empty($orders)) {
                    break;
                }

                foreach ($orders as $wooOrder) {
                    $wooId = (int) ($wooOrder['id'] ?? 0);
                    if (! $wooId) {
                        continue;
                    }

                    // Already in our system (live import, webhook or an
                    // earlier history run): never import twice.
                    $exists = DB::table('external_orders')
                        ->where('connection_id', $conn->id)
                        ->where('external_order_id', (string) $wooId)
                        ->exists();
                    if ($exists) {
                        continue;
                    }

                    $wooStatus = (string) ($wooOrder['status'] ?? '');

                    try {
                        if (in_array($wooStatus, ['processing', 'on-hold'], true)) {
                            // Still open: a live order in every sense —
                            // the normal importer (points, stock, the
                            // works), exactly as if it arrived today.
                            if ($importer->importOrder($conn, $wooOrder, $statusMap)) {
                                $imported++;
                            }
                        } elseif (isset(WooCommerceOrderImporter::HISTORICAL_STATUS_MAP[$wooStatus])) {
                            if ($importer->importHistoricalOrder($conn, $wooOrder)) {
                                $imported++;
                            }
                        }
                        // Any other status (checkout-draft, trash, ...)
                        // is not an order the seller needs: skip it.
                    } catch (\Throwable $e) {
                        Log::error('WooHistoryImport: order import error.', [
                            'connection_id' => $this->connectionId,
                            'woo_order_id'  => $wooId,
                            'error'         => $e->getMessage(),
                        ]);
                    }
                }

                if (count($orders) < 100) {
                    break; // Short page: that was the last one.
                }
            }

            $conn->update([
                'woo_history_status' => 'done',
                'woo_history_count'  => $imported,
                'woo_history_days'   => $this->days,
                'woo_history_at'     => now(),
            ]);

            Log::info('WooHistoryImport: done.', [
                'connection_id' => $this->connectionId,
                'days'          => $this->days,
                'imported'      => $imported,
            ]);
        } catch (\Throwable $e) {
            $conn->update(['woo_history_status' => 'failed']);
            Log::error('WooHistoryImport: failed.', [
                'connection_id' => $this->connectionId,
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
}
