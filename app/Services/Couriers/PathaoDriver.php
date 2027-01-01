<?php

namespace App\Services\Couriers;

use App\Models\CourierMethod;
use App\Models\Order;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Pathao Merchant API Driver — Version 2.0 (New) with seamless V1 backward compatibility.
 *
 * V2.0 Auth:
 *   - Uses `credentials.api_token` (Bearer token) + optional `credentials.refresh_token`.
 *   - Automatically refreshes expired tokens via `POST {{host}}/v2/refresh-token` and persists
 *     the rotated `api_token` / `refresh_token` encrypted back onto `CourierMethod`.
 *   - Supports Production (`https://courier-api.pathao.com`) and Sandbox (`https://courier-api-sandbox.pathao.com`).
 *
 * Legacy V1 Fallback:
 *   - Existing connections with `client_id` + `client_secret` + `client_email` + `password`
 *     continue working seamlessly on `https://api-hermes.pathao.com/aladdin/api/v1/*` until migrated to a V2 API Token.
 *
 * Fraud Check (Section 19):
 *   - Official V2 Fraud Check endpoint is still "Coming Soon" on Pathao.
 *   - Uses the verified merchant panel route (`POST https://merchant.pathao.com/api/v1/login` ->
 *     `POST https://merchant.pathao.com/api/v1/user/success`) when `client_email` + `password` are set.
 */
class PathaoDriver implements CourierDriver
{
    /** Pathao's own words from the last failed token/connection call, for the seller. */
    private ?string $lastTokenError = null;

    /** True when this connection is configured with Pathao Merchant API V2.0 credentials. */
    public function isV2(CourierMethod $method): bool
    {
        $c = $method->credentials ?? [];

        return trim((string) ($c['api_token'] ?? '')) !== ''
            || trim((string) ($c['refresh_token'] ?? '')) !== '';
    }

    /** Sandbox and production differ ONLY in the host + credentials; V2 paths live on courier-api.pathao.com/v2/*. */
    public function base(CourierMethod $method): string
    {
        $c = $method->credentials ?? [];
        if (! empty($c['base_url']) && is_string($c['base_url'])) {
            return rtrim(trim($c['base_url']), '/');
        }

        if (! empty($c['sandbox'])) {
            return 'https://courier-api-sandbox.pathao.com';
        }

        return $this->isV2($method)
            ? 'https://courier-api.pathao.com'
            : 'https://api-hermes.pathao.com';
    }

    private function apiPrefix(CourierMethod $method): string
    {
        return $this->isV2($method) ? '/v2' : '/aladdin/api/v1';
    }

