<?php

namespace App\Services\Pbx;

use App\Models\CallLog;
use App\Models\PbxSeat;
use App\Services\SettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The dependable direction between the app and the VPS bridge.
 *
 * The bridge pushes events to the app when it can, but the shared
 * host's firewall intermittently cuts connections FROM the VPS, so
 * nothing the product depends on may require that direction to be
 * alive mid-call (2026-12-02: calls died one second in because the
 * bridge's authorisation question never got an answer). What must
 * flow bridge -> app therefore also flows the other way round:
 *
 *  - pullEvents(): the app fetches the bridge's outbox on the
 *    per-minute maintain run and feeds every event through the
 *    same claim-first handler the live push uses;
 *  - pushDirectory(): the app keeps the bridge's incoming-call
 *    directory fresh, so an incoming call can be matched and rung
 *    on the VPS alone.
 */
class PbxSync
{
    public function __construct(
        private readonly PbxSettings $s,
        private readonly BridgeClient $bridge,
        private readonly CallService $calls,
        private readonly SettingsService $settings,
    ) {
    }

    /** Pull and process every bridge event not yet seen. Returns how many were processed. */
    public function pullEvents(): int
    {
        if (! $this->s->bridgeConfigured()) {
            return 0;
        }

        $cursor = (int) $this->settings->get('pbx.events_cursor', 0);
        $res = $this->bridge->events($cursor);
        $done = 0;

        foreach ((array) ($res['events'] ?? []) as $ev) {
            $id = (int) ($ev['id'] ?? 0);
            $payload = (array) ($ev['payload'] ?? []);
            if ($id <= $cursor || $payload === []) {
                continue;
            }
            try {
                $this->calls->handleEvent($payload);
            } catch (\Throwable $e) {
                // One bad event must not starve the rest of the box;
                // the cursor still advances past it, and the refusal
                // stays visible in the log with its payload type.
                Log::warning('PBX pulled event refused: '.$e->getMessage(), [
                    'event_id' => $id,
                    'type' => (string) ($payload['type'] ?? ''),
                    'asterisk_id' => (string) ($payload['asterisk_id'] ?? ''),
                ]);
            }
            $cursor = $id;
            $done++;
        }

        if ($done > 0) {
            $this->settings->set('pbx.events_cursor', $cursor);
        }

        return $done;
    }

    /**
     * Rebuild the bridge's incoming directory with the same winner
     * rules IncomingMatcher applies live: the shop that most
     * recently called the number wins; otherwise the shop holding
     * the number's most recent open order. Returns the entry count.
     */
    public function pushDirectory(): int
    {
        if (! $this->s->bridgeConfigured()) {
            return 0;
        }

        $winner = []; // phone => business_id

        $orders = DB::table('orders')->where('business_id', '>', 0)
            ->whereNotIn('status', IncomingMatcher::CLOSED_STATUSES)
            ->orderBy('created_at')->orderBy('id')
            ->get(['customer_phone', 'business_id']);
        foreach ($orders as $o) {
            $p = PbxPhone::norm($o->customer_phone);
            if ($p !== null) {
                $winner[$p] = (int) $o->business_id; // ascending: the newest order wins
            }
        }

        $calls = CallLog::where('direction', 'out')->where('business_id', '>', 0)
            ->orderBy('created_at')->orderBy('id')
            ->get(['phone', 'business_id']);
        foreach ($calls as $c) {
            $p = PbxPhone::norm($c->phone);
            if ($p !== null) {
                $winner[$p] = (int) $c->business_id; // a recent call outranks any order
            }
        }

        // Every shop with a real seat row + PBX number, whatever its
        // package: incoming routing is never package-gated.
        // business_id <= 0 is platform-admin junk (seat-0): never
        // a shop, never counted against the sole-seat '*' fallback.
        $seatShops = PbxSeat::query()->where('business_id', '>', 0)->pluck('business_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0 && $this->s->number($id) !== '')
            ->unique()
            ->values();

        $entries = [];
        foreach ($winner as $phone => $biz) {
            if ($biz <= 0 || ! $seatShops->contains($biz)) {
                continue; // no seat to ring / no PBX configured
            }
            $entries[$phone] = ['business_id' => $biz, 'seat_endpoint' => PbxSeat::endpointFor($biz)];
        }

        foreach ($seatShops as $biz) {
            $own = $this->s->dedicatedNumber((int) $biz);
            if ($own !== '') $entries['did:'.$own] = ['business_id' => (int) $biz, 'seat_endpoint' => PbxSeat::endpointFor((int) $biz)];
        }
        // Sole seat shop: unknown callers ring it (same rule as
        // IncomingMatcher::soleSeatShop). '*' is the bridge's
        // fallback key; with 2+ shops it is never sent.
        if ($seatShops->count() === 1) {
            $biz = $seatShops->first();
            $entries['*'] = ['business_id' => $biz, 'seat_endpoint' => PbxSeat::endpointFor($biz)];
        }

        return $this->bridge->pushDirectory($entries) ? count($entries) : 0;
    }
}
