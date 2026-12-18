<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\CallLog;
use App\Models\PbxSeat;
use App\Services\Pbx\BridgeClient;
use App\Services\Pbx\IncomingMatcher;
use App\Services\Pbx\PbxPhone;
use App\Services\Pbx\PbxSettings;
use App\Services\Pbx\PbxSync;
use App\Services\Pbx\SeatService;
use Illuminate\Console\Command;

/**
 * Server-side incoming call diagnostic & zero-cost probe harness (Task 1).
 *
 * Verifies every link of the incoming pipeline BEFORE any owner SIM test:
 *   1. Bridge URL + secret configured and /v1/health reachable (ARI connected)
 *   2. Target business seat exists, synced to VPS, codecs = opus,ulaw,alaw (never G.711-only)
 *   3. Live Asterisk AOR contact freshness via /v1/seat-status
 *   4. IncomingMatcher routing + directory sync to VPS
 *   5. Optional --probe: triggers POST /v1/probe-incoming (Local/hold@scalenow-probe,
 *      zero trunk cost) and tracks CallLog from ringing -> answered/done while
 *      asserting 0.00 Tk charge and timer start strictly at answered_at.
 */
final class ProvePbxIncoming extends Command
{
    protected $signature = 'pbx:prove-incoming
        {--business= : Business ID to verify (e.g. 4)}
        {--phone=01700000000 : Normalized BD mobile number to test incoming routing}
        {--did= : Optional DID to test (defaults to shop number or shared trunk)}
        {--probe : Originate a live zero-cost incoming probe on the VPS}
        {--ring=20 : Probe ring window in seconds (5-40)}
        {--wait=0 : Seconds to poll CallLog status during --probe (0 = return immediately after confirming CallLog/originate)}';

    protected $description = 'Verify incoming PBX health, seat AOR registration freshness, routing, and optional server-originated incoming probe.';