    private function token(CourierMethod $method): ?string
    {
        $c = $method->credentials ?? [];

        // Pathao Merchant API V2.0: direct Bearer api_token (with optional refresh_token auto-refresh)
        if ($this->isV2($method)) {
            $cacheKey = 'pathao_v2_token_' . $method->id;
            if ($cached = Cache::get($cacheKey)) {
                return (string) $cached;
            }
            $direct = trim((string) ($c['api_token'] ?? ''));
            if ($direct !== '') {
                return $direct;
            }
            if (trim((string) ($c['refresh_token'] ?? '')) !== '') {
                return $this->refreshV2Token($method);
            }

            return null;
        }

        // Legacy Pathao API V1 OAuth password / refresh_token flow
        $key = 'pathao_token_' . $method->id;
        if ($cached = Cache::get($key)) {
            return $cached;
        }
        $refreshKey = 'pathao_refresh_' . $method->id;
        if ($refresh = Cache::get($refreshKey)) {
            $token = $this->issueV1Token($method, ['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
            if ($token) {
                return $token;
            }
            Cache::forget($refreshKey);
        }

        return $this->issueV1Token($method, [
            'username' => (string) ($c['client_email'] ?? ''),
            'password' => (string) ($c['password'] ?? ''),
            'grant_type' => 'password',
        ]);
    }

    /**
     * POST {{host}}/v2/refresh-token — rotates V2 Bearer `api_token` and `refresh_token`.
     */
    public function refreshV2Token(CourierMethod $method): ?string
    {
        $c = $method->credentials ?? [];
        $refreshToken = trim((string) ($c['refresh_token'] ?? ''));
        if ($refreshToken === '') {
            return null;
        }

        try {
            $res = Http::timeout(20)->connectTimeout(6)
                ->withHeaders(['Content-Type' => 'application/json', 'Accept' => 'application/json'])
                ->post($this->base($method) . '/v2/refresh-token', [
                    'refresh_token' => $refreshToken,
                ]);
            $body = $res->json() ?? [];
            $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
            $newToken = trim((string) ($data['api_token'] ?? ''));
            if ($res->successful() && $newToken !== '') {
                $ttl = max(300, (int) ($data['expires_in'] ?? 3600) - 300);
                Cache::put('pathao_v2_token_' . $method->id, $newToken, now()->addSeconds($ttl));

                // Persist rotated tokens encrypted back to CourierMethod when model exists in DB
                $c['api_token'] = $newToken;
                if (! empty($data['refresh_token'])) {
                    $c['refresh_token'] = (string) $data['refresh_token'];
                }
                if ($method->exists) {
                    $method->credentials = $c;
                    $method->save();
                }

                return $newToken;
            }
            $this->lastTokenError = trim((string) ($body['message'] ?? ('HTTP ' . $res->status())));
        } catch (\Throwable $e) {
            $this->lastTokenError = $e->getMessage();
        }

        return null;
    }

    private function issueV1Token(CourierMethod $method, array $grant): ?string
    {
        $c = $method->credentials ?? [];
        try {
            $res = Http::timeout(30)->connectTimeout(8)->post($this->base($method) . '/aladdin/api/v1/issue-token', $grant + [
                'client_id' => (string) ($c['client_id'] ?? ''),
                'client_secret' => (string) ($c['client_secret'] ?? ''),
            ]);
            $token = $res->json('access_token');
            if ($res->successful() && $token) {
                $ttl = max(60, (int) ($res->json('expires_in') ?? 3000) - 300);
                Cache::put('pathao_token_' . $method->id, $token, now()->addSeconds($ttl));
                if ($refresh = $res->json('refresh_token')) {
                    Cache::put('pathao_refresh_' . $method->id, $refresh, now()->addDays(30));
                }

                return $token;
            }
            $this->lastTokenError = trim((string) ($res->json('message') ?? $res->json('error_description') ?? $res->json('error') ?? ''));
            if ($this->lastTokenError === '') {
                $this->lastTokenError = 'HTTP ' . $res->status();
            }
        } catch (\Throwable $e) {
            $this->lastTokenError = $e->getMessage();
        }

        return null;
    }

    /**
     * Send an authenticated request with automatic single-retry token refresh on HTTP 401 (V2).
     */
    private function request(CourierMethod $method, string $httpMethod, string $relativePath, array $payload = []): Response
    {
        $url = $this->base($method) . $this->apiPrefix($method) . $relativePath;
        $bearer = (string) $this->token($method);

        $send = function (string $tok) use ($httpMethod, $url, $payload): Response {
            $client = Http::timeout(30)->connectTimeout(8)
                ->withHeaders(['Content-Type' => 'application/json', 'Accept' => 'application/json'])
                ->withToken($tok);

            return strtolower($httpMethod) === 'post'
                ? $client->post($url, $payload)
                : $client->get($url, $payload);
        };

        $res = $send($bearer);
        if ($res->status() === 401 && $this->isV2($method)) {
            Cache::forget('pathao_v2_token_' . $method->id);
            $refreshed = $this->refreshV2Token($method);
            if ($refreshed !== null && $refreshed !== $bearer) {
                $res = $send($refreshed);
            }
        }

        return $res;
    }

    /**
     * Resolve Pathao `recipient_city` and `recipient_zone` from district/area when not explicitly provided.
     * Required by Pathao V2 `POST /v2/orders`.
     *
     * @return array{city_id: ?int, zone_id: ?int, area_id: ?int}
     */
    private function resolveLocationIds(Order $order, CourierMethod $method): array
    {
        $c = $method->credentials ?? [];
        $cityId = ! empty($c['default_city_id']) ? (int) $c['default_city_id'] : null;
        $zoneId = ! empty($c['default_zone_id']) ? (int) $c['default_zone_id'] : null;
        $areaId = ! empty($c['default_area_id']) ? (int) $c['default_area_id'] : null;

        $district = strtolower(trim((string) ($order->effectiveDistrict() ?? $order->district ?? '')));
        $area = strtolower(trim((string) ($order->area ?? '')));
        $fullAddr = strtolower(trim((string) ($order->customer_address ?? $order->address ?? '') . ' ' . $area . ' ' . $district));

        if ($cityId === null) {
            $cities = $this->getCities($method);
            foreach ($cities as $ct) {
                $cname = strtolower(trim((string) ($ct['city_name'] ?? '')));
                if ($cname !== '' && ($district === $cname || str_contains($district, $cname) || str_contains($fullAddr, $cname))) {
                    $cityId = (int) $ct['city_id'];
                    break;
                }
            }
            if ($cityId === null && $cities !== []) {
                // Default to Dhaka (city_id=1) when district mentions dhaka or first matching city
                foreach ($cities as $ct) {
                    if (str_contains(strtolower((string) ($ct['city_name'] ?? '')), 'dhaka')) {
                        $cityId = (int) $ct['city_id'];
                        break;
                    }
                }
                $cityId ??= (int) ($cities[0]['city_id'] ?? 1);
            }
        }

        if ($cityId !== null && $zoneId === null) {
            $zones = $this->getZones($method, $cityId);
            foreach ($zones as $zn) {
                $zname = strtolower(trim((string) ($zn['zone_name'] ?? '')));
                if ($zname !== '' && ($area === $zname || ($area !== '' && str_contains($zname, $area)) || str_contains($fullAddr, $zname))) {
                    $zoneId = (int) $zn['zone_id'];
                    break;
                }
            }
            if ($zoneId === null && $zones !== []) {
                $zoneId = (int) ($zones[0]['zone_id'] ?? 0) ?: null;
            }
        }

        return ['city_id' => $cityId, 'zone_id' => $zoneId, 'area_id' => $areaId];
    }

    /** Build a single Pathao order payload compatible with V2 (and V1). */
    private function buildOrderPayload(Order $order, CourierMethod $method, int $storeId, array $opts = []): array
    {
        $c = $method->credentials ?? [];
        $itemQty = max(1, (int) ($order->relationLoaded('items') ? $order->items->sum('qty') : 1));
        $itemDesc = $order->relationLoaded('items') && $order->items->isNotEmpty()
            ? mb_substr($order->items->map(fn ($i) => $i->product_name ?? $i->name ?? null)->filter()->implode(', '), 0, 255)
            : null;
        $weight = isset($opts['item_weight']) && is_numeric($opts['item_weight'])
            ? max(0.5, min(10.0, (float) $opts['item_weight']))
            : 0.5;

        $payload = [
            'store_id' => $storeId,
            'merchant_order_id' => (string) ($order->invoice ?? $order->invoice_no ?? $order->id),
            'recipient_name' => mb_substr(trim((string) $order->customer_name), 0, 100),
            'recipient_phone' => self::phone11($order->customer_phone),
            'recipient_address' => \App\Services\OrderService::composeAddress($order->address ?? $order->customer_address ?? null, $order->area ?? null, $order->district ?? null),
            'delivery_type' => (int) ($opts['delivery_type'] ?? 48), // 48 = Normal, 12 = On Demand
            'item_type' => (int) ($opts['item_type'] ?? 2), // 1 = Document, 2 = Parcel
            'special_instruction' => $order->delivery_note ?? $method->default_shipping_note,
            'item_quantity' => $itemQty,
            'item_weight' => $weight,
            'amount_to_collect' => (int) round($order->codAmount()),
        ];

        if ($itemDesc) {
            $payload['item_description'] = $itemDesc;
        }
        if (! empty($order->alt_phone)) {
            $alt11 = self::phone11($order->alt_phone);
            if (strlen($alt11) === 11) {
                $payload['recipient_secondary_phone'] = $alt11;
            }
        }

        // V2 requires recipient_city & recipient_zone; resolve automatically when not passed in $opts
        $cityId = isset($opts['recipient_city']) ? (int) $opts['recipient_city'] : null;
        $zoneId = isset($opts['recipient_zone']) ? (int) $opts['recipient_zone'] : null;
        $areaId = isset($opts['recipient_area']) ? (int) $opts['recipient_area'] : null;

        if ($this->isV2($method) && ($cityId === null || $zoneId === null)) {
            $loc = $this->resolveLocationIds($order, $method);
            $cityId ??= $loc['city_id'];
            $zoneId ??= $loc['zone_id'];
            $areaId ??= $loc['area_id'];
        } else {
            if ($cityId === null && ! empty($c['default_city_id'])) {
                $cityId = (int) $c['default_city_id'];
            }
            if ($zoneId === null && ! empty($c['default_zone_id'])) {
                $zoneId = (int) $c['default_zone_id'];
            }
            if ($areaId === null && ! empty($c['default_area_id'])) {
                $areaId = (int) $c['default_area_id'];
            }
        }

        if ($cityId !== null && $cityId > 0) {
            $payload['recipient_city'] = $cityId;
        }
        if ($zoneId !== null && $zoneId > 0) {
            $payload['recipient_zone'] = $zoneId;
        }
        if ($areaId !== null && $areaId > 0) {
            $payload['recipient_area'] = $areaId;
        }

        return $payload;
    }

    /** POST /v2/orders (or /aladdin/api/v1/orders for legacy V1). */
    public function createBooking(Order $order, CourierMethod $method, array $opts = []): array
    {
        $c = $method->credentials ?? [];
        $storeId = $opts['store_id'] ?? ($order->pickupStore?->store_id ?? ($c['store_id'] ?? null));
        if (! $storeId) {
            return ['ok' => false, 'error' => __('Pathao needs a pickup store - sync stores in Settings and pick one')];
        }
        if (! $this->token($method)) {
            return ['ok' => false, 'error' => __('Pathao authentication failed - check your Pathao API V2 Token in Settings')];
        }
        try {
            $payload = $this->buildOrderPayload($order, $method, (int) $storeId, $opts);
            $res = $this->request($method, 'POST', '/orders', $payload);
            $body = $res->json() ?? [];
            $data = $body['data'] ?? [];
            if ($res->successful() && ! empty($data['consignment_id'])) {
                return [
                    'ok' => true,
                    'tracking_id' => (string) $data['consignment_id'],
                    'consignment_id' => (string) $data['consignment_id'],
                    'delivery_fee' => isset($data['delivery_fee']) ? (float) $data['delivery_fee'] : null,
                    'raw' => $body,
                ];
            }

            return ['ok' => false, 'error' => $this->formatApiError($body, $res->status(), 'Pathao rejected the booking'), 'raw' => $body];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => __('Could not reach :courier: :detail', ['courier' => 'Pathao', 'detail' => $e->getMessage()])];
        }
    }

    /** GET /v2/orders/{consignment_id} (or V1 /orders/{id}/info). */
    public function getStatus(Order $order, CourierMethod $method): array
    {
        try {
            $cid = (string) ($order->consignment_id ?: $order->tracking_id);
            $path = $this->isV2($method) ? ('/orders/' . rawurlencode($cid)) : ('/orders/' . rawurlencode($cid) . '/info');
            $res = $this->request($method, 'GET', $path);
            $body = $res->json() ?? [];
            $status = $body['data']['order_status_slug'] ?? $body['data']['order_status'] ?? $body['order_status_slug'] ?? $body['order_status'] ?? null;
            if ($res->successful() && $status) {
                return ['ok' => true, 'courier_status' => (string) $status, 'raw' => $body];
            }

            return ['ok' => false, 'error' => __('Status check failed (HTTP :status)', ['status' => $res->status()])];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => __('Could not reach :courier: :detail', ['courier' => 'Pathao', 'detail' => $e->getMessage()])];
        }
    }

