<?php

namespace App\Http\Controllers;

use App\Models\CourierMethod;
use App\Models\Order;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WebhookController extends Controller
{
    /**
     * Steadfast webhook receiver — the URL saved on each connection
     * (/api/webhooks/steadfast/dm/{id}). Steadfast POSTs JSON when a parcel
     * moves or a payout happens; we answer 2xx within their 5-second window.
     * Auth: the connection's webhook token rides as
     * Authorization: Bearer <token> and signs the raw body into X-Signature
     * (HMAC-SHA256, hex). The receiver fails closed: with no token saved on
     * the connection every event is rejected, so an order can never be
     * flipped by an unauthenticated caller who guesses a method id and an
     * invoice number. Retries of the same event carry the same
     * Idempotency-Key and are answered without re-processing.
     */
    public function steadfast(Request $request, CourierMethod $method, BookingService $booking)
    {
        $token = (string) (($method->credentials ?? [])['webhook_token'] ?? '');
        if ($token === '') {
            return response()->json(['status' => 'unauthorized'], 401);
        }
        $bearer = (string) $request->bearerToken();
        $expected = hash_hmac('sha256', $request->getContent(), $token);
        $given = (string) $request->header('X-Signature', '');
        if (! hash_equals($token, $bearer) || ! hash_equals($expected, $given)) {
            return response()->json(['status' => 'unauthorized'], 401);
        }

        // Claim-first idempotency (Hunt Z1-9): the delivery is
        // claimed in a unique-keyed table BEFORE anything is
        // applied, with an atomic insert-or-ignore - two simultaneous
        // deliveries of the same event cannot both hold the claim,
        // so the loser is answered here without re-applying the
        // status or re-sending any SMS. (The old check-then-put
        // cache test could be passed by both.) The claim key is the
        // courier's Idempotency-Key when one rides along, and the
        // exact payload otherwise - a byte-identical re-delivery IS
        // the same event.
        $idem = (string) $request->header('Idempotency-Key', '');
        $claimKey = 'steadfast:'.$method->id.':'.($idem !== '' ? 'key:'.md5($idem) : 'body:'.md5($request->getContent()));
        $claimed = DB::table('courier_webhook_claims')->insertOrIgnore([
            'claim_key' => $claimKey, 'source' => 'steadfast', 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($claimed === 0) {
            return response()->json(['status' => 'success']);
        }

        $payload = $request->json()->all();
        if (($payload['notification_type'] ?? null) === 'delivery_status' && ! empty($payload['status'])) {
            $order = Order::where('business_id', $method->business_id)
                ->where(function ($q) use ($payload) {
                    if (! empty($payload['consignment_id'])) {
                        $q->where('consignment_id', (string) $payload['consignment_id']);
                    }
                    if (! empty($payload['invoice'])) {
                        $q->orWhere('invoice_no', (string) $payload['invoice']);
                    }
                })
                ->first();
            if ($order) {
                // Lifecycle changes need an actor; the shop's owner stands in for the system.
                $actor = User::shopOwner((int) $method->business_id);
                $booking->applyCourierStatus($order, (string) $payload['status'], $actor);
            }
        }
        // Other event types (tracking_update, payment_request, return_request, …)
        // are accepted and kept for later wiring; the pull flows cover the money today.

        return response()->json(['status' => 'success']);
    }

    /**
     * Pathao webhook receiver — the URL saved on each connection
     * (/api/webhooks/pathao/dm/{id}). Pathao sends its events with the
     * connection's webhook secret as the X-PATHAO-Signature header (the secret
     * itself, not a signature). The integration test event is answered 202
     * with that same secret echoed in the
     * X-Pathao-Merchant-Webhook-Integration-Secret header — but ONLY inside
     * the one-time window after the seller saves/rotates the secret in
     * Settings (CourierMethod::webhookIntegrationPending), and the first
     * echo closes the window. At any other time the event is answered 202
     * with no secret header: the secret is never disclosed to an
     * unauthenticated caller who merely knows a method id.
     */
    public function pathao(Request $request, CourierMethod $method, BookingService $booking)
    {
        $secret = (string) (($method->credentials ?? [])['webhook_secret'] ?? '');
        $payload = $request->json()->all();
        $event = (string) ($payload['event'] ?? '');

        if ($event === 'webhook_integration') {
            $response = response()->json(['status' => 'success'], 202);
            if ($secret !== '' && $method->webhookIntegrationPending()) {
                $method->clearWebhookIntegrationPending();
                $response->header('X-Pathao-Merchant-Webhook-Integration-Secret', $secret);
            }

            return $response;
        }
        // Fail closed: with no secret saved, real events are rejected
        // outright — an unauthenticated caller who guesses a method id and
        // an invoice number must never be able to flip an order.
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('X-PATHAO-Signature', ''))) {
            return response()->json(['status' => 'unauthorized'], 401);
        }

        // Claim-first idempotency (Hunt Z1-9): Pathao sends no
        // idempotency key, so the claim is the exact payload - a
        // byte-identical re-delivery is the same event and is
        // answered without being applied twice.
        $claimKey = 'pathao:'.$method->id.':body:'.md5($request->getContent());
        $claimed = DB::table('courier_webhook_claims')->insertOrIgnore([
            'claim_key' => $claimKey, 'source' => 'pathao', 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($claimed === 0) {
            return response()->json(['status' => 'success'], 202);
        }

        $consignmentId = (string) ($payload['consignment_id'] ?? $payload['data']['consignment_id'] ?? '');
        $invoice = (string) ($payload['merchant_order_id'] ?? $payload['data']['merchant_order_id'] ?? '');
        if ($consignmentId !== '' || $invoice !== '') {
            $order = Order::where('business_id', $method->business_id)
                ->where(function ($q) use ($consignmentId, $invoice) {
                    if ($consignmentId !== '') {
                        $q->where('consignment_id', $consignmentId);
                    }
                    if ($invoice !== '') {
                        $q->orWhere('invoice_no', $invoice);
                    }
                })
                ->first();
            if ($order) {
                $status = (string) ($payload['order_status_slug'] ?? $payload['order_status'] ?? $payload['data']['order_status_slug'] ?? '');
                if ($status === '') {
                    $status = match ($event) {
                        'delivered' => 'delivered',
                        'partial_delivery' => 'partial_delivered',
                        'returned_to_merchant' => 'returned_to_merchant',
                        default => '',
                    };
                }
                if ($status !== '') {
                    $actor = User::shopOwner((int) $method->business_id);
                    $booking->applyCourierStatus($order, $status, $actor);
                }
            }
        }

        return response()->json(['status' => 'success'], 202);
    }

    /**
     * Carrybee: POST /api/webhooks/carrybee/dm/{method}
     * The seller registers this URL + a secret in the panel's Webhook
     * Integration form. The integration event {"event":"webhook.integration"}
     * is answered 202 with the X-CB-Webhook-Integration-Header echoing the
     * secret — but only inside the one-time window after the seller
     * saves/rotates the secret in Settings (same rule as Pathao, see
     * CourierMethod::webhookIntegrationPending); the first echo closes the
     * window and later integration events are answered with no secret
     * header. Real events carry that same header for verification.
     * Event names: order.delivered / order.partial-delivery / order.returned /
     * order.returned-to-merchant / order.paid carry the money-relevant
     * transitions; every other event is recorded as the courier status only.
     */
    public function carrybee(Request $request, CourierMethod $method)
    {
        abort_unless($method->courier_type === 'CARRYBEE' && $method->is_active, 404);
        $secret = (string) (($method->credentials ?? [])['webhook_secret'] ?? '');
        $event = (string) $request->input('event', '');

        if ($event === 'webhook.integration') {
            $response = response()->json(['received' => true], 202);
            if ($secret !== '' && $method->webhookIntegrationPending()) {
                $method->clearWebhookIntegrationPending();
                $response->header('X-CB-Webhook-Integration-Header', $secret);
            }

            return $response;
        }
        // Fail closed when no secret is saved (see pathao()).
        if ($secret === '' || ! hash_equals($secret, (string) $request->header('X-CB-Webhook-Integration-Header', ''))) {
            return response()->json(['error' => 'bad signature'], 401);
        }

        $consignment = (string) $request->input('consignment_id', '');
        $invoice = (string) $request->input('merchant_order_id', '');
        $order = Order::where('business_id', $method->business_id)
            ->where(fn ($q) => $q->where('consignment_id', $consignment)->orWhere('invoice_no', $invoice))
            ->first();
        if ($order) {
            $status = match ($event) {
                'order.delivered' => 'delivered',
                'order.partial-delivery' => 'partial_delivered',
                'order.returned', 'order.returned-to-merchant', 'order.paid-return' => 'returned',
                default => $event,
            };
            $actor = User::shopOwner((int) $method->business_id);
            app(BookingService::class)->applyCourierStatus($order, $status, $actor);
        }

        return response()->json(['received' => true], 202);
    }

    /**
     * Paperfly: POST /api/webhooks/paperfly/dm/{method}
     * Two modes. When the seller has saved a Secret Key (registered with
     * this URL in the panel's Developer Guide → Webhooks form), events
     * must carry an X-Webhook-Signature header (HMAC-SHA256 of the raw
     * body with that secret) and the payload drives the transitions:
     * order.delivered and order.returned are money-relevant, everything
     * else (incl. payment.received / payment.failed) is recorded.
     * When NO secret is saved, the seller was never asked to create one
     * (owner order 2026-12-10: connecting a courier must not require
     * webhook homework) - the payload is then treated as a doorbell
     * only and the status truth is pulled from Paperfly's own API
     * before anything is believed (see the branch below).
     */
    public function paperfly(Request $request, CourierMethod $method)
    {
        abort_unless($method->courier_type === 'PAPERFLY' && $method->is_active, 404);
        $secret = (string) (($method->credentials ?? [])['webhook_secret'] ?? '');
        if ($secret === '') {
            // No secret saved: the payload is only a doorbell, never
            // evidence. Anyone can ring it, so we believe nothing it
            // says - we ring Paperfly ourselves: forceCheck pulls the
            // parcel's live status from Paperfly's API with the shop's
            // own saved panel credentials and applies only what the API
            // confirms. A forged doorbell ring can therefore never move
            // an order; at worst it makes us check early.
            $tracking = (string) $request->input('tracking_id', '');
            $reference = (string) $request->input('merchant_reference', '');
            // Paperfly knows the order by its shop-prefixed reference
            // (SN{business}-OB2253); the invoice fallback wants the bare
            // invoice number.
            $prefix = 'SN' . (int) $method->business_id . '-';
            if (str_starts_with($reference, $prefix)) {
                $reference = substr($reference, strlen($prefix));
            }
            $order = Order::where('business_id', $method->business_id)
                ->where(fn ($q) => $q->where('tracking_id', $tracking)->orWhere('consignment_id', $tracking)->orWhere('invoice_no', $reference))
                ->first();
            if (! $order || ! $order->tracking_id) {
                return response()->json(['received' => true], 202);
            }
            $actor = User::shopOwner((int) $method->business_id);
            if ($actor) {
                app(BookingService::class)->forceCheck($order, $actor);
            }

            return response()->json(['received' => true], 200);
        }
        // A secret IS saved: fail closed on a bad signature (see pathao()).
        $expected = hash_hmac('sha256', $request->getContent(), $secret);
        if (! hash_equals($expected, (string) $request->header('X-Webhook-Signature', ''))) {
            return response()->json(['error' => 'bad signature'], 401);
        }

        $tracking = (string) $request->input('tracking_id', '');
        $reference = (string) $request->input('merchant_reference', '');
        $prefix = 'SN' . (int) $method->business_id . '-';
        if (str_starts_with($reference, $prefix)) {
            $reference = substr($reference, strlen($prefix));
        }
        $order = Order::where('business_id', $method->business_id)
            ->where(fn ($q) => $q->where('tracking_id', $tracking)->orWhere('consignment_id', $tracking)->orWhere('invoice_no', $reference))
            ->first();
        if ($order) {
            $event = (string) $request->input('event', '');
            $status = match ($event) {
                'order.delivered' => 'delivered',
                'order.returned' => 'returned',
                default => (string) ($request->input('status') ?: $event),
            };
            $actor = User::shopOwner((int) $method->business_id);
            app(BookingService::class)->applyCourierStatus($order, $status, $actor);
        }

        return response()->json(['received' => true], 200);
    }

    /**
     * RedX: POST /api/webhooks/redx/dm/{method}?token=<secret>
     * RedX has no webhook signature — its docs say credentials ride in the
     * callback URL's query string, so the seller registers this URL with a
     * ?token= they choose and keeps the same token in Settings. Payload:
     * {tracking_number, timestamp, status, message_en, message_bn,
     *  invoice_number, delivery_type}. Mapped statuses: delivered / returned
     * drive transitions; agent-returning, paid etc. are recorded only.
     */
    public function redx(Request $request, CourierMethod $method)
    {
        abort_unless($method->courier_type === 'REDX' && $method->is_active, 404);
        $token = (string) (($method->credentials ?? [])['webhook_token'] ?? '');
        // Fail closed when no token is saved (see pathao()).
        if ($token === '' || ! hash_equals($token, (string) $request->query('token', ''))) {
            return response()->json(['error' => 'bad token'], 401);
        }

        $tracking = (string) $request->input('tracking_number', '');
        $invoice = (string) $request->input('invoice_number', '');
        $order = Order::where('business_id', $method->business_id)
            ->where(fn ($q) => $q->where('tracking_id', $tracking)->orWhere('consignment_id', $tracking)->orWhere('invoice_no', $invoice))
            ->first();
        if ($order) {
            $status = (string) $request->input('status', '');
            // A partial delivery must never read as a full delivery.
            if (str_contains((string) $request->input('delivery_type', ''), 'partial')) {
                $status = 'partial_' . $status;
            }
            $actor = User::shopOwner((int) $method->business_id);
            app(BookingService::class)->applyCourierStatus($order, $status, $actor);
        }

        return response()->json(['received' => true], 200);
    }

    /**
     * eCourier: POST /api/webhooks/ecourier/dm/{method}
     * eCourier parcels were previously pull-only (the driver's /track
     * endpoint); this receiver gives the connection a push endpoint with
     * the same shape as Paperfly: the seller saves a webhook secret
     * in Settings and events must carry X-Webhook-Signature =
     * HMAC-SHA256(raw body, secret). The receiver fails closed: with no
     * secret saved, every event is rejected (the rule every courier
     * receiver here follows).
     *
     * Payload fields are read defensively from the names eCourier uses
     * across its API (the booking call sends product_id = our invoice,
     * /track keys the parcel as ecr): tracking / tracking_id / ecr for
     * the parcel, product_id / merchant_order_id / invoice for our
     * order, status for the status text. The status text goes through
     * BookingService::applyCourierStatus unchanged — it is the same
     * vocabulary the driver's /track returns (Delivered / Returned /
     * Partial ...), and that engine's transitions are state-guarded, so
     * a repeat delivery of the same event is a no-op.
     */
    public function ecourier(Request $request, CourierMethod $method)
    {
        abort_unless($method->courier_type === 'ECOURIER' && $method->is_active, 404);
        $secret = (string) (($method->credentials ?? [])['webhook_secret'] ?? '');
        // Fail closed when no secret is saved (see pathao()).
        if ($secret === '') {
            return response()->json(['error' => 'bad signature'], 401);
        }
        $expected = hash_hmac('sha256', $request->getContent(), $secret);
        if (! hash_equals($expected, (string) $request->header('X-Webhook-Signature', ''))) {
            return response()->json(['error' => 'bad signature'], 401);
        }

        $tracking = (string) ($request->input('tracking') ?? $request->input('tracking_id') ?? $request->input('ecr') ?? '');
        $invoice = (string) ($request->input('product_id') ?? $request->input('merchant_order_id') ?? $request->input('invoice') ?? '');
        $order = null;
        if ($tracking !== '' || $invoice !== '') {
            $order = Order::where('business_id', $method->business_id)
                ->where(function ($q) use ($tracking, $invoice) {
                    if ($tracking !== '') {
                        $q->where('tracking_id', $tracking)->orWhere('consignment_id', $tracking);
                    }
                    if ($invoice !== '') {
                        $q->orWhere('invoice_no', $invoice);
                    }
                })
                ->first();
        }
        if ($order) {
            $status = (string) ($request->input('status') ?? '');
            if ($status !== '') {
                $actor = User::shopOwner((int) $method->business_id);
                app(BookingService::class)->applyCourierStatus($order, $status, $actor);
            }
        }

        return response()->json(['received' => true], 200);
    }
}