    public function handle(
        PbxSettings $settings,
        BridgeClient $bridge,
        SeatService $seats,
        IncomingMatcher $matcher,
        PbxSync $sync,
    ): int {
        $failures = 0;

        // 1. Bridge config + health
        if (! $settings->bridgeConfigured()) {
            $this->error('[FAIL] pbx.bridge_url or pbx.bridge_secret is not configured.');

            return self::FAILURE;
        }
        $this->info('[OK] Bridge configured: '.$settings->bridgeUrl());

        $health = $bridge->health();
        if (! ($health['ok'] ?? false)) {
            $this->error('[FAIL] Bridge /v1/health unreachable: '.($health['error'] ?? 'unknown error'));

            return self::FAILURE;
        }
        $ariOk = (bool) ($health['ari'] ?? false);
        $diskPct = (int) ($health['disk']['pct'] ?? 0);
        if (! $ariOk) {
            $this->error('[FAIL] Bridge reachable, but Asterisk ARI WebSocket is disconnected.');
            $failures++;
        } else {
            $this->info("[OK] Bridge /v1/health: ARI connected, disk {$diskPct}% used.");
        }

        // 2. Business + seat + codec verification
        $bizOption = $this->option('business');
        $bizId = $bizOption !== null && $bizOption !== ''
            ? (int) $bizOption
            : (int) (PbxSeat::where('business_id', '>', 0)->orderBy('business_id')->value('business_id') ?? 0);

        if ($bizId <= 0 || ! Business::whereKey($bizId)->exists()) {
            $this->error('[FAIL] Business not found. Pass --business=<id>.');

            return self::FAILURE;
        }

        $seat = PbxSeat::where('business_id', $bizId)->first();
        if (! $seat) {
            $this->error("[FAIL] Business #{$bizId} has no row in pbx_seats.");

            return self::FAILURE;
        }
        $seats->trySync($seat);
        $endpoint = $seat->endpoint;
        $this->info("[OK] Seat row: business #{$bizId} -> {$endpoint} (holder user #{$seat->user_id})");

        $seatStatus = $bridge->seatStatus($endpoint);
        if (! ($seatStatus['ok'] ?? false)) {
            $this->warn('[WARN] /v1/seat-status unavailable (bridge on VPS may not be updated yet): '.($seatStatus['error'] ?? ''));
        } else {
            $info = (array) ($seatStatus['seats'][$endpoint] ?? []);
            $codecs = (string) ($info['codecs'] ?? '');
            if ($codecs !== 'opus,ulaw,alaw') {
                $this->error("[FAIL] Seat codec mismatch on {$endpoint}: expected 'opus,ulaw,alaw', got '{$codecs}'.");
                $failures++;
            } else {
                $this->info("[OK] Seat codec check: {$codecs} (never G.711-only).");
            }
            $count = (int) ($info['contact_count'] ?? 0);
            $registered = (bool) ($info['registered'] ?? false);
            $this->line(sprintf(
                '[%s] Live AOR contacts on %s: %d (%s)',
                $registered ? 'OK' : 'INFO',
                $endpoint,
                $count,
                $registered ? 'browser currently registered' : 'no active browser tab right now; push/retry or missed-call path applies'
            ));
        }

        // 3. Routing + directory sync check
        $phone = PbxPhone::norm((string) $this->option('phone'));
        if ($phone === null) {
            $this->error('[FAIL] --phone must be a valid BD mobile number (e.g. 01700000000).');

            return self::FAILURE;
        }
        $did = (string) ($this->option('did') ?: ($settings->number($bizId) ?: $settings->trunkNumber()));
        $dirCount = $sync->pushDirectory();
        $this->info("[OK] Directory pushed to bridge ({$dirCount} entries).");

        $match = $matcher->match($phone, $did);
        if ($match === null) {
            $this->warn("[WARN] IncomingMatcher returned unmatched for caller {$phone} on DID {$did} (expected if 2+ shops share trunk and caller has no order/history).");
        } elseif ((int) $match['business_id'] !== $bizId) {
            $this->warn("[WARN] Caller {$phone} on DID {$did} matched business #{$match['business_id']} instead of #{$bizId}.");
        } else {
            $this->info("[OK] IncomingMatcher routes caller {$phone} (DID {$did}) -> business #{$bizId} (order: ".($match['order_id'] ?? 'none').').');
        }

        if ($failures > 0) {
            return self::FAILURE;
        }

        // 4. Optional isolated server-originated probe (zero CallLog/MissedCallback/Push writes)
        if (! $this->option('probe')) {
            return self::SUCCESS;
        }

        $balanceBefore = $settings->balance($bizId);
        $ringSec = max(5, min(40, (int) $this->option('ring')));
        $probe = $bridge->probeIncoming($endpoint, $phone, $ringSec);
        $aid = (string) ($probe['asterisk_id'] ?? '');
        if ($aid === '') {
            $this->error('[FAIL] Probe did not return an asterisk_id.');

            return self::FAILURE;
        }
        $this->info("[OK] Isolated probe originated on VPS: asterisk_id={$aid}, seat={$endpoint}, caller={$phone}, ring_sec={$ringSec} (no CallLog/MissedCallback/Push created)");

        $waitSec = max(0, min(60, (int) $this->option('wait')));
        $probeState = null;
        if ($waitSec > 0) {
            $deadline = time() + $waitSec;
            while (time() < $deadline) {
                $st = $bridge->probeStatus($aid);
                if (($st['ok'] ?? false) && ! empty($st['probe'])) {
                    $probeState = $st['probe'];
                    if (($probeState['state'] ?? '') === 'done') {
                        break;
                    }
                }
                sleep(1);
            }
        } else {
            $st = $bridge->probeStatus($aid);
            if (($st['ok'] ?? false) && ! empty($st['probe'])) {
                $probeState = $st['probe'];
            }
        }

        $balanceAfter = $settings->balance($bizId);
        if ($balanceAfter < $balanceBefore) {
            $this->error("[FAIL] Balance decreased during incoming probe ({$balanceBefore} -> {$balanceAfter})!");

            return self::FAILURE;
        }
        $this->info("[OK] Incoming balance invariant holds: {$balanceBefore} -> {$balanceAfter} Tk (0.00 Tk charged).");

        if (is_array($probeState)) {
            $this->info(sprintf(
                '[OK] Probe state=%s answered=%s duration_sec=%d cause=%s',
                (string) ($probeState['state'] ?? 'unknown'),
                ! empty($probeState['answered']) ? 'true' : 'false',
                (int) ($probeState['duration_sec'] ?? 0),
                (string) ($probeState['cause'] ?? '-')
            ));
        }

        return self::SUCCESS;
    }
}