    /** POST /v2/orders/info/batch — fetch status for multiple consignments in one call. */
    public function getBatchOrderInfo(array $consignmentIds, CourierMethod $method): array
    {
        if (! $this->isV2($method) || $consignmentIds === []) {
            return [];
        }
        try {
            $res = $this->request($method, 'POST', '/orders/info/batch', [
                'consignment_ids' => array_values(array_map('strval', $consignmentIds)),
            ]);
            $data = $res->json('data');

            return $res->successful() && is_array($data) ? $data : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** Pathao V2 has no cancel endpoint yet — cancel locally and in Pathao panel. */
    public function cancelBooking(Order $order, CourierMethod $method): array
    {
        return ['ok' => true, 'note' => 'Pathao has no cancel API - also cancel this parcel in the Pathao panel'];
    }

    /** Pathao wants exactly 11 digits; strip +880/880 prefixes. */
    public static function phone11(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (str_starts_with($digits, '880') && strlen($digits) === 13) {
            $digits = substr($digits, 2);
        }

        return $digits;
    }

    /**
     * Fraud Check / Success Rate Checker via Pathao Merchant Panel route (Section 19).
     * Official Pathao V2 Fraud Check is still "Coming Soon", so this uses the verified
     * merchant panel login (`client_email` + `password`) + `/api/v1/user/success`.
     */
    public function fraudCheck(string $phone, CourierMethod $method): ?array
    {
        $c = $method->credentials ?? [];
        $email = trim((string) ($c['client_email'] ?? ''));
        $pass = trim((string) ($c['password'] ?? ''));
        if ($email === '' || $pass === '') {
            return null;
        }

        return self::fraudCheckWithPanelCredentials($phone, $email, $pass, 'pathao_panel_token_' . $method->id)['data'] ?? null;
    }

    /**
     * Reusable Pathao Merchant Panel fraud check helper (used by both PathaoDriver and FraudCheckerService).
     * Strictly read-only phone-number check (`/api/v1/user/success`). NEVER touches bookings or seller history.
     *
     * @return array{ok: bool, outcome: string, data: ?array, http_status: int, error_code: ?string}
     */
    public static function fraudCheckWithPanelCredentials(string $phone, string $email, string $password, string $tokenCacheKey): array
    {
        try {
            $token = Cache::get($tokenCacheKey);
            if (! $token) {
                $login = Http::timeout(12)->connectTimeout(5)->post('https://merchant.pathao.com/api/v1/login', [
                    'username' => $email,
                    'password' => $password,
                ]);
                if (in_array($login->status(), [401, 403], true)) {
                    return ['ok' => false, 'outcome' => 'error', 'data' => null, 'http_status' => $login->status(), 'error_code' => 'AUTH_FAILED'];
                }
                if ($login->status() === 429) {
                    return ['ok' => false, 'outcome' => 'error', 'data' => null, 'http_status' => 429, 'error_code' => 'QUOTA_EXHAUSTED'];
                }
                $token = $login->json('access_token');
                if (! $login->successful() || ! $token) {
                    return ['ok' => false, 'outcome' => 'error', 'data' => null, 'http_status' => $login->status(), 'error_code' => 'UNAVAILABLE'];
                }
                $ttl = max(300, (int) ($login->json('expires_in') ?? 3000) - 300);
                Cache::put($tokenCacheKey, $token, now()->addSeconds($ttl));
            }

            $res = Http::timeout(12)->connectTimeout(5)->withToken((string) $token)
                ->post('https://merchant.pathao.com/api/v1/user/success', ['phone' => self::phone11($phone)]);

            if (in_array($res->status(), [401, 403], true)) {
                Cache::forget($tokenCacheKey);

                return ['ok' => false, 'outcome' => 'error', 'data' => null, 'http_status' => $res->status(), 'error_code' => 'AUTH_FAILED'];
            }
            if ($res->status() === 429) {
                return ['ok' => false, 'outcome' => 'error', 'data' => null, 'http_status' => 429, 'error_code' => 'QUOTA_EXHAUSTED'];
            }
            if (! $res->successful()) {
                return ['ok' => false, 'outcome' => 'error', 'data' => null, 'http_status' => $res->status(), 'error_code' => 'UNAVAILABLE'];
            }

            $data = (array) ($res->json('data') ?? []);
            $customer = (array) ($data['customer'] ?? []);
            $rating = strtolower(trim((string) ($data['customer_rating'] ?? '')));
            $total = (int) ($customer['total_delivery'] ?? 0);
            $delivered = (int) ($customer['successful_delivery'] ?? 0);

            if ($total > 0) {
                return [
                    'ok' => true,
                    'outcome' => 'ok_with_data',
                    'http_status' => $res->status(),
                    'error_code' => null,
                    'data' => [
                        'rate' => round($delivered / $total * 100, 1),
                        'delivered' => $delivered,
                        'returned' => max(0, $total - $delivered),
                        'label' => $rating !== '' ? ucwords(str_replace('_', ' ', $rating)) : null,
                    ],
                ];
            }

            if ($rating === '' || $rating === 'new_customer') {
                return ['ok' => true, 'outcome' => 'ok_no_records', 'data' => null, 'http_status' => $res->status(), 'error_code' => null];
            }

            $rate = match (true) {
                str_contains($rating, 'excellent') => 95.0,
                str_contains($rating, 'good') => 80.0,
                str_contains($rating, 'moderate') => 60.0,
                str_contains($rating, 'risky') => 30.0,
                default => null,
            };

            if ($rate === null) {
                return ['ok' => true, 'outcome' => 'ok_no_records', 'data' => null, 'http_status' => $res->status(), 'error_code' => null];
            }

            return [
                'ok' => true,
                'outcome' => 'ok_with_data',
                'http_status' => $res->status(),
                'error_code' => null,
                'data' => [
                    'rate' => $rate,
                    'delivered' => null,
                    'returned' => null,
                    'label' => ucwords(str_replace('_', ' ', $rating)),
                ],
            ];
        } catch (\Throwable) {
            return ['ok' => false, 'outcome' => 'error', 'data' => null, 'http_status' => 0, 'error_code' => 'TIMEOUT'];
        }
    }

    public function testConnection(CourierMethod $method): array
    {
        if ($this->isV2($method)) {
            try {
                $res = $this->request($method, 'GET', '/stores');
                $body = $res->json() ?? [];
                if ($res->successful() && is_array($body)) {
                    $rows = $body['data']['data'] ?? $body['data'] ?? [];
                    $count = is_array($rows) ? count($rows) : 0;

                    return ['ok' => true, 'message' => __('Connected via Pathao API V2.0 (:count pickup stores found)', ['count' => $count])];
                }

                return ['ok' => false, 'message' => $this->formatApiError($body, $res->status(), 'Pathao API V2.0 rejected the token')];
            } catch (\Throwable $e) {
                return ['ok' => false, 'message' => __('Could not reach Pathao V2 API: :detail', ['detail' => $e->getMessage()])];
            }
        }

        if ($this->token($method)) {
            return ['ok' => true, 'message' => __('Connected - Pathao accepted the login')];
        }
        $detail = $this->lastTokenError ? ' Pathao said: ' . $this->lastTokenError : '';

        return ['ok' => false, 'message' => __('Pathao login failed - check API Token (V2.0) or legacy credentials') . $detail];
    }

    /** GET /v2/stores (or V1 /stores). */
    public function syncStores(CourierMethod $method): array
    {
        try {
            $res = $this->request($method, 'GET', '/stores');
            $rows = $res->json('data.data') ?? $res->json('data') ?? [];

            return collect(is_array($rows) ? $rows : [])->map(fn ($s) => [
                'store_id' => (string) ($s['store_id'] ?? $s['id'] ?? ''),
                'name' => (string) ($s['store_name'] ?? $s['name'] ?? ''),
            ])->filter(fn ($s) => $s['store_id'] !== '')->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** GET /v2/skus — SKU list for Pathao V2. */
    public function getSkus(CourierMethod $method): array
    {
        if (! $this->isV2($method)) {
            return [];
        }
        try {
            $res = $this->request($method, 'GET', '/skus');
            $rows = $res->json('data.data') ?? $res->json('data') ?? [];

            return is_array($rows) ? $rows : [];
        } catch (\Throwable) {
            return [];
        }
    }

    public function getPayments(CourierMethod $method): array
    {
        return [];
    }

    public function getPaymentConsignments(CourierMethod $method, string $paymentId): array
    {
        return [];
    }

    public function parcelCollection(Order $order, CourierMethod $method): ?array
    {
        return null;
    }

    /** POST /v2/stores (or V1 /stores) — create a pickup store. */
    public function createStore(CourierMethod $method, array $data): array
    {
        try {
            $res = $this->request($method, 'POST', '/stores', [
                'name' => $data['name'] ?? null,
                'contact_name' => $data['contact_name'] ?? null,
                'contact_number' => self::phone11($data['contact_number'] ?? ''),
                'secondary_contact' => self::phone11($data['secondary_contact'] ?? ($data['contact_number'] ?? '')),
                'address' => $data['address'] ?? null,
                'city_id' => isset($data['city_id']) ? (int) $data['city_id'] : null,
                'zone_id' => isset($data['zone_id']) ? (int) $data['zone_id'] : null,
                'area_id' => isset($data['area_id']) ? (int) $data['area_id'] : null,
            ]);
            $body = $res->json() ?? [];
            if ($res->successful()) {
                return ['ok' => true, 'store' => $body['data'] ?? $body, 'raw' => $body];
            }

            return ['ok' => false, 'error' => $this->formatApiError($body, $res->status(), 'Store creation failed'), 'raw' => $body];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => __('Could not reach :courier: :detail', ['courier' => 'Pathao', 'detail' => $e->getMessage()])];
        }
    }

    /**
     * POST /v2/orders/bulk (asynchronous 202 returning `bulk_uuid` + `bulk_uuid_lookup_delay_seconds`).
     */
    public function createBulkBookings(array $orders, CourierMethod $method, array $opts = []): array
    {
        $c = $method->credentials ?? [];
        $storeId = (int) ($opts['store_id'] ?? ($c['store_id'] ?? 0));
        $payloads = collect($orders)->map(function (Order $o) use ($method, $storeId, $opts) {
            $sid = (int) ($o->pickupStore?->store_id ?? $storeId);

            return $this->buildOrderPayload($o, $method, $sid, $opts);
        })->all();

        try {
            $res = $this->request($method, 'POST', '/orders/bulk', ['orders' => $payloads]);
            $body = $res->json() ?? [];
            $ok = $res->successful();
            $bulkUuid = $body['data']['bulk_uuid'] ?? $body['bulk_uuid'] ?? null;

            return collect($orders)->map(fn (Order $o) => [
                'invoice' => $o->invoice,
                'ok' => $ok,
                'tracking_id' => null,
                'consignment_id' => null,
                'bulk_uuid' => $bulkUuid,
                'error' => $ok ? null : $this->formatApiError($body, $res->status(), 'Pathao did not accept the bulk request'),
            ])->values()->all();
        } catch (\Throwable $e) {
            return collect($orders)->map(fn (Order $o) => [
                'invoice' => $o->invoice, 'ok' => false, 'tracking_id' => null, 'consignment_id' => null,
                'error' => __('Could not reach :courier: :detail', ['courier' => 'Pathao', 'detail' => $e->getMessage()]),
            ])->values()->all();
        }
    }

    /** GET /v2/orders/bulk/{bulk_uuid}/status — check async bulk creation progress. */
    public function getBulkOrderStatus(string $bulkUuid, CourierMethod $method): ?array
    {
        if (! $this->isV2($method) || trim($bulkUuid) === '') {
            return null;
        }
        try {
            $res = $this->request($method, 'GET', '/orders/bulk/' . rawurlencode($bulkUuid) . '/status');
            $data = $res->json('data');

            return $res->successful() && is_array($data) ? $data : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** POST /v2/reverse-pickup — schedule a reverse pickup in Pathao V2. */
    public function createReversePickup(Order $order, CourierMethod $method, array $opts = []): array
    {
        if (! $this->isV2($method)) {
            return ['ok' => false, 'error' => 'Reverse pickup requires Pathao API V2.0'];
        }
        $c = $method->credentials ?? [];
        $storeId = (int) ($opts['store_id'] ?? ($order->pickupStore?->store_id ?? ($c['store_id'] ?? 0)));
        if ($storeId <= 0) {
            return ['ok' => false, 'error' => __('Pathao needs a pickup store - sync stores in Settings first')];
        }
        try {
            $payload = $this->buildOrderPayload($order, $method, $storeId, $opts);
            unset($payload['delivery_type']);
            $res = $this->request($method, 'POST', '/reverse-pickup', $payload);
            $body = $res->json() ?? [];
            $data = $body['data'] ?? [];
            if ($res->successful() && ! empty($data['consignment_id'])) {
                return ['ok' => true, 'consignment_id' => (string) $data['consignment_id'], 'raw' => $body];
            }

            return ['ok' => false, 'error' => $this->formatApiError($body, $res->status(), 'Reverse pickup failed'), 'raw' => $body];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => __('Could not reach :courier: :detail', ['courier' => 'Pathao', 'detail' => $e->getMessage()])];
        }
    }

    /** GET /v2/city-list — cached 24h per host. */
    public function getCities(CourierMethod $method): array
    {
        $cacheKey = 'pathao_cities_' . md5($this->base($method) . $this->apiPrefix($method));

        return Cache::remember($cacheKey, now()->addHours(24), fn () => $this->lookup($method, '/city-list', fn ($r) => [
            'city_id' => $r['city_id'] ?? null,
            'city_name' => (string) ($r['city_name'] ?? ''),
        ]));
    }

    /** GET /v2/cities/{city_id}/zone-list — cached 12h per city. */
    public function getZones(CourierMethod $method, int $cityId): array
    {
        $cacheKey = 'pathao_zones_' . md5($this->base($method) . $this->apiPrefix($method)) . '_' . $cityId;

        return Cache::remember($cacheKey, now()->addHours(12), fn () => $this->lookup($method, '/cities/' . $cityId . '/zone-list', fn ($r) => [
            'zone_id' => $r['zone_id'] ?? null,
            'zone_name' => (string) ($r['zone_name'] ?? ''),
        ]));
    }

    /** GET /v2/zones/{zone_id}/area-list — cached 12h per zone. */
    public function getAreas(CourierMethod $method, int $zoneId): array
    {
        $cacheKey = 'pathao_areas_' . md5($this->base($method) . $this->apiPrefix($method)) . '_' . $zoneId;

        return Cache::remember($cacheKey, now()->addHours(12), fn () => $this->lookup($method, '/zones/' . $zoneId . '/area-list', fn ($r) => [
            'area_id' => $r['area_id'] ?? null,
            'area_name' => (string) ($r['area_name'] ?? ''),
            'home_delivery_available' => $r['home_delivery_available'] ?? null,
            'pickup_available' => $r['pickup_available'] ?? null,
        ]));
    }

    private function lookup(CourierMethod $method, string $path, callable $map): array
    {
        try {
            $res = $this->request($method, 'GET', $path);
            $rows = $res->json('data.data') ?? $res->json('data') ?? [];

            return collect(is_array($rows) ? $rows : [])->map($map)->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** POST /v2/merchant/price-plan — calculate delivery price before booking. */
    public function pricePlan(CourierMethod $method, array $params): ?array
    {
        try {
            $res = $this->request($method, 'POST', '/merchant/price-plan', [
                'store_id' => isset($params['store_id']) ? (int) $params['store_id'] : null,
                'item_type' => (int) ($params['item_type'] ?? 2),
                'delivery_type' => (int) ($params['delivery_type'] ?? 48),
                'item_weight' => max(0.5, min(10.0, (float) ($params['item_weight'] ?? 0.5))),
                'recipient_city' => isset($params['recipient_city']) ? (int) $params['recipient_city'] : null,
                'recipient_zone' => isset($params['recipient_zone']) ? (int) $params['recipient_zone'] : null,
            ]);
            $data = $res->json('data');

            return $res->successful() && is_array($data) ? $data : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function formatApiError(array $body, int $status, string $fallback): string
    {
        $message = trim((string) ($body['message'] ?? ''));
        if ($message === '') {
            $message = "{$fallback} (HTTP {$status})";
        }
        if (! empty($body['errors']) && is_array($body['errors'])) {
            $details = [];
            foreach ($body['errors'] as $field => $messages) {
                $details[] = $field . ': ' . implode(', ', (array) $messages);
            }
            if ($details !== []) {
                $message .= ' - ' . implode('; ', $details);
            }
        }

        return $message;
    }
}
