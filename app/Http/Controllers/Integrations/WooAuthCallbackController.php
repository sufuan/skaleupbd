<?php

// Goes in: app/Http/Controllers/Integrations/WooAuthCallbackController.php (new file).
// Receives the WooCommerce one-click connect callback: after the seller
// approves on their own store, WooCommerce POSTs the freshly generated
// consumer key/secret here (server to server, no user session).
//
// Trust model: the callback URL carries b (business id), s (store URL)
// and sig = HMAC-SHA256(b|s, app key), minted by
// WooConnectController::authStart for the signed-in seller. Without a
// valid signature nothing is stored. The payload's user_id must match
// b as well. Credentials then flow through the exact same
// saveAndQueue() pipeline as the manual key form.

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Services\Integrations\WooCommerceConnectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WooAuthCallbackController extends Controller
{
    public function __construct(
        private readonly WooCommerceConnectService $woo,
    ) {
    }

    /** POST /api/webhooks/woo-auth?b=..&s=..&sig=.. */
    public function receive(Request $request): JsonResponse
    {
        $biz  = (int) $request->query('b', 0);
        $site = (string) $request->query('s', '');
        $sig  = (string) $request->query('sig', '');

        $expect = hash_hmac('sha256', $biz.'|'.$site, (string) config('app.key'));
        if (! $biz || $site === '' || ! hash_equals($expect, $sig)) {
            Log::warning('integration.woo.auth_callback_rejected', ['business_id' => $biz]);

            return response()->json(['success' => false, 'message' => 'Invalid signature.'], 403);
        }

        $payload = $request->json()->all();
        if (! is_array($payload) || $payload === []) {
            $payload = $request->all();
        }

        if ((int) ($payload['user_id'] ?? 0) !== $biz) {
            Log::warning('integration.woo.auth_callback_rejected', ['business_id' => $biz, 'reason' => 'user_id mismatch']);

            return response()->json(['success' => false, 'message' => 'User mismatch.'], 403);
        }

        $ck = trim((string) ($payload['consumer_key'] ?? ''));
        $cs = trim((string) ($payload['consumer_secret'] ?? ''));
        if ($ck === '' || $cs === '') {
            return response()->json(['success' => false, 'message' => 'Missing credentials.'], 422);
        }

        try {
            $this->woo->saveAndQueue($biz, $site, $ck, $cs);
        } catch (\App\Services\Integrations\UnsafeUrlException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        Log::info('integration.woo.auth_callback', ['business_id' => $biz, 'site_url' => $site]);

        return response()->json(['success' => true]);
    }
}
