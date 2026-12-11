<?php

namespace App\Services\Couriers;

use App\Models\CourierMethod;
use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Paperfly — real API, base https://api.paperfly.com.bd.
 *
 * CONTRACT REBUILT 2026-12-10 from the merchant Developer Guide the
 * owner pasted from his Paperfly panel (the guide itself is
 * login-walled). The previous build targeted an old guide generation
 * (POST /order_information/new_order_v2.php, key in the body,
 * receiver* fields, a currentStatus tracking field) and Paperfly has
 * retired that surface: the create call answers an Apache 404 on live
 * (Sitara Fashion booking failure, 2026-12-10). The real contract:
 *  - EVERY call: Basic Auth with the merchant PANEL login + the
 *    `paperflykey` value as a HEADER. The guide prints one shared key
 *    (DEFAULT_KEY below — the same value public Paperfly clients ship
 *    as their default); a seller-saved `api_key` credential overrides
 *    it when present.
 *  - create/exchange: POST /merchant/api/service/new_order_v2.php
 *    with merchantOrderReference / storeName / productBrief /
 *    packagePrice (string) / max_weight (string, kg) / customerName /
 *    customerAddress / customerPhone (exactly 11 digits). Exchange
 *    adds orderType "Exchange" + exchangeDescription / exchangePrice /
 *    exchangeWeight. Success answers
 *    {success: {message, tracking_number, tracking_barcode},
 *    response_code: 200} — tracking and cancellation key off OUR
 *    merchant reference, not the tracking number.
 *  - tracking: POST /API-Order-Tracking {ReferenceNumber} answers
 *    {success: {trackingStatus: [ <milestone matrix> ]}} — one object
 *    of Pick / inTransit / Delivered / Returned / ... value+time
 *    columns (null and "" both mean "not happened") plus
 *    receivedAmount; there is no single currentStatus field.
 *  - cancel: POST /api/v1/cancel-order {order_id: <our reference>},
 *    success message "succesfully canceled" (sic).
 * No payments/balance endpoints (Class B — money comes from the
 * tracking matrix's receivedAmount column + invoice upload).
 * No sandbox: every call is live.
 */
class PaperflyDriver implements CourierDriver
{
    private string $base = 'https://api.paperfly.com.bd';

    /** The paperflykey Paperfly prints in its own Developer Guide. */
    private const DEFAULT_KEY = 'Paperfly_~La?Rj73FcLm';

    private function key(CourierMethod $method): string
    {
        $saved = trim((string) (($method->credentials ?? [])['api_key'] ?? ''));

        return $saved !== '' ? $saved : self::DEFAULT_KEY;
    }

    /** Every Paperfly call carries Basic Auth + the paperflykey header. */
    private function http(CourierMethod $method)
    {
        $c = $method->credentials ?? [];

        return Http::timeout(8)->connectTimeout(4)
            ->withBasicAuth((string) ($c['username'] ?? ''), (string) ($c['password'] ?? ''))
            ->withHeaders(['paperflykey' => $this->key($method)]);
    }

    /** Paperfly demands exactly 11 digits (01XXXXXXXXX). */
    private function phone(?string $raw): string
    {
        $digits = preg_replace('/\D/', '', (string) $raw);
        if (strlen($digits) === 13 && str_starts_with($digits, '880')) {
            $digits = '0' . substr($digits, 3);
        } elseif (strlen($digits) === 10 && str_starts_with($digits, '1')) {
            $digits = '0' . $digits;
        }

        return $digits;
    }

    /** "Name ×2, Other ×1" — the required productBrief, kept short. */
    private function brief(Order $order): string
    {
        $items = $order->relationLoaded('items') ? $order->items : collect();
        $text = $items->map(fn ($i) => trim((string) $i->name) . ' x' . (int) $i->qty)->filter()->implode(', ');

        return mb_strimwidth($text !== '' ? $text : 'Parcel', 0, 120, '...');
    }

    /** The create-order payload, shared by single booking + exchange. */
    /**
     * The reference Paperfly knows this order by. A bare invoice
     * number (OB2253) collides inside Paperfly's system: create
     * answers a wordless 422 while tracking under this merchant says
     * "No Order Found", and the identical payload books fine under a
     * fresh reference - all proven live 2026-12-10. The platform +
     * shop prefix makes every reference uncollidable.
     */
    public static function reference(Order $order): string
    {
        return 'SN' . (int) $order->business_id . '-' . $order->invoice;
    }

    private function orderPayload(Order $order, CourierMethod $method): array
    {
        $cod = (int) round($order->codAmount());
        $qty = $order->relationLoaded('items') ? (int) $order->items->sum('qty') : 1;

        return [
            'merchantOrderReference' => self::reference($order), // unique across Paperfly, see reference()
            'storeName' => $method->business?->name ?: 'Online Shop',
            'productBrief' => $this->brief($order),
            // The only money field on the wire: for a COD parcel this is
            // what Paperfly collects from the customer; for a prepaid
            // parcel it is the package value.
            'packagePrice' => (string) ($cod > 0 ? $cod : (int) round($order->grand_total)),
            // Declared estimate only (we hold no per-product weights);
            // Paperfly bills on its own measured weight.
            'max_weight' => (string) max(1, $qty),
            'customerName' => (string) $order->customer_name,
            'customerAddress' => \App\Services\OrderService::composeAddress($order->address ?? null, $order->area ?? null, $order->district ?? null),
            'customerPhone' => $this->phone($order->customer_phone),
        ];
    }

    /**
     * Create success per the guide:
     * {success: {message, tracking_number, tracking_barcode},
     * response_code: 200}. Older shapes (a data wrapper, camelCase
     * keys) are accepted too — the tracking number is the only proof
     * a booking exists.
     */
    private function createdTracking(array $body): ?string
    {
        if (($body['success'] ?? true) === false) {
            return null;
        }
        $bags = [];
        if (is_array($body['success'] ?? null)) {
            $bags[] = $body['success'];
        }
        if (is_array($body['data'] ?? null)) {
            $bags[] = $body['data'];
        }
        $bags[] = $body;
        foreach ($bags as $bag) {
            foreach (['tracking_number', 'trackingNumber', 'TrackingNumber', 'trackingId', 'tracking_id', 'trackingNo'] as $k) {
                if (! empty($bag[$k])) {
                    return (string) $bag[$k];
                }
            }
        }

        return null;
    }

    /**
     * The failure message Paperfly sent, wherever it nested it. A 422
     * on live (2026-12-10) carried NO json message at all - the raw
     * body text is the last resort, and it is also stored in the
     * booking log so the next refusal can be read word for word.
     */
    private function failureMessage(array $body, int $status, string $rawText = ''): string
    {
        $message = $body['message']
            ?? (is_array($body['success'] ?? null) ? ($body['success']['message'] ?? null) : null)
            ?? ($body['error'] ?? null);
        if (! $message && isset($body['errors']) && is_array($body['errors'])) {
            $message = collect($body['errors'])->flatten()->implode(' ');
        }
        if (! $message && trim($rawText) !== '') {
            $message = mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', $rawText)), 0, 200, '...');
        }
        if (! $message && $status === 422) {
            // Proven live 2026-12-10: the identical payload books
            // under a fresh reference while tracking finds nothing
            // under this merchant, so a wordless 422 means the
            // reference number is already taken inside Paperfly's
            // system and a second booking with it is refused.
            $message = 'Paperfly already has an order with this reference number, so it refused a second booking with the same number.';
        }

        return (string) ($message ?? 'Paperfly rejected the booking (HTTP ' . $status . ')');
    }

    /** What goes into the booking log: the decoded body, or the raw text when Paperfly sent none. */
    private function rawForLog(array $body, string $rawText): array
    {
        return $body !== [] ? $body : ['body' => trim($rawText)];
    }

    public function createBooking(Order $order, CourierMethod $method, array $opts = []): array
    {
        try {
            $res = $this->http($method)->post($this->base . '/merchant/api/service/new_order_v2.php', $this->orderPayload($order, $method));
            $body = $res->json() ?? [];
            $tracking = $this->createdTracking($body);
            if ($tracking) {
                return ['ok' => true, 'tracking_id' => $tracking, 'consignment_id' => $tracking, 'raw' => $body];
            }

            return ['ok' => false, 'error' => $this->failureMessage($body, $res->status(), $res->body()), 'raw' => $this->rawForLog($body, $res->body())];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => __('Could not reach :courier: :detail', ['courier' => 'Paperfly', 'detail' => $e->getMessage()])];
        }
    }

    /** Exchange order — same endpoint, flagged, with the returned products described. */
    public function createExchange(Order $order, CourierMethod $method, array $returnedItems = []): array
    {
        try {
            $payload = $this->orderPayload($order, $method);
            $payload['orderType'] = 'Exchange';
            $payload['exchangeDescription'] = collect($returnedItems)->map(fn ($i) => trim((string) ($i['productName'] ?? $i['product_name'] ?? '')) . ' x' . (string) ($i['productQty'] ?? $i['qty'] ?? '1'))->filter()->implode(', ');
            $payload['exchangePrice'] = (string) (int) collect($returnedItems)->sum(fn ($i) => (float) ($i['productPrice'] ?? $i['price'] ?? 0));
            $payload['exchangeWeight'] = (string) max(1, (int) collect($returnedItems)->sum(fn ($i) => (int) ($i['productQty'] ?? $i['qty'] ?? 1)));
            $res = $this->http($method)->post($this->base . '/merchant/api/service/new_order_v2.php', $payload);
            $body = $res->json() ?? [];
            $tracking = $this->createdTracking($body);
            if ($tracking) {
                return ['ok' => true, 'tracking_id' => $tracking, 'consignment_id' => $tracking, 'raw' => $body];
            }

            return ['ok' => false, 'error' => $this->failureMessage($body, $res->status(), $res->body()), 'raw' => $this->rawForLog($body, $res->body())];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => __('Could not reach :courier: :detail', ['courier' => 'Paperfly', 'detail' => $e->getMessage()])];
        }
    }

    /**
     * Tracking answers {success: {trackingStatus: [ <matrix> ]}}.
     * Older wrappings (a data key, the matrix at the top level) are
     * unwrapped too.
     */
    /**
     * The tracking milestone matrix for this order, plus Paperfly's
     * raw answer for the booking log. [matrix|null, raw]
     */
    private function track(Order $order, CourierMethod $method): array
    {
        try {
            $res = $this->http($method)->post($this->base . '/API-Order-Tracking', ['ReferenceNumber' => self::reference($order)]);
            $body = $res->json() ?? [];
            $raw = $this->rawForLog($body, $res->body());
            if (($body['success'] ?? true) === false) {
                return [null, $raw];
            }
            $data = is_array($body['data'] ?? null) ? $body['data']
                : (is_array($body['success'] ?? null) ? $body['success'] : $body);
            if (isset($data['trackingStatus']) && is_array($data['trackingStatus'])) {
                $data = $data['trackingStatus'][0] ?? [];
            }

            return [is_array($data) && $data !== [] ? $data : null, $raw];
        } catch (\Throwable) {
            return [null, []];
        }
    }

    /** Case-insensitive column read from the matrix (value or its time column non-empty = reached). */
    private function reached(array $matrix, array $lower, string ...$names): bool
    {
        foreach ($names as $name) {
            foreach ([$name, $name . 'Time', $name . 'time'] as $k) {
                $v = $lower[strtolower($k)] ?? null;
                if ($v !== null && $v !== '') {
                    return true;
                }
            }
        }

        return false;
    }

    /** Derive the one status string BookingService understands from the matrix. */
    private function deriveStatus(array $matrix): ?string
    {
        $lower = [];
        foreach ($matrix as $k => $v) {
            $lower[strtolower((string) $k)] = $v;
        }
        if ($this->reached($matrix, $lower, 'Delivered')) {
            return 'Delivered';
        }
        if ($this->reached($matrix, $lower, 'Returned')) {
            return 'Returned';
        }
        if ($this->reached($matrix, $lower, 'Partial')) {
            return 'Partial Delivery';
        }
        // Latest reached step, in journey order.
        foreach ([
            'Close' => 'Closed',
            'OnHoldSchedule' => 'On Hold',
            'PickedForDelivery' => 'Out For Delivery',
            'ReceivedAtPoint' => 'Received At Point',
            'inTransit' => 'In Transit',
            'Pick' => 'Picked',
        ] as $col => $label) {
            if ($this->reached($matrix, $lower, $col)) {
                return $label;
            }
        }

        return null;
    }

    public function getStatus(Order $order, CourierMethod $method): array
    {
        [$matrix, $raw] = $this->track($order, $method);
        if ($matrix) {
            // The parcel exists at Paperfly. No milestone reached yet
            // means booked and awaiting pickup - a real state, not a
            // failed check (live lesson 2026-12-10).
            return ['ok' => true, 'courier_status' => $this->deriveStatus($matrix) ?? 'Booked', 'raw' => $matrix];
        }

        return ['ok' => false, 'error' => __('Status check failed'), 'raw' => $raw];
    }

    public function cancelBooking(Order $order, CourierMethod $method): array
    {
        try {
            // Documented cancel: POST /api/v1/cancel-order with OUR
            // merchant reference as order_id; the success message
            // ("succesfully canceled", sic) is the only proof.
            $res = $this->http($method)->post($this->base . '/api/v1/cancel-order', [
                'order_id' => self::reference($order),
            ]);
            $body = $res->json() ?? [];
            $message = (string) ($body['message'] ?? (is_array($body['success'] ?? null) ? ($body['success']['message'] ?? '') : ''));

            return ['ok' => str_contains(strtolower($message), 'cancel')];
        } catch (\Throwable) {
            return ['ok' => false];
        }
    }

    /**
     * Customer success rate from Paperfly's own Smart Check — the
     * customer-history search Paperfly gives every merchant in the
     * Wings panel. Signs in with the shop's saved panel username +
     * password (the same login booking already uses), searches the
     * phone, and counts delivered vs returned/cancelled records.
     * Owner order 2026-12-11: direct from the courier with the
     * seller's own account, no third-party checker.
     */
    public function fraudCheck(string $phone, CourierMethod $method): ?array
    {
        $c = $method->credentials ?? [];
        if (empty($c['username']) || empty($c['password'])) {
            return null;
        }
        try {
            $panel = 'https://go-app.paperfly.com.bd/merchant/api/react';
            $cacheKey = 'paperfly-smartcheck-token:' . $method->id;
            $token = Cache::get($cacheKey);
            if (! $token) {
                $login = Http::timeout(10)->acceptJson()->post($panel . '/authentication/login_using_password.php', [
                    'username' => $c['username'],
                    'password' => $c['password'],
                ]);
                $token = $login->json('token');
                if (! $login->successful() || ! $token) {
                    return null;
                }
                Cache::put($cacheKey, $token, now()->addMinutes(55));
            }
            $res = Http::timeout(10)->acceptJson()->withToken($token)
                ->post($panel . '/smart-check/list.php', [
                    'search_text' => $phone,
                    'limit' => 50,
                    'page' => 1,
                ]);
            if ($res->status() === 401 || $res->status() === 403) {
                Cache::forget($cacheKey); // stale token; next check signs in fresh

                return null;
            }
            $body = $res->json() ?? [];
            if (! $res->successful() || ! array_key_exists('totalRecords', $body)) {
                return null;
            }
            $delivered = 0;
            $returned = 0;
            foreach ((array) ($body['records'] ?? []) as $record) {
                $status = strtolower((string) ($record['status'] ?? ''));
                if (str_contains($status, 'delivered') || str_contains($status, 'success')) {
                    $delivered++;
                } elseif (str_contains($status, 'return') || str_contains($status, 'cancel') || str_contains($status, 'fail')) {
                    $returned++;
                }
            }
            $finished = $delivered + $returned;
            if ($finished === 0) {
                return null; // no finished history = no signal, never a clean record
            }

            return [
                'rate' => round($delivered / $finished * 100, 1),
                'delivered' => $delivered,
                'returned' => $returned,
                'label' => 'Smart Check · ' . (int) $body['totalRecords'] . ' record(s)',
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    public function testConnection(CourierMethod $method): array
    {
        $c = $method->credentials ?? [];
        if (empty($c['username']) || empty($c['password'])) {
            return ['ok' => false, 'message' => __('Add your Paperfly panel Username + Password - the connection test signs in with them')];
        }
        // No API-key gate: Paperfly prints one shared paperflykey in
        // its Developer Guide and the driver sends it by default; a
        // saved API Key only overrides it.
        try {
            $res = $this->http($method)->post($this->base . '/API-Order-Tracking', ['ReferenceNumber' => 'SKALEUP-CONNECT-TEST']);
            if ($res->status() === 401 || $res->status() === 403) {
                return ['ok' => false, 'message' => __('Paperfly did not accept this panel username + password (HTTP :status)', ['status' => $res->status()])];
            }
            if ($res->status() === 400) {
                return ['ok' => false, 'message' => __('Paperfly refused the request header (HTTP 400) - check the API Key (paperflykey) value')];
            }

            // Any JSON answer (even "order not found") proves the login works.
            return $res->json() !== null
                ? ['ok' => true, 'message' => __('Connected - Paperfly accepted the panel login')]
                : ['ok' => false, 'message' => __('Paperfly answered unexpectedly (HTTP :status)', ['status' => $res->status()])];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => __('Could not reach :courier: :detail', ['courier' => 'Paperfly', 'detail' => $e->getMessage()])];
        }
    }

    public function syncStores(CourierMethod $method): array
    {
        return []; // No stores endpoint — the pickup store is a name set in Settings / on the order.
    }

    public function getPayments(CourierMethod $method): array
    {
        return []; // No payments API — Class B (invoice upload / one-line entries).
    }

    public function getPaymentConsignments(CourierMethod $method, string $paymentId): array
    {
        return [];
    }

    public function parcelCollection(Order $order, CourierMethod $method): ?array
    {
        [$matrix] = $this->track($order, $method);
        if (! $matrix) {
            return null;
        }
        $lower = [];
        foreach ($matrix as $k => $v) {
            $lower[strtolower((string) $k)] = $v;
        }
        $delivered = $this->deriveStatus($matrix) === 'Delivered';
        $received = $lower['receivedamount'] ?? $lower['received_amount'] ?? $lower['amountreceived'] ?? null;

        return [
            'collected' => $delivered && $received !== null && $received !== '' ? (float) $received : null,
            'cod_fee' => isset($lower['codcharge']) && $lower['codcharge'] !== '' ? (float) $lower['codcharge'] : null,
            'delivery_fee' => isset($lower['totalcharge']) && $lower['totalcharge'] !== '' ? (float) $lower['totalcharge'] : (isset($lower['deliverycharge']) && $lower['deliverycharge'] !== '' ? (float) $lower['deliverycharge'] : null),
            'payment_status' => $lower['paymenttype'] ?? null,
        ];
    }
}
