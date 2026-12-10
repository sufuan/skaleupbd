<?php

namespace App\Services\Couriers;

use App\Models\CourierMethod;
use App\Models\Order;
use Illuminate\Support\Facades\Http;

/**
 * Paperfly — real API, base https://api.paperfly.com.bd.
 *
 * CONTRACT REBUILT 2026-12-10. The previous build targeted an old
 * Developer Guide generation (POST /order_information/new_order_v2.php,
 * key in the body, receiver* fields, a currentStatus tracking field)
 * and Paperfly has retired that surface: the create call answers an
 * Apache 404 on live (Sitara Fashion booking failure, 2026-12-10).
 * The merchant Developer Guide itself is login-walled, so the current
 * contract below is triangulated from the live 404 plus two
 * independent, live-verified Paperfly clients (a .NET SDK and a Dart
 * client, both documenting the same wire shape):
 *  - EVERY call: Basic Auth with the merchant PANEL login + the
 *    `paperflykey` value as a HEADER (Paperfly rejects tracking with
 *    "400 Please provide all information in the header" without it).
 *    The seller's paperflykey is stored in our `api_key` credential.
 *  - create/exchange: POST /merchant/api/service/new_order_v2.php
 *    with merchantOrderReference / storeName / productBrief /
 *    packagePrice (string) / max_weight (string, kg) / customerName /
 *    customerAddress / customerPhone (exactly 11 digits). Exchange
 *    adds orderType "Exchange" + exchange* fields. Creation returns a
 *    tracking number + barcode; tracking and cancellation key off
 *    OUR merchant reference, not the tracking number.
 *  - tracking: POST /API-Order-Tracking {ReferenceNumber} answers a
 *    MILESTONE MATRIX (Pick / inTransit / Delivered / Returned / ...
 *    value+time columns; null and "" both mean "not happened") —
 *    there is no single currentStatus field.
 *  - cancel: Paperfly publishes no working live cancel path (the
 *    documented /api/v1/cancel-order 404s server-side); the legacy
 *    form call below stays as a best-effort and only an explicit
 *    success message counts.
 * No payments/balance endpoints (Class B — money comes from the
 * tracking matrix's received-amount column + invoice upload).
 * No sandbox: every call is live.
 */
class PaperflyDriver implements CourierDriver
{
    private string $base = 'https://api.paperfly.com.bd';

    private function key(CourierMethod $method): string
    {
        return (string) (($method->credentials ?? [])['api_key'] ?? '');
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
    private function orderPayload(Order $order, CourierMethod $method): array
    {
        $cod = (int) round($order->codAmount());
        $qty = $order->relationLoaded('items') ? (int) $order->items->sum('qty') : 1;

        return [
            'merchantOrderReference' => $order->invoice, // must be unique per order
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

    /** Liberal success parse: the tracking number has worn several key names across API generations. */
    private function createdTracking(array $body): ?string
    {
        if (($body['success'] ?? true) === false) {
            return null;
        }
        $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
        foreach (['trackingNumber', 'TrackingNumber', 'trackingId', 'tracking_id', 'trackingNo'] as $k) {
            if (! empty($data[$k])) {
                return (string) $data[$k];
            }
        }

        return null;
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

            return ['ok' => false, 'error' => (string) ($body['message'] ?? 'Paperfly rejected the booking (HTTP ' . $res->status() . ')'), 'raw' => $body];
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

            return ['ok' => false, 'error' => (string) ($body['message'] ?? 'Exchange booking failed (HTTP ' . $res->status() . ')'), 'raw' => $body];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => __('Could not reach :courier: :detail', ['courier' => 'Paperfly', 'detail' => $e->getMessage()])];
        }
    }

    /**
     * Tracking answers a milestone matrix, not a status string. The
     * matrix may sit at the top level, under `data`, or as the first
     * row of a `trackingStatus` list — accept all three.
     */
    private function track(Order $order, CourierMethod $method): ?array
    {
        try {
            $res = $this->http($method)->post($this->base . '/API-Order-Tracking', ['ReferenceNumber' => $order->invoice]);
            $body = $res->json() ?? [];
            if (($body['success'] ?? true) === false) {
                return null;
            }
            $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
            if (isset($data['trackingStatus']) && is_array($data['trackingStatus'])) {
                $data = $data['trackingStatus'][0] ?? [];
            }

            return is_array($data) && $data !== [] ? $data : null;
        } catch (\Throwable) {
            return null;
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
        $matrix = $this->track($order, $method);
        $status = $matrix ? $this->deriveStatus($matrix) : null;
        if ($status) {
            return ['ok' => true, 'courier_status' => $status, 'raw' => $matrix];
        }

        return ['ok' => false, 'error' => __('Status check failed')];
    }

    public function cancelBooking(Order $order, CourierMethod $method): array
    {
        try {
            // Paperfly publishes no verified live cancel path (its
            // documented endpoint 404s server-side). This legacy form
            // call stays best-effort — only the message tells the truth.
            $res = $this->http($method)->asForm()->post($this->base . '/order_information/cancel_order.php', [
                'paperflykey' => $this->key($method),
                'tracking_id' => $order->tracking_id ?: $order->consignment_id,
            ]);
            $message = (string) (($res->json() ?? [])['message'] ?? '');

            return ['ok' => str_contains(strtolower($message), 'cancelled successfully')];
        } catch (\Throwable) {
            return ['ok' => false];
        }
    }

    public function fraudCheck(string $phone, CourierMethod $method): ?array
    {
        return null; // No fraud/success-rate API.
    }

    public function testConnection(CourierMethod $method): array
    {
        $c = $method->credentials ?? [];
        if (empty($c['username']) || empty($c['password'])) {
            return ['ok' => false, 'message' => __('Add your Paperfly panel Username + Password - the connection test signs in with them')];
        }
        if (empty($c['api_key'])) {
            return ['ok' => false, 'message' => __('Add the paperflykey from Paperfly\'s Developer & Plugins page in the API Key field - Paperfly asks for it on every call')];
        }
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
        $matrix = $this->track($order, $method);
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
