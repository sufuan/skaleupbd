<?php

namespace App\Services\Pbx;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** App -> VPS commands. The VPS only ever answers to the shared secret. */
class BridgeClient
{
    public function __construct(private readonly PbxSettings $s)
    {
    }

    private function http(int $timeout = 15): PendingRequest
    {
        if (! $this->s->bridgeConfigured()) {
            throw new BridgeError('The calling engine is not configured yet.');
        }

        return Http::withHeaders(['X-Pbx-Secret' => $this->s->bridgeSecret()])
            ->acceptJson()
            ->timeout($timeout)
            ->baseUrl($this->s->bridgeUrl());
    }

    private function ok(Response $r, string $what): array
    {
        if (! $r->successful()) {
            throw new BridgeError("Calling engine refused {$what} (HTTP {$r->status()}): ".mb_substr($r->body(), 0, 200));
        }

        return (array) $r->json();
    }

    /** Start an automatic call. Returns ['asterisk_id' => ...]. */
    public function autoCall(array $payload): array
    {
        try {
            return $this->ok($this->http(35)->post('/v1/auto-call', $payload), 'the auto call');
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new BridgeError('Calling engine unreachable: '.$e->getMessage());
        }
    }

    public function hangup(string $asteriskId): bool
    {
        try {
            $this->ok($this->http(10)->post('/v1/hangup', ['asterisk_id' => $asteriskId]), 'hangup');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Create/update/delete the shop's browser-phone endpoint on the VPS. */
    public function seat(string $action, string $endpoint, ?string $password): void
    {
        try {
            $this->ok($this->http(20)->post('/v1/seat', [
                'action' => $action,
                'endpoint' => $endpoint,
                'password' => $password,
            ]), 'the seat update');
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new BridgeError('Calling engine unreachable: '.$e->getMessage());
        }
    }

    /** Send the shop's announcement audio; the VPS converts it to the call-audio format. */
    public function uploadAnnouncement(int $biz, string $absolutePath, string $ext): void
    {
        try {
            $r = $this->http(40)
                ->withBody((string) file_get_contents($absolutePath), 'application/octet-stream')
                ->withHeaders(['X-Ext' => $ext])
                ->put('/v1/announcement/'.$biz);
            $this->ok($r, 'the announcement upload');
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new BridgeError('Calling engine unreachable: '.$e->getMessage());
        }
    }

    /** @return array{ok:bool, ari?:bool, disk?:array, error?:string} */
    public function health(): array
    {
        try {
            return ['ok' => true] + $this->ok($this->http(8)->get('/v1/health'), 'the health check');
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Live Asterisk PJSIP AOR contact & codec status for one seat (or all seats).
     *
     * @return array{ok:bool, ari?:bool, active_calls?:int, seats?:array<string, array{configured:bool, registered:bool, contact_count:int, contacts:array<int, string>, codecs:string}>, error?:string}
     */
    public function seatStatus(?string $endpoint = null): array
    {
        try {
            $query = $endpoint !== null && $endpoint !== '' ? ['endpoint' => $endpoint] : [];

            return ['ok' => true] + $this->ok($this->http(8)->get('/v1/seat-status', $query), 'the seat status check');
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Trigger an isolated server-originated incoming call probe on the VPS
     * (Local/hold@scalenow-probe, zero carrier trunk cost, zero seller CallLog /
     * MissedCallback / Web Push writes).
     *
     * @return array{ok:bool, asterisk_id?:string, seat_endpoint?:string, caller?:string, ring_sec?:int, isolated?:bool}
     */
    public function probeIncoming(string $seatEndpoint, string $caller, int $ringSec = 20): array
    {
        try {
            return ['ok' => true] + $this->ok($this->http(15)->post('/v1/probe-incoming', [
                'seat_endpoint' => $seatEndpoint,
                'caller' => $caller,
                'ring_sec' => max(5, min(40, $ringSec)),
            ]), 'the incoming call probe');
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new BridgeError('Calling engine unreachable: '.$e->getMessage());
        }
    }

    /** @return array{ok:bool, probe?:array, error?:string} */
    public function probeStatus(string $asteriskId): array
    {
        try {
            return ['ok' => true] + $this->ok($this->http(8)->get('/v1/probe-status', ['id' => $asteriskId]), 'the probe status check');
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Pull the events the bridge has stored in its outbox since the
     * given id. This is the dependable direction (app -> bridge):
     * events are also pushed live by the bridge when it can reach
     * the app, and the pull is the backstop that makes delivery
     * certain even while the host firewall is cutting the bridge's
     * own calls to the app. Processing is claim-first idempotent,
     * so an event seen twice costs nothing.
     *
     * @return array{events: array<int, array{id:int, payload:array}>, last_id: int}
     */
    public function events(int $since): array
    {
        try {
            return $this->ok($this->http(20)->get('/v1/events', ['since' => $since]), 'the event pull');
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new BridgeError('Calling engine unreachable: '.$e->getMessage());
        }
    }

    /**
     * Push the incoming-call directory: phone -> shop, so the bridge
     * can ring the right shop's browser phone even when it cannot
     * reach the app at the moment a call comes in.
     *
     * @param array<string, array{business_id:int, seat_endpoint:string}> $entries
     */
    public function pushDirectory(array $entries): bool
    {
        try {
            $this->ok($this->http(20)->post('/v1/directory', ['entries' => $entries]), 'the directory sync');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Streamed recording (Range supported). */
    public function recording(string $path, ?string $range): Response
    {
        $req = $this->http(60)->withOptions(['stream' => true]);
        if ($range) {
            $req = $req->withHeaders(['Range' => $range]);
        }

        return $req->get('/v1/recording', ['path' => $path]);
    }
}
