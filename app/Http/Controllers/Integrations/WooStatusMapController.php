<?php

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Models\IntegrationConnection;
use App\Services\Integrations\IntegrationHost;
use App\Services\Integrations\WooStatusMappingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backs WooStatusMapSection.jsx — the seller's two-way Woo status
 * mapping screen (owner-approved 2026-12-17).
 *
 * GET /storefront/integrations/woo/status-map
 *   Effective inbound map (Woo slug -> our status), effective push
 *   map (our status -> Woo slug or null), the store's real statuses
 *   (customs included, cached; ?refresh=1 re-fetches from
 *   reports/orders/totals), a name-matched suggestion per unmapped
 *   store status, and any unmapped statuses orders are sitting in.
 * PUT same URL
 *   Saves inboundMap and/or pushMap. Custom store slugs are valid
 *   push targets; a blank push value means "send no update".
 */
class WooStatusMapController extends Controller
{
    public function __construct(
        private readonly IntegrationHost $host,
        private readonly WooStatusMappingService $mapping,
    ) {
    }

    public function show(Request $request): JsonResponse
    {
        $biz = $this->host->currentBusinessId($request);
        $conn = $this->connection($biz);

        if (! $conn) {
            return $this->json([
                'connected' => false,
                'inboundMap' => WooStatusMappingService::DEFAULT_INBOUND_MAP,
                'pushMap' => WooStatusMappingService::defaultPushMap(),
                'storeStatuses' => WooStatusMappingService::CORE_WOO_STATUSES,
                'ourStatuses' => WooStatusMappingService::OUR_STATUSES,
                'pushableStatuses' => WooStatusMappingService::PUSHABLE_STATUSES,
                'suggestions' => [],
                'unmapped' => [],
                'fetched' => $request->boolean('refresh') ? false : null,
            ]);
        }

        $fetched = null;
        if ($request->boolean('refresh')) {
            $result = $this->mapping->fetchStoreStatuses($conn);
            $storeStatuses = $result['statuses'];
            $fetched = $result['fetched'];
            $conn = $conn->fresh() ?? $conn;
        } else {
            $storeStatuses = WooStatusMappingService::cachedStoreStatuses($conn);
        }

        $inboundMap = WooStatusMappingService::effectiveInboundMap($conn->woo_status_map);
        $savedInbound = json_decode((string) ($conn->woo_status_map ?? ''), true);
        $savedInbound = is_array($savedInbound) ? $savedInbound : [];

        $suggestions = [];
        foreach ($storeStatuses as $row) {
            $slug = $row['slug'];
            if (! array_key_exists($slug, $savedInbound) && ! array_key_exists($slug, WooStatusMappingService::DEFAULT_INBOUND_MAP)) {
                $suggestion = WooStatusMappingService::suggestInbound($slug, $row['name'] ?? '');
                if ($suggestion !== null) {
                    $suggestions[$slug] = $suggestion;
                }
            }
        }

        return $this->json([
            'connected' => true,
            'inboundMap' => $inboundMap,
            'pushMap' => WooStatusMappingService::effectivePushMap(
                $conn->woo_push_map,
                array_column($storeStatuses, 'slug')
            ),
            'storeStatuses' => $storeStatuses,
            'ourStatuses' => WooStatusMappingService::OUR_STATUSES,
            'pushableStatuses' => WooStatusMappingService::PUSHABLE_STATUSES,
            'suggestions' => $suggestions,
            'unmapped' => WooStatusMappingService::unmappedSummary($conn),
            'statusesSyncedAt' => $conn->woo_statuses_synced_at ?? null,
            'fetched' => $fetched,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $biz = $this->host->currentBusinessId($request);
        $conn = $this->connection($biz);
        if (! $conn) {
            return $this->json(['ok' => false, 'message' => 'No WooCommerce connection found.'], 422);
        }

        $data = $request->validate([
            'inboundMap' => ['nullable', 'array'],
            'inboundMap.*' => ['nullable', 'string', 'in:' . implode(',', WooStatusMappingService::OUR_STATUSES)],
            'pushMap' => ['nullable', 'array'],
            'pushMap.*' => ['nullable', 'string', 'max:64'],
        ]);

        $updates = [];
        $mappedSlugs = [];

        if (array_key_exists('inboundMap', $data) && is_array($data['inboundMap'])) {
            $cleaned = [];
            foreach ($data['inboundMap'] as $wooSlug => $ourStatus) {
                $slug = WooStatusMappingService::slug((string) $wooSlug);
                if (WooStatusMappingService::isValidSlug($slug)
                    && is_string($ourStatus)
                    && in_array($ourStatus, WooStatusMappingService::OUR_STATUSES, true)) {
                    $cleaned[$slug] = $ourStatus;
                }
            }
            $updates['woo_status_map'] = json_encode($cleaned);

            $mappedSlugs = array_keys($cleaned);
        }

        if (array_key_exists('pushMap', $data) && is_array($data['pushMap'])) {
            $knownSlugs = array_merge(
                array_column(WooStatusMappingService::CORE_WOO_STATUSES, 'slug'),
                WooStatusMappingService::cachedStoreSlugs($conn),
                ['call-confirmed', 'shipping']
            );
            $cleaned = [];
            foreach ($data['pushMap'] as $ourStatus => $wooSlug) {
                if (! in_array($ourStatus, WooStatusMappingService::PUSHABLE_STATUSES, true)) {
                    continue;
                }
                if ($wooSlug === null || $wooSlug === '') {
                    $cleaned[$ourStatus] = null; // send no update
                    continue;
                }
                $slug = WooStatusMappingService::slug((string) $wooSlug);
                if (! WooStatusMappingService::isValidSlug($slug) || ! in_array($slug, $knownSlugs, true)) {
                    return $this->json([
                        'ok' => false,
                        'message' => 'That WooCommerce status does not exist on your store: ' . $wooSlug,
                    ], 422);
                }
                $cleaned[$ourStatus] = $slug;
            }
            $updates['woo_push_map'] = json_encode($cleaned);
        }

        if ($updates !== []) {
            $conn->update($updates);
        }
        // Orders flagged Unmapped in a now-mapped status clear - only
        // AFTER the whole save validated and landed. Clearing earlier
        // meant a refused push slug left the flags gone while no map
        // had been saved at all.
        if ($mappedSlugs !== [] && Schema::hasColumn('external_orders', 'status_unmapped')) {
            DB::table('external_orders')
                ->where('connection_id', $conn->id)
                ->where('status_unmapped', true)
                ->whereIn('last_seen_status', $mappedSlugs)
                ->update(['status_unmapped' => false, 'updated_at' => now()]);
        }

        $this->host->audit($biz, $request->user()?->getKey(), 'integration.woo.status_map_updated', [
            'connection_id' => $conn->id,
            'inbound' => isset($updates['woo_status_map']),
            'push' => isset($updates['woo_push_map']),
        ]);

        return $this->json(['ok' => true]);
    }

    private function connection(int $businessId): ?IntegrationConnection
    {
        return IntegrationConnection::query()
            ->forBusiness($businessId)
            ->where('platform', 'woo')
            ->first();
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'no-store');
    }
}
