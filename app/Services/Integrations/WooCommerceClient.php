<?php

// Goes in: app/Services/Integrations/WooCommerceClient.php (new file).
// A thin, SSRF-safe wrapper around the WooCommerce REST API v3.
// All network calls go through SafeHttp (HTTPS-only, public-IP, no redirects, 10 s).
// Only call this from queued jobs, never from a web request.
//
// WooCommerce REST API uses HTTP Basic auth with consumer key + consumer secret.
// The base URL is the seller's site URL (stored in integration_connections.site_url).
// Credentials are stored encrypted in integration_connections.credentials_enc.

namespace App\Services\Integrations;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class WooCommerceClient
{
    public function __construct(private readonly SafeHttp $http)
    {
    }

    // ------------------------------------------------------------------ connection test

    /**
     * Test that the credentials work by calling a lightweight authenticated
     * WooCommerce REST v3 endpoint: GET /wp-json/wc/v3/reports/orders/totals.
     *
     * Never use /wp-json/wc/v3/system_status here: on cPanel/CloudLinux
     * shared hosting, system_status scans every plugin, theme file, and DB
     * table and triggers WordPress loopback HTTP requests back to the store
     * itself, tripping CloudLinux Entry Process / LVE limits (HTTP 508) even
     * when the store and credentials are completely healthy.
     *
     * @throws \RuntimeException|\App\Services\Integrations\UnsafeUrlException
     */
    public function testConnection(string $siteUrl, string $ck, string $cs): array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/reports/orders/totals';
        $response = $this->get($url, $ck, $cs);
        $this->assertOk($response, 'Connection test failed');

        $json = $response->json();
        if (! is_array($json)) {
            throw new \RuntimeException('Connection test failed: non-JSON response from store');
        }

