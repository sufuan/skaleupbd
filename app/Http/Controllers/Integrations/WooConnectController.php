<?php

// Goes in: app/Http/Controllers/Integrations/WooConnectController.php (new file).
// Backs the WooCommerce section of the Connect page.
// All calls to the seller's WooCommerce site are queued — never inline.
//
// Business is always from the authenticated seller session (IntegrationHost::currentBusinessId).
// Credentials are stored encrypted in integration_connections.credentials_enc and NEVER returned
// to the browser. The consumer key is not shown after save (not even last-4 — it is not a secret
// you need to reference later; the seller has it in WooCommerce admin).

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Models\IntegrationConnection;
use App\Services\Integrations\IntegrationHost;
use App\Services\Integrations\WooCommerceConnectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WooConnectController extends Controller
{
    public function __construct(
        private readonly IntegrationHost           $host,
        private readonly WooCommerceConnectService $woo,
    ) {
    }

    // ------------------------------------------------------------------ GET state

    /**
     * GET /storefront/integrations/woo
     * Returns the current WooCommerce connection state for the Connect page.
     */
    public function show(Request $request): JsonResponse
    {
        $biz  = $this->host->currentBusinessId($request);

        return $this->json($this->state($biz));
    }

    // ------------------------------------------------------------------ POST connect (save + queue test)

    /**
     * POST /storefront/integrations/woo
     * Body: { "site_url": "https://...", "consumer_key": "ck_...", "consumer_secret": "cs_..." }
     * Saves credentials (encrypted) and queues the connection test + webhook registration job.
     * Returns immediately with status = "pending".
     */
    public function store(Request $request): JsonResponse
    {
        $biz = $this->host->currentBusinessId($request);

        $data = $request->validate([
            'site_url'        => ['required', 'string', 'max:500'],
            'consumer_key'    => ['required', 'string', 'min:10', 'max:120'],
            'consumer_secret' => ['required', 'string', 'min:10', 'max:120'],
        ]);

        try {
            $conn = $this->woo->saveAndQueue(
                $biz,
                $data['site_url'],
                $data['consumer_key'],
                $data['consumer_secret'],
            );
        } catch (\App\Services\Integrations\UnsafeUrlException $e) {
            return $this->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        $this->host->audit($biz, $request->user()?->getKey(), 'integration.woo.connect_queued', [
            'connection_id' => $conn->id,
            'site_url'      => $data['site_url'],
        ]);

        return $this->json(['ok' => true, 'connection' => $this->state($biz)]);
    }

    // ------------------------------------------------------------------ POST auth-start (one-click connect)

    /**
     * POST /storefront/integrations/woo/auth-start
     * Body: { "site_url": "https://..." }
     * The seller types ONLY their store address. We send them to their
     * own WooCommerce site's approval screen (the wc-auth endpoint);
     * WooCommerce then posts the generated key pair to our signed
     * callback (WooAuthCallbackController) — no copy-pasting keys.
     * Returns { ok, redirect } and the browser navigates there.
     */
    public function authStart(Request $request): JsonResponse
    {
        $biz = $this->host->currentBusinessId($request);

        $data = $request->validate([
            'site_url' => ['required', 'string', 'max:500'],
        ]);

        try {
            \App\Services\Integrations\SafeHttp::validateShape($data['site_url']);
        } catch (\App\Services\Integrations\UnsafeUrlException $e) {
            return $this->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        $site = rtrim(trim($data['site_url']), '/');
        $sig  = hash_hmac('sha256', $biz.'|'.$site, (string) config('app.key'));

        $callback = url('/api/webhooks/woo-auth').'?'.http_build_query([
            'b'   => $biz,
            's'   => $site,
            'sig' => $sig,
        ]);
        $redirect = $site.'/wc-auth/v1/authorize?'.http_build_query([
            'app_name'     => 'Scalenow Bd',
            'scope'        => 'read_write',
            'user_id'      => (string) $biz,
            'return_url'   => url('/storefront/connect').'?woo=returned',
            'callback_url' => $callback,
        ]);

        $this->host->audit($biz, $request->user()?->getKey(), 'integration.woo.auth_started', [
            'site_url' => $site,
        ]);

        return $this->json(['ok' => true, 'redirect' => $redirect]);
    }

    // ------------------------------------------------------------------ POST import-history (connect wizard)

    /**
     * POST /storefront/integrations/woo/import-history
     * Body: { "days": 0|1|7|30 }
     * The connect wizard's answer: how many days of old orders to bring
     * into the dashboard. The import job is dispatched immediately (the
     * seller sees the orders within minutes). days = 0 means "only new
     * orders" and is remembered as 'skipped', so the wizard asks once.
     */
    public function importHistory(Request $request): JsonResponse
    {
        $biz = $this->host->currentBusinessId($request);

        $data = $request->validate([
            'days' => ['required', 'integer', 'in:0,1,7,30'],
        ]);

        $conn = $this->connection($biz);
        if (! $conn) {
            return $this->json(['ok' => false, 'message' => 'Connect your store first.'], 422);
        }

        $days = (int) $data['days'];

        // One-time guard (money audit 1): the history import may be
        // chosen exactly once, at connect time. Re-running it later
        // would pull orders that arrived AFTER the connection in as
        // free "historical" records (no points), so a second answer —
        // queued, running, done, skipped or failed — is refused. The
        // claim is a single conditional UPDATE so two simultaneous
        // answers cannot both win.
        $claimed = IntegrationConnection::where('id', $conn->id)
            ->whereNull('woo_history_status')
            ->update([
                'woo_history_days'   => $days,
                'woo_history_status' => $days === 0 ? 'skipped' : 'queued',
                'woo_history_count'  => 0,
                'woo_history_at'     => $days === 0 ? now() : null,
            ]);
        if ($claimed !== 1) {
            return $this->json([
                'ok'         => false,
                'message'    => 'The old-order import was already chosen for this store and cannot be run again.',
                'connection' => $this->state($biz),
            ], 422);
        }
        if ($days > 0) {
            \App\Jobs\Integrations\ImportWooHistoryJob::dispatch($conn->id, $days);
        }

        $this->host->audit($biz, $request->user()?->getKey(), 'integration.woo.history_import', [
            'connection_id' => $conn->id,
            'days'          => $days,
        ]);

        return $this->json(['ok' => true, 'connection' => $this->state($biz)]);
    }

    // ------------------------------------------------------------------ DELETE disconnect

    /**
     * DELETE /storefront/integrations/woo
     * Removes all WooCommerce webhooks from the seller's site and marks the connection disabled.
     */
    public function destroy(Request $request): JsonResponse
    {
        $biz  = $this->host->currentBusinessId($request);
        $conn = $this->connection($biz);

        if ($conn) {
            $this->woo->disconnect($conn);
            $this->host->audit($biz, $request->user()?->getKey(), 'integration.woo.disconnected', [
                'connection_id' => $conn->id,
            ]);
        }

        return $this->json(['ok' => true, 'connection' => $this->state($biz)]);
    }

    // ------------------------------------------------------------------ helper: event inbox (inbound events)

    /**
     * GET /storefront/integrations/woo/events
     * Returns the most recent 30 inbound events for the WooCommerce connection.
     */
    public function events(Request $request): JsonResponse
    {
        $biz  = $this->host->currentBusinessId($request);
        $conn = $this->connection($biz);

        if (! $conn) {
            return $this->json(['events' => [], 'has_points' => $this->host->hasPoints($biz)]);
        }

        $events = DB::table('integration_events')
            ->where('connection_id', $conn->id)
            ->where('direction', 'in')
            ->orderByDesc('id')
            ->limit(30)
            ->get(['id', 'topic', 'status', 'subject_id', 'attempts', 'error', 'created_at'])
            ->map(fn ($e) => [
                'id'        => $e->id,
                'topic'     => $e->topic,
                'status'    => $e->status,
                'orderId'   => $e->subject_id,
                'attempts'  => $e->attempts,
                'error'     => $e->error,
                'at'        => $e->created_at,
            ]);

        // has_points lets the events list stop telling the seller an event
        // is "Waiting for points top-up" after the top-up has landed.
        return $this->json(['events' => $events, 'has_points' => $this->host->hasPoints($biz)]);
    }

    // ------------------------------------------------------------------ state builder

    private function state(int $businessId): array
    {
        $conn = $this->connection($businessId);

        if (! $conn) {
            return ['configured' => false];
        }

        $paused = $conn->status !== 'disabled' && ! $this->host->hasPoints($businessId);

        // Count unprocessed inbound events.
        $pendingIn = DB::table('integration_events')
            ->where('connection_id', $conn->id)
            ->where('direction', 'in')
            ->whereIn('status', ['received', 'failed'])
            ->count();

        // The newest order this store actually sent us — by webhook or
        // by the connect-time history import. Both paths register the
        // order in external_orders, so the newest linked order's own
        // date is the truthful "last order received"; last_event_at on
        // its own only ever moves on webhook deliveries and kept saying
        // "None yet" after a history import had brought orders in.
        $lastOrderAt = DB::table('external_orders')
            ->join('orders', 'orders.id', '=', 'external_orders.order_id')
            ->where('external_orders.connection_id', $conn->id)
            ->max('orders.created_at');

        return [
            'configured'    => true,
            'status'        => $paused ? 'paused' : $conn->status,
            'site_url'      => $conn->site_url,
            'last_event_at' => $conn->last_event_at?->toIso8601String(),
            'last_order_at' => $lastOrderAt ? \Carbon\Carbon::parse($lastOrderAt, 'UTC')->toIso8601String() : null,
            'last_success_at'=> $conn->last_success_at?->toIso8601String(),
            'failure_count' => $conn->failure_count,
            'last_error'    => $conn->last_error,
            'pending_in'    => $pendingIn,
            'top_up_url'    => (string) config('integrations.top_up_url'),
            // Connect-wizard history import: status stays null until the
            // seller answers, which is the Connect page's cue to ask.
            'history_days'   => $conn->woo_history_days !== null ? (int) $conn->woo_history_days : null,
            'history_status' => $conn->woo_history_status,
            'history_count'  => (int) ($conn->woo_history_count ?? 0),
            'history_at'     => $conn->woo_history_at?->toIso8601String(),
        ];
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
