<?php

// Goes in: app/Services/Integrations/WooCommerceConnectService.php (new file).
// Orchestrates the full WooCommerce connect flow:
//   1. Validate credentials shape
//   2. Test the connection (queued job calls this)
//   3. Register the four webhooks on the seller's site
//   4. Kick off the product import job
//
// All calls to the seller's site go through WooCommerceClient (which uses Guzzle with
// the same no-redirect, TLS-verify, timeout settings as SafeHttp).
// Never call this directly from a web request — the controller queues TestWooConnectionJob.

namespace App\Services\Integrations;

use App\Jobs\Integrations\EnsureWooShippingZoneJob;
use App\Jobs\Integrations\RegisterWooWebhooksJob;
use App\Jobs\Integrations\ImportWooProductsJob;
use App\Models\IntegrationConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WooCommerceConnectService
{
    // The four webhook topics we register on every WooCommerce site.
    public const WEBHOOK_TOPICS = [
        'order.created',
        'order.updated',
        'product.created',
        'product.updated',
    ];

    // Default WooCommerce status → our status, stored on each new
    // connection. This map decides WHERE an order lands — never
    // WHETHER it lands.
    // Owner order 2026-12-07: a WooCommerce order must land as Pending like
    // every other order — the seller approves it (Pending → Processing)
    // before it can appear in Delivery / Ready to Ship. WooCommerce's own
    // "processing" only means the shop received it; it must NOT skip our
    // approval step and go straight to delivery.
    // Owner order 2026-12-09 (the standing rule, replacing every earlier
    // status filter): WooCommerce order status is NOT our concern. No
    // status is ever skipped, on any import path — a live diagnosis
    // found 44 of one store's last 100 orders sat in two custom statuses
    // ('call-confirmed', 'shipping') and never arrived here at all, and
    // the store's totals must be able to match ours exactly. The known
    // statuses below land at their sensible workflow equivalents (this
    // is the same table as WooCommerceOrderImporter::STATUS_MAP — a
    // test pins the two together); the two custom statuses mean:
    //   'call-confirmed' — the customer confirmed by phone and the store
    //     has not shipped yet: an open order, Pending like the rest.
    //   'shipping' — the parcel is already with the courier: Shipped.
    // ANY status in neither map — a plugin's invention, a future
    // WooCommerce status, 'autosave', anything — still imports and
    // lands as Pending (the importer's fallback), with the raw status
    // string kept on the order's external_orders row.
    // Mapping defaults (owner-approved 2026-12-17, see
    // WooStatusMappingService): call-confirmed lands Ready to Ship
    // (Processing), on-hold lands On Hold, failed lands Incomplete.
    // The seller can remap any of these per store; a saved entry wins.
    public const DEFAULT_STATUS_MAP = WooStatusMappingService::DEFAULT_INBOUND_MAP;

    /**
     * The status map a connection actually runs with: the platform
     * defaults UNDER the connection's stored map. A stored map saved
     * before a platform default existed (e.g. one holding only
     * processing / on-hold) used to REPLACE the defaults wholesale, so
     * new default statuses never reached older connections — the exact
     * gap that kept 'shipping' / 'call-confirmed' orders out. Merging
     * lets a stored entry that names a workflow status still win,
     * while new defaults fill the gaps. (A stored null no longer
     * disables a status: the importer reads it as "no opinion" and
     * falls through to the known table / Pending — under the standing
     * no-filter rule a stored map can never drop an order.) Falls back
     * to the plain defaults when the stored value is empty or not a
     * JSON object.
     */
    public static function effectiveStatusMap(?string $storedJson): array
    {
        return WooStatusMappingService::effectiveInboundMap($storedJson);
    }

    public function __construct(
        private readonly WooCommerceClient $client,
        private readonly IntegrationHost   $host,
    ) {
    }

    // ------------------------------------------------------------------ connect flow

    /**
     * Save the WooCommerce credentials and queue the connection test + webhook registration.
     * Called by WooConnectController::store().
     * Returns the connection (status = pending until the test job completes).
     *
     * Credentials shape:  { ck: string, cs: string }   (consumer key, consumer secret)
     */
    public function saveAndQueue(int $businessId, string $siteUrl, string $ck, string $cs): IntegrationConnection
    {
        // Validate the site URL shape (no DNS; that happens in the job).
        SafeHttp::validateShape($siteUrl);

        // Upsert the connection row. One WooCommerce connection per shop.
        $conn = IntegrationConnection::query()
            ->forBusiness($businessId)
            ->where('platform', 'woo')
            ->first();

        // Generate a new webhook secret and unguessable public token every time credentials are updated.
        $secret = 'whsec_' . Str::random(40);
        $token  = Str::random(48);

        $data = [
            'business_id'         => $businessId,
            'platform'            => 'woo',
            'site_url'            => rtrim($siteUrl, '/'),
            'status'              => 'pending',
            'credentials_enc'     => ['ck' => $ck, 'cs' => $cs],
            'webhook_secret_enc'  => $secret,
            'webhook_secret_last4'=> substr($secret, -4),
            'public_token'        => $token,
            'failure_count'       => 0,
            'last_error'          => null,
            'woo_status_map'      => json_encode(self::DEFAULT_STATUS_MAP),
            'woo_webhook_ids'     => json_encode([]),
        ];

        if ($conn) {
            $conn->fill($data)->save();
        } else {
            $conn = IntegrationConnection::create($data);
        }

        // Queue the test + webhook registration job.
        dispatch(new RegisterWooWebhooksJob($conn->id));

        return $conn->fresh();
    }

    /**
     * Owner's simple rule (2026-12-07): a WooCommerce store with NO
     * shipping method cannot take orders at all ("this order requires
     * a shipping option"), and sellers should never hit that wall.
     * So, once at connect: if the store already has any shipping
     * method in any zone, do nothing. If it has none, create ONE zone
     * for Bangladesh with ONE flat rate — and the rate is NOT a new
     * setting: it is the seller's existing outside-Dhaka default
     * delivery charge (business.default_delivery_cost_outside), the
     * same single place every delivery charge in the app comes from.
     * Best-effort only: any failure is logged and never breaks the
     * connection. Returns 'exists' | 'created' | 'failed'.
     */
    public function ensureShippingZone(IntegrationConnection $conn): string
    {
        $creds = $conn->credentials_enc;
        $ck    = (string) ($creds['ck'] ?? '');
        $cs    = (string) ($creds['cs'] ?? '');

        try {
            foreach ($this->client->listShippingZones($conn->site_url, $ck, $cs) as $zone) {
                $zoneId = (int) ($zone['id'] ?? 0);
                if ($zoneId <= 0) {
                    continue; // id 0 is Woo's catch-all pseudo-zone
                }
                if ($this->client->listShippingZoneMethods($conn->site_url, $ck, $cs, $zoneId) !== []) {
                    return 'exists';
                }
            }

            $settings = app(\App\Services\SettingsService::class);
            $cost = (string) (float) $settings->bizGet(
                (int) $conn->business_id,
                "business.{$conn->business_id}.default_delivery_cost_outside",
                'business.default_delivery_cost_outside',
                120
            );

            $zoneId = $this->client->createShippingZone($conn->site_url, $ck, $cs, 'Bangladesh');
            if (! $zoneId) {
                Log::warning('integration.woo.shipping_zone.failed', ['connection_id' => $conn->id, 'step' => 'create_zone']);

                return 'failed';
            }
            if (! $this->client->setShippingZoneLocations($conn->site_url, $ck, $cs, $zoneId, [['code' => 'BD', 'type' => 'country']])
                || ! $this->client->createShippingZoneMethod($conn->site_url, $ck, $cs, $zoneId, $cost)) {
                Log::warning('integration.woo.shipping_zone.failed', ['connection_id' => $conn->id, 'step' => 'configure_zone', 'zone_id' => $zoneId]);

                return 'failed';
            }

            Log::info('integration.woo.shipping_zone.created', ['connection_id' => $conn->id, 'zone_id' => $zoneId, 'cost' => $cost]);

            return 'created';
        } catch (\Throwable $e) {
            Log::warning('integration.woo.shipping_zone.failed', ['connection_id' => $conn->id, 'error' => $e->getMessage()]);

            return 'failed';
        }
    }

    // ------------------------------------------------------------------ webhook registration (called from job)

    /**
     * Run inside RegisterWooWebhooksJob. Tests the connection, registers webhooks, marks active.
     * Returns array of check results for the UI.
     */
    public function connectAndRegister(IntegrationConnection $conn): array
    {
        $creds = $conn->credentials_enc;
        $ck    = (string) ($creds['ck'] ?? '');
        $cs    = (string) ($creds['cs'] ?? '');
        $checks = [];

        // --- Step 1: Test credentials
        try {
            $this->client->testConnection($conn->site_url, $ck, $cs);
            $checks['credentials'] = ['ok' => true, 'message' => 'Connected to your WooCommerce store.'];
        } catch (\Throwable $e) {
            $checks['credentials'] = ['ok' => false, 'message' => $this->friendlyError($e)];
            $this->markFailed($conn, $checks['credentials']['message']);

            return $checks;
        }

        // --- Step 2: Delete any stale webhooks from a previous connection attempt
        $existingIds = json_decode((string) ($conn->woo_webhook_ids ?? '[]'), true) ?? [];
        foreach ($existingIds as $wid) {
            try {
                $this->client->deleteWebhook($conn->site_url, $ck, $cs, (int) $wid);
            } catch (\Throwable) {
                // ignore — it may already be gone
            }
        }

        // --- Step 3: Register the four webhooks
        $deliveryBase = config('app.url') . '/api/webhooks/woo/' . $conn->public_token;
        $secret       = (string) $conn->webhook_secret_enc;
        $registeredIds = [];

        foreach (self::WEBHOOK_TOPICS as $topic) {
            try {
                $wid = $this->client->createWebhook(
                    $conn->site_url, $ck, $cs,
                    $topic,
                    $deliveryBase . '/' . str_replace('.', '/', $topic),
                    $secret,
                );
                $registeredIds[] = $wid;
            } catch (\Throwable $e) {
                $checks['webhooks'] = ['ok' => false, 'message' => $this->friendlyError($e)];
                $this->markFailed($conn, $checks['webhooks']['message']);

                return $checks;
            }
        }

        $checks['webhooks'] = ['ok' => true, 'message' => 'Webhooks registered on your store.'];

        // --- Step 4: Mark active, store registered webhook IDs
        $conn->update([
            'status'          => 'active',
            'woo_webhook_ids' => json_encode($registeredIds),
            'failure_count'   => 0,
            'last_error'      => null,
            'last_success_at' => now(),
        ]);

        // --- Step 5: Ensure the store has at least one shipping method (now that it is active)
        dispatch(new EnsureWooShippingZoneJob($conn->id));

        // --- Step 6: Kick off product import
        dispatch(new ImportWooProductsJob($conn->id));
        $checks['products'] = ['ok' => true, 'message' => 'Product import started.'];

        return $checks;
    }

    // ------------------------------------------------------------------ disconnect

    public function disconnect(IntegrationConnection $conn): void
    {
        $creds = $conn->credentials_enc ?? [];
        $ck    = (string) ($creds['ck'] ?? '');
        $cs    = (string) ($creds['cs'] ?? '');

        $ids = json_decode((string) ($conn->woo_webhook_ids ?? '[]'), true) ?? [];
        foreach ($ids as $wid) {
            try {
                $this->client->deleteWebhook($conn->site_url, $ck, $cs, (int) $wid);
            } catch (\Throwable) {
            }
        }

        $conn->update([
            'status'          => 'disabled',
            'woo_webhook_ids' => json_encode([]),
            'credentials_enc' => null,
            'last_error'      => 'Disconnected by seller.',
        ]);
    }

    // ------------------------------------------------------------------ helpers

    public function statusMap(IntegrationConnection $conn): array
    {
        return self::effectiveStatusMap($conn->woo_status_map);
    }

    private function markFailed(IntegrationConnection $conn, string $error): void
    {
        $conn->update([
            'status'       => 'failed',
            'last_error'   => $error,
            'failure_count'=> $conn->failure_count + 1,
        ]);
    }

    public function friendlyError(\Throwable $e): string
    {
        return self::formatFriendlyError($e);
    }

    public static function formatFriendlyError(\Throwable $e): string
    {
        $m = $e->getMessage();

        if ($e instanceof \Illuminate\Queue\MaxAttemptsExceededException
            || $e instanceof \Illuminate\Queue\TimeoutExceededException) {
            return 'Your site took too long to respond. Try again, or check your site is running.';
        }

        return match (true) {
            str_contains($m, 'HTTP 401') || str_contains($m, 'HTTP 403') || str_contains($m, ' 401 ') || str_contains($m, ' 403 ')
                => 'Your WooCommerce key or secret is wrong. Check the credentials in WooCommerce > Settings > Advanced > REST API.',
            str_contains($m, 'HTTP 404') || str_contains($m, ' 404 ')
                => 'Could not find the WooCommerce REST API on your site. Make sure WooCommerce is installed and pretty permalinks are on.',
            str_contains($m, 'HTTP 508') || stripos($m, 'Resource Limit') !== false
                => 'Your website hosting hit its temporary traffic limit while we tested the connection. Wait a minute and try again.',
            str_contains($m, 'HTTP 429')
                => 'Your website temporarily limited requests while we tested the connection. Wait a minute and try again.',
            preg_match('/HTTP 50[234]\b/', $m) === 1
                => 'Your website server is temporarily busy or unavailable. Wait a minute and try again.',
            preg_match('/HTTP 5\d\d\b/', $m) === 1
                => 'Your website had a temporary server error while we tested the connection. Wait a minute and try again.',
            str_contains($m, 'non-JSON')
                => 'Your website returned a web page instead of the WooCommerce API. Check if a maintenance or security screen is blocking API access.',
            str_contains($m, 'cURL error 6') || str_contains($m, 'Could not resolve')
                => 'Could not reach your site. Check that the URL is correct and the site is online.',
            str_contains($m, 'cURL error 60') || str_contains($m, 'SSL')
                => 'Your site\'s SSL certificate could not be verified. Check it is valid and not expired.',
            str_contains($m, 'timed out') || str_contains($m, 'cURL error 28') || stripos($m, 'exceeded the timeout') !== false
                => 'Your site took too long to respond. Try again, or check your site is running.',
            default => 'Your website could not finish the connection check right now. Wait a minute and try again.',
        };
    }
}
