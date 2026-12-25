<?php

declare(strict_types=1);

// Goes in: app/Jobs/Integrations/ImportWooHistoryJob.php (new file).
// The one-time old-order import behind the connect wizard (owner order
// 2026-12-09): the moment a seller connects their WooCommerce store
// they choose how many days of old orders to bring in — 24 hours,
// 7 days or 30 days — and this job runs immediately, so the orders are
// in the dashboard within minutes, not on the 15-minute reconciliation
// cycle. EVERY order lands as a historical record through
// WooCommerceOrderImporter::importHistoricalOrder (no points, no
// stock, real Woo dates); still-open orders (processing / on-hold)
// land as Pending there, and the seller approves them from the
// dashboard — approval is where stock reservation happens.

namespace App\Jobs\Integrations;

use App\Models\IntegrationConnection;
use App\Services\Integrations\WooCommerceClient;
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
    public int $tries = 1;     // One-time only: the status claim in handle() refuses any re-run.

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

        // One-time claim (money audit 1): only a fresh ('queued', or
        // null for a direct dispatch) import may start. A second run —
        // after done/skipped/failed, or a duplicate dispatch racing the
        // first — imports nothing, so orders that arrived after the
        // connection can never be re-imported as free history.
        $claimed = IntegrationConnection::where('id', $conn->id)
            ->where(fn ($q) => $q->whereNull('woo_history_status')->orWhere('woo_history_status', 'queued'))
            ->update(['woo_history_status' => 'running']);
        if ($claimed !== 1) {
            return;
        }
        $conn->refresh();

        // Only orders placed BEFORE this store was connected are
        // history. The window is anchored at the connection moment,
        // not at whenever this job happens to run.
        $connectedAt = $conn->created_at?->copy() ?? now();

        try {
            [$ck, $cs] = $this->credentials($conn);
            $after = $connectedAt->copy()->subDays($this->days)->toIso8601String();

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

                    // Pre-connection only (money audit 1): an order
                    // placed at/after the connection moment is a live
                    // order — it must arrive through the webhook /
                    // reconciliation path where points are charged,
                    // never through this free historical path. An
                    // order with no readable date cannot prove it
                    // predates the connection, so it is skipped too.
                    $placedAt = $this->placedAt($wooOrder);
                    if ($placedAt === null || $placedAt->gte($connectedAt)) {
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

                    try {
                        // EVERY order the store returns goes through the
                        // historical path (the owner's no-filter rule):
                        // no points are ever charged for an old order,
                        // and each record keeps its real Woo date. Known
                        // statuses land at their mapping; any other
                        // status — a plugin's custom status, 'autosave',
                        // anything — lands as a Pending record, so the
                        // imported count can match the store's totals.
                        if ($importer->importHistoricalOrder($conn, $wooOrder)) {
                            $imported++;
                        }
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

    /** When the Woo order was placed (UTC), or null if unreadable. */
    private function placedAt(array $wooOrder): ?\Carbon\Carbon
    {
        foreach (['date_created_gmt', 'date_created'] as $field) {
            $raw = trim((string) ($wooOrder[$field] ?? ''));
            if ($raw === '') {
                continue;
            }
            try {
                return \Carbon\Carbon::parse($raw, 'UTC');
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /** @return array{0:string,1:string} consumer key + consumer secret */
    private function credentials(IntegrationConnection $conn): array
    {
        $creds = $conn->credentials_enc ?? [];

        return [(string) ($creds['ck'] ?? ''), (string) ($creds['cs'] ?? '')];
    }

    public function failed(\Throwable $e): void
    {
        IntegrationConnection::where('id', $this->connectionId)
            ->where('woo_history_status', 'running')
            ->update(['woo_history_status' => 'failed']);

        Log::error('ImportWooHistoryJob failed permanently', [
            'connection_id' => $this->connectionId,
            'days' => $this->days,
            'error' => $e->getMessage(),
        ]);
    }
}
