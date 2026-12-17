<?php

namespace App\Services\Integrations;

use App\Models\IntegrationConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Two-way WooCommerce order-status mapping (owner-approved 2026-12-17).
 *
 * Our workflow statuses stay fixed; each store's Woo statuses (core +
 * plugin customs like Sitara's call-confirmed / shipping) are mapped
 * onto them. The two directions are separate maps:
 *  - inbound  (woo_status_map): Woo slug -> our status. Many Woo
 *    statuses may land on one of ours.
 *  - push     (woo_push_map):   our status -> Woo slug, or null =
 *    "send no update" for that status.
 * A saved seller entry always wins over the platform defaults below.
 */
class WooStatusMappingService
{
    /** Our statuses a Woo status may land as (On Hold is the processing sub-status). */
    public const OUR_STATUSES = [
        'Pending', 'Processing', 'On Hold', 'Shipped', 'Delivered',
        'Returned', 'Cancelled', 'Incomplete', 'Pending Return',
        'Pending Cancel', 'Lost',
    ];

    /** Our statuses that can be pushed back, in seller-screen order. */
    public const PUSHABLE_STATUSES = [
        'Processing', 'On Hold', 'Shipped', 'Delivered',
        'Returned', 'Cancelled', 'Incomplete',
    ];

    /**
     * Default inbound map. call-confirmed means the customer confirmed
     * by phone, so it lands Ready to Ship (Processing), not Pending;
     * on-hold is our On Hold; failed payment is Incomplete (the
     * customer may still pay), not Cancelled. Woo 'processing' only
     * means the shop received the order, so it still lands Pending
     * for the seller's own approval (owner rule 2026-12-07).
     */
    public const DEFAULT_INBOUND_MAP = [
        'pending'        => 'Pending',
        'processing'     => 'Pending',
        'on-hold'        => 'On Hold',
        'call-confirmed' => 'Processing',
        'shipping'       => 'Shipped',
        'completed'      => 'Delivered',
        'cancelled'      => 'Cancelled',
        'refunded'       => 'Cancelled',
        'failed'         => 'Incomplete',
        // Universal call-outcome customs (any seller's plugin, owner
        // 2026-12-17): the customer was not reached, so the order is
        // still waiting for confirmation - Pending, never cancelled.
        'no-answer'      => 'Pending',
        'phone-off'      => 'Pending',
        'call-later'     => 'Pending',
        // WooCommerce Blocks abandoned checkout: never completed.
        'checkout-draft' => 'Incomplete',
    ];

    /** Woo core statuses, always offered even before a store fetch. */
    public const CORE_WOO_STATUSES = [
        ['slug' => 'pending', 'name' => 'Pending payment'],
        ['slug' => 'processing', 'name' => 'Processing'],
        ['slug' => 'on-hold', 'name' => 'On hold'],
        ['slug' => 'completed', 'name' => 'Completed'],
        ['slug' => 'cancelled', 'name' => 'Cancelled'],
        ['slug' => 'refunded', 'name' => 'Refunded'],
        ['slug' => 'failed', 'name' => 'Failed'],
    ];

    public function __construct(private readonly WooCommerceClient $client)
    {
    }

    /** Normalise a Woo status slug ('wc-shipping' -> 'shipping'). */
    public static function slug(string $status): string
    {
        $status = strtolower(trim($status));

        return str_starts_with($status, 'wc-') ? substr($status, 3) : $status;
    }