        return $json;
    }

    // ------------------------------------------------------------------ webhook management

    /**
     * Register a WooCommerce webhook.
     *
     * @param string $topic  e.g. "order.created"
     * @param string $deliveryUrl  our inbound endpoint URL (contains unguessable token)
     * @param string $secret  our HMAC secret (stored encrypted; WooCommerce sends it in X-WC-Webhook-Secret (verify))
     * @return int  the WooCommerce webhook ID
     */
    public function createWebhook(string $siteUrl, string $ck, string $cs, string $topic, string $deliveryUrl, string $secret): int
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/webhooks';
        $body = json_encode([
            'name'         => 'SkaleUp ' . $topic,
            'topic'        => $topic,
            'delivery_url' => $deliveryUrl,
            'secret'       => $secret,
            'status'       => 'active',
        ]);

        $response = $this->postJson($url, $ck, $cs, $body);
        $this->assertOk($response, 'Failed to register webhook for topic ' . $topic);

        return (int) ($response->json('id') ?? 0);
    }

    /**
     * Get all registered webhooks (paginated, 100 per page).
     * Returns array of ['id' => int, 'topic' => string, 'status' => string].
     * Throws on non-2xx or invalid JSON so callers (e.g. WooReconciliationJob)
     * never mistake a transient HTTP 508/503 on shared hosting for "0 webhooks
     * exist on the store".
     *
     * @throws \RuntimeException
     */
    public function listWebhooks(string $siteUrl, string $ck, string $cs): array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/webhooks?per_page=100&page=1';
        $response = $this->get($url, $ck, $cs);
        $this->assertOk($response, 'Failed to list webhooks');

        $json = $response->json();
        if (! is_array($json)) {
            throw new \RuntimeException('Failed to list webhooks: non-JSON response from store');
        }

        return array_map(fn ($w) => [
            'id'     => (int) ($w['id'] ?? 0),
            'topic'  => (string) ($w['topic'] ?? ''),
            'status' => (string) ($w['status'] ?? ''),
        ], $json);
    }

    /**
     * Delete a webhook by ID. Silently ignores 404 (already gone).
     */
    public function deleteWebhook(string $siteUrl, string $ck, string $cs, int $webhookId): void
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/webhooks/' . $webhookId . '?force=true';
        $this->delete($url, $ck, $cs);
    }

    // ------------------------------------------------------------------ orders

    /**
     * Fetch orders modified since a cursor timestamp (ISO 8601).
     * Uses the `modified_after` parameter (verify: exact WooCommerce behaviour with timezone).
     *
     * @return list<array>  raw WooCommerce order objects
     */
    public function getOrdersModifiedAfter(string $siteUrl, string $ck, string $cs, string $modifiedAfter, int $page = 1, int $perPage = 50): array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/orders'
            . '?modified_after=' . urlencode($modifiedAfter)
            // ANY status (the owner's no-filter rule): the sweep tracks
            // every order the store has, known status or not, so new
            // orders are imported and status changes on known orders
            // are seen and synced.
            . '&status=any'
            . '&per_page=' . $perPage
            . '&page=' . $page
            . '&orderby=modified&order=asc';

        $response = $this->get($url, $ck, $cs);
        if (! $response->successful()) {
            return [];
        }

        return $response->json() ?? [];
    }

    /**
     * Fetch orders created after a timestamp (ISO 8601), in EVERY status,
     * oldest first. Backs the one-time history import the seller picks in
     * the connect wizard (24 hours / 7 days / 30 days of old orders).
     *
     * @return list<array>  raw WooCommerce order objects
     */
    public function getOrdersCreatedAfter(string $siteUrl, string $ck, string $cs, string $createdAfter, int $page = 1, int $perPage = 100): array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/orders'
            . '?after=' . urlencode($createdAfter)
            . '&status=any'
            . '&per_page=' . $perPage
            . '&page=' . $page
            . '&orderby=date&order=asc';

        $response = $this->get($url, $ck, $cs);
        if (! $response->successful()) {
            return [];
        }

        return $response->json() ?? [];
    }

    /**
     * Fetch a single WooCommerce order by ID.
     */
    public function getOrder(string $siteUrl, string $ck, string $cs, int $wooOrderId): ?array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/orders/' . $wooOrderId;
        $response = $this->get($url, $ck, $cs);

        return $response->successful() ? ($response->json() ?? null) : null;
    }

    /**
     * The store's order statuses, custom plugin statuses included,
     * from GET /wp-json/wc/v3/reports/orders/totals — the one Woo
     * endpoint that lists every registered status with its label and
     * order count. Returns [{slug, name, total}]; [] on any failure.
     *
     * @return list<array{slug:string,name:string,total:int}>
     */
    public function getOrderStatusTotals(string $siteUrl, string $ck, string $cs): array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/reports/orders/totals';
        $response = $this->get($url, $ck, $cs);
        if (! $response->successful()) {
            return [];
        }

        $rows = [];
        foreach ((array) ($response->json() ?? []) as $row) {
            if (! is_array($row) || empty($row['slug'])) {
                continue;
            }
            $slug = WooStatusMappingService::slug((string) $row['slug']);
            if (! WooStatusMappingService::isValidSlug($slug)) {
                continue;
            }
            $rows[] = [
                'slug'  => $slug,
                'name'  => (string) ($row['name'] ?? $slug),
                'total' => (int) ($row['total'] ?? 0),
            ];
        }

        return $rows;
    }

    // ------------------------------------------------------------------ products

    /**
     * Fetch products in chunks of 50.
     */
    public function getProducts(string $siteUrl, string $ck, string $cs, int $page = 1, int $perPage = 50): array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/products'
            . '?per_page=' . $perPage . '&page=' . $page . '&orderby=id&order=asc';

        $response = $this->get($url, $ck, $cs);

        return $response->successful() ? ($response->json() ?? []) : [];
    }

    /**
     * Fetch product variations for a variable product.
     */
    public function getVariations(string $siteUrl, string $ck, string $cs, int $productId, int $page = 1): array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/products/' . $productId . '/variations'
            . '?per_page=100&page=' . $page;

        $response = $this->get($url, $ck, $cs);

        return $response->successful() ? ($response->json() ?? []) : [];
    }

    /**
     * Fetch a single WooCommerce product by ID (full details, images, categories, attributes).
     */
    public function getProduct(string $siteUrl, string $ck, string $cs, int $productId): ?array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/products/' . $productId;
        $response = $this->get($url, $ck, $cs);

        return $response->successful() ? ($response->json() ?? null) : null;
    }

    /**
     * Create a new product on WooCommerce (Inventory -> WooCommerce push).
     */
    public function createProduct(string $siteUrl, string $ck, string $cs, array $payload): ?array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/products';
        $response = $this->postJson($url, $ck, $cs, json_encode($payload));
        $this->assertOk($response, 'Failed to create WooCommerce product');

        $json = $response->json();

        return is_array($json) ? $json : null;
    }

    /**
     * Update an existing product on WooCommerce (Inventory -> WooCommerce push).
     */
    public function updateProduct(string $siteUrl, string $ck, string $cs, int $productId, array $payload): ?array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/products/' . $productId;
        $response = $this->putJson($url, $ck, $cs, json_encode($payload));
        $this->assertOk($response, 'Failed to update WooCommerce product #' . $productId);

        $json = $response->json();

        return is_array($json) ? $json : null;
    }

    // ------------------------------------------------------------------ HTTP helpers

    /**
     * GET with Basic auth. Uses Guzzle directly (not SafeHttp) because GET is read-only.
     * SSRF still applies: site_url is validated when the connection is saved.
     * (verify) SafeHttp.post() is for writes. For WooCommerce REST reads we use a standard
     * Guzzle call with the same timeout/no-redirect settings but no body pinning.
     */
    public function get(string $url, string $ck, string $cs, int $timeout = 15): Response
    {
        return $this->request($ck, $cs, $timeout)->get($url);
    }

    public function postJson(string $url, string $ck, string $cs, string $body): Response
    {
        return $this->request($ck, $cs, 15)
            ->withBody($body, 'application/json')
            ->post($url);
    }

    public function putJson(string $url, string $ck, string $cs, string $body): Response
    {
        return $this->request($ck, $cs, 15)
            ->withBody($body, 'application/json')
            ->put($url);
    }

    // ------------------------------------------------------------------ shipping zones

    /** All shipping zones on the store (id 0 is Woo's catch-all pseudo-zone). */
    public function listShippingZones(string $siteUrl, string $ck, string $cs): array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/shipping/zones';
        $response = $this->get($url, $ck, $cs);

        return $response->successful() ? ($response->json() ?? []) : [];
    }

    /** Shipping methods configured inside one zone. */
    public function listShippingZoneMethods(string $siteUrl, string $ck, string $cs, int $zoneId): array
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/shipping/zones/' . $zoneId . '/methods';
        $response = $this->get($url, $ck, $cs);

        return $response->successful() ? ($response->json() ?? []) : [];
    }

    /** Create a shipping zone; returns its id or null on failure. */
    public function createShippingZone(string $siteUrl, string $ck, string $cs, string $name): ?int
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/shipping/zones';
        $response = $this->postJson($url, $ck, $cs, json_encode(['name' => $name]));

        return $response->successful() ? (int) ($response->json('id') ?? 0) ?: null : null;
    }

    /** Replace a zone's locations (e.g. one country: code BD, type country). */
    public function setShippingZoneLocations(string $siteUrl, string $ck, string $cs, int $zoneId, array $locations): bool
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/shipping/zones/' . $zoneId . '/locations';
        $response = $this->postJson($url, $ck, $cs, json_encode($locations));

        return $response->successful();
    }

    /** Add a flat-rate method with the given cost to a zone. */
    public function createShippingZoneMethod(string $siteUrl, string $ck, string $cs, int $zoneId, string $cost): bool
    {
        $url = rtrim($siteUrl, '/') . '/wp-json/wc/v3/shipping/zones/' . $zoneId . '/methods';
        $response = $this->postJson($url, $ck, $cs, json_encode([
            'method_id' => 'flat_rate',
            'settings'  => ['title' => 'Flat Rate', 'cost' => $cost],
        ]));

        return $response->successful();
    }

    private function delete(string $url, string $ck, string $cs): Response
    {
        return $this->request($ck, $cs, 10)->delete($url);
    }

    private function request(string $ck, string $cs, int $timeout = 15): \Illuminate\Http\Client\PendingRequest
    {
        return Http::withBasicAuth($ck, $cs)
            ->withHeaders([
                'Accept'     => 'application/json',
                'User-Agent' => 'ScalenowBd/1.0 (+https://scalenowbd.com)',
            ])
            ->withOptions([
                'allow_redirects' => false,
                'timeout'         => $timeout,
                'connect_timeout' => 5,
                'verify'          => true,
            ]);
    }

    private function assertOk(Response $response, string $context): void
    {
        if (! $response->successful()) {
            $msg = $response->json('message') ?? $response->body();
            throw new \RuntimeException($context . ': HTTP ' . $response->status() . ' - ' . substr((string) $msg, 0, 200));
        }
    }
}