    public static function isValidSlug(string $slug): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9\-_]{0,63}$/', $slug);
    }

    /**
     * Effective inbound map: defaults UNDER the seller's saved map.
     * A stored null/empty/invalid value is "no opinion" and falls
     * through to the default — a stored map can never drop an order.
     */
    public static function effectiveInboundMap(?string $storedJson): array
    {
        $stored = self::decodeMap($storedJson);
        $clean = [];
        foreach ($stored as $woo => $ours) {
            $woo = self::slug((string) $woo);
            if (self::isValidSlug($woo) && is_string($ours) && in_array($ours, self::OUR_STATUSES, true)) {
                $clean[$woo] = $ours;
            }
        }

        return array_merge(self::DEFAULT_INBOUND_MAP, $clean);
    }

    /**
     * Default push map for a store. When the store actually has the
     * custom status, use it: Ready to Ship -> call-confirmed, Shipped
     * -> shipping (Sitara). Otherwise fall back to core 'processing'.
     * Returned defaults to 'cancelled', never 'refunded': a refunded
     * status creates a refund record in Woo and distorts reports for
     * COD orders where no money was taken. The seller can change it.
     *
     * @param  list<string>  $storeSlugs
     */
    public static function defaultPushMap(array $storeSlugs = []): array
    {
        $has = fn (string $slug) => in_array($slug, $storeSlugs, true);

        return [
            'Processing' => $has('call-confirmed') ? 'call-confirmed' : 'processing',
            'On Hold'    => 'on-hold',
            'Shipped'    => $has('shipping') ? 'shipping' : 'processing',
            'Delivered'  => 'completed',
            'Returned'   => 'cancelled',
            'Cancelled'  => 'cancelled',
            'Incomplete' => 'failed',
        ];
    }

    /**
     * Effective push map: store-aware defaults UNDER the seller's
     * saved map. A saved null is a real choice ("send no update")
     * and wins; a saved slug must look like a slug.
     */
    public static function effectivePushMap(?string $storedJson, array $storeSlugs = []): array
    {
        $map = self::defaultPushMap($storeSlugs);
        foreach (self::decodeMap($storedJson) as $ours => $woo) {
            if (! in_array($ours, self::PUSHABLE_STATUSES, true)) {
                continue;
            }
            if ($woo === null || $woo === '') {
                $map[$ours] = null;
            } elseif (is_string($woo) && self::isValidSlug(self::slug($woo))) {
                $map[$ours] = self::slug($woo);
            }
        }

        return $map;
    }

    private static function decodeMap(?string $json): array
    {
        if ($json === null || trim($json) === '') {
            return [];
        }
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    // ------------------------------------------------------------------ store statuses

    /**
     * The store statuses we last fetched for this connection
     * ([{slug, name, total}]), or the Woo core list when never fetched.
     */
    public static function cachedStoreStatuses(IntegrationConnection $conn): array
    {
        $stored = Schema::hasColumn('integration_connections', 'woo_store_statuses')
            ? self::decodeMap($conn->woo_store_statuses ?? null)
            : [];
        $list = [];
        foreach ($stored as $row) {
            if (is_array($row) && ! empty($row['slug'])) {
                $list[] = [
                    'slug'  => self::slug((string) $row['slug']),
                    'name'  => (string) ($row['name'] ?? $row['slug']),
                    'total' => (int) ($row['total'] ?? 0),
                ];
            }
        }

        return $list !== [] ? $list : array_map(
            fn ($s) => $s + ['total' => 0],
            self::CORE_WOO_STATUSES
        );
    }

    /** @return list<string> */
    public static function cachedStoreSlugs(IntegrationConnection $conn): array
    {
        return array_column(self::cachedStoreStatuses($conn), 'slug');
    }

    /**
     * Fetch the store's real statuses (custom ones included) from
     * GET /wp-json/wc/v3/reports/orders/totals and cache them on the
     * connection. Best-effort: any failure keeps the cached list.
     *
     * @return array{statuses: list<array{slug:string,name:string,total:int}>, fetched: bool}
     */
    public function fetchStoreStatuses(IntegrationConnection $conn): array
    {
        $creds = $conn->credentials_enc ?? [];
        $ck = (string) ($creds['ck'] ?? '');
        $cs = (string) ($creds['cs'] ?? '');
        if ($ck === '' || $cs === '' || ! $conn->site_url) {
            return ['statuses' => self::cachedStoreStatuses($conn), 'fetched' => false];
        }

        try {
            $rows = $this->client->getOrderStatusTotals($conn->site_url, $ck, $cs);
        } catch (\Throwable $e) {
            Log::warning('integration.woo.status_fetch.failed', [
                'connection_id' => $conn->id, 'error' => $e->getMessage(),
            ]);

            return ['statuses' => self::cachedStoreStatuses($conn), 'fetched' => false];
        }

        if ($rows === []) {
            return ['statuses' => self::cachedStoreStatuses($conn), 'fetched' => false];
        }

        if (Schema::hasColumn('integration_connections', 'woo_store_statuses')) {
            $conn->forceFill([
                'woo_store_statuses' => json_encode($rows),
                'woo_statuses_synced_at' => now(),
            ])->saveQuietly();
        }

        return ['statuses' => $rows, 'fetched' => true];
    }

    // ------------------------------------------------------------------ origin badge

    /**
     * Small origin mark shown beside our status on the order list and
     * detail page (owner 2026-12-17, universal for every seller): when
     * the order came from WooCommerce and the store's raw status says
     * something our status does not (call-confirmed behind Processing,
     * shipping behind Shipped), return its human label so the UI can
     * print "WooCommerce · Call Confirmed" in small text beside ours.
     * Null when there is no Woo origin or the raw status is the same
     * word as ours (pending behind Pending adds nothing).
     *
     * @return array{slug:string,label:string}|null
     */
    public static function originBadge(?string $rawWooStatus, string $ourStatus): ?array
    {
        if ($rawWooStatus === null || trim($rawWooStatus) === '') {
            return null;
        }
        $slug = self::slug($rawWooStatus);
        if (! self::isValidSlug($slug)) {
            return null;
        }
        $label = ucwords(str_replace(['-', '_'], ' ', $slug));
        if (strcasecmp($label, $ourStatus) === 0) {
            return null;
        }

        return ['slug' => $slug, 'label' => $label];
    }

    // ------------------------------------------------------------------ suggestions

    /**
     * Name-matched suggestion for a store status the seller has not
     * mapped yet, so the screen can pre-fill it and the seller only
     * confirms. Null when nothing sensible matches.
     */
    public static function suggestInbound(string $slug, string $name = ''): ?string
    {
        $hay = strtolower($slug . ' ' . $name);
        $rules = [
            'On Hold'    => ['on-hold', 'on hold', 'hold', 'waiting', 'awaiting'],
            'Incomplete' => ['failed', 'incomplete', 'abandoned', 'unpaid', 'checkout-draft', 'checkout draft', 'draft'],
            'Shipped'    => ['shipping', 'shipped', 'dispatch', 'courier', 'in-transit', 'in transit', 'on-the-way', 'out-for-delivery'],
            'Delivered'  => ['completed', 'delivered', 'complete'],
            'Returned'   => ['returned', 'return', 'rto'],
            'Cancelled'  => ['cancelled', 'canceled', 'cancel', 'refunded', 'refund'],
            'Processing' => ['call-confirmed', 'confirmed', 'confirm', 'ready-to-ship', 'ready to ship', 'processing', 'packing', 'packed'],
            'Pending'    => ['pending', 'new-order', 'new order', 'no-answer', 'no answer', 'phone-off', 'phone off', 'call-later', 'call later', 'not-reachable', 'unreachable', 'no-response', 'no response'],
        ];
        foreach ($rules as $ours => $needles) {
            foreach ($needles as $needle) {
                if (str_contains($hay, $needle)) {
                    // Woo core 'processing' lands Pending by owner rule;
                    // only customs suggesting processing mean Ready to Ship.
                    if ($slug === 'processing') {
                        return 'Pending';
                    }

                    return $ours;
                }
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ unmapped

    /**
     * Orders sitting in a Woo status nobody has mapped yet, grouped
     * by that raw status, for the seller screen warning.
     *
     * @return list<array{wooStatus:string, orders:int}>
     */
    public static function unmappedSummary(IntegrationConnection $conn): array
    {
        if (! Schema::hasColumn('external_orders', 'status_unmapped')) {
            return [];
        }

        return DB::table('external_orders')
            ->where('connection_id', $conn->id)
            ->where('status_unmapped', true)
            ->groupBy('last_seen_status')
            ->selectRaw('last_seen_status, COUNT(*) as c')
            ->get()
            ->map(fn ($r) => ['wooStatus' => (string) $r->last_seen_status, 'orders' => (int) $r->c])
            ->all();
    }
}
