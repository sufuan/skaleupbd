<?php

namespace App\Services\Pbx;

use App\Jobs\SendWebPushJob;
use App\Models\CallBalanceHold;
use App\Models\CallLog;
use App\Models\Order;
use App\Models\PbxEvent;
use App\Models\PbxSeat;
use App\Models\PbxUnmatchedCall;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The life of a call, app side. The VPS bridge only reports what happened on the line;
 * everything that matters (who may call, who is charged, what an outcome means) is
 * decided here and written once.
 */
class CallService
{
    /** Recording files may only live under this root, in a folder named after the shop. */
    public const RECORDING_PATTERN = '#^/var/lib/asterisk/recordings/(\d+)/[0-9-]+/[A-Za-z0-9._-]+\.wav$#';

    public const EVENT_TYPES = ['ringing', 'answered', 'ended', 'dtmf', 'recording_ready', 'disk_usage', 'incoming'];

    public const LABELS = [
        'verified' => 'Talked',
        'no_answer' => 'No answer',
        'phone_off' => 'Phone off',
        'wrong_number' => 'Wrong number',
        'failed' => 'Failed',
    ];

    public function __construct(
        private readonly PbxSettings $s,
        private readonly CallBalance $balance,
        private readonly BridgeClient $bridge,
        private readonly SeatService $seats,
        private readonly IncomingMatcher $matcher,
        private readonly PbxTasks $tasks,
        private readonly PbxToken $tokens,
    ) {
    }

    // ------------------------------------------------------------ capacity

    public function channelsInUse(): int
    {
        return CallLog::active()->count();
    }

    // ------------------------------------------------- browser call (out)

    /**
     * Step 1 of a browser call: the app decides. Nothing is dialled until this passes,
     * the funds are held, and the browser holds a one-time token.
     *
     * @return array{call_log_id:int, token:string, dest:string, max_sec:int, caller_id:string}
     */
    public function startHuman(User $user, int $biz, ?string $phoneRaw, ?int $orderId, bool $adminBypass = false): array
    {
        if (! $this->s->bridgeConfigured()) {
            throw new PbxRefused('engine', 'The calling engine is not set up yet. Please contact support.', 503);
        }

        // Owner rule: platform admin can do everything, including
        // calling from any shop - no seat or balance gate.
        $seatUserId = $this->s->seatUserId($biz);
        if (! $adminBypass && ($seatUserId === null || $seatUserId !== (int) $user->id)) {
            throw new PbxRefused('not_seat', 'Only the calling staff member of this shop can place calls.', 403);
        }

        $phone = PbxPhone::norm($phoneRaw);
        if ($phone === null) {
            throw new PbxRefused('invalid_phone', 'Enter a valid mobile number, like 01712345678.');
        }

        if ($orderId) {
            $order = Order::where('id', $orderId)->where('business_id', $biz)->first();
            if (! $order) {
                throw new PbxRefused('not_found', 'That order was not found.', 404);
            }
        }

        // A browser session that died before it ever reached the PBX
        // leaves an open row with no Asterisk channel; left alone it
        // refuses the seat's next dial as "already on a call" until
        // the reaper's 180s pass (owner hit this repeatedly,
        // 2026-12-02). Close this seat's own stale ghosts first.
        CallLog::active()->where('business_id', $biz)->where('source', 'human')
            ->where('staff_id', $user->id)->whereNull('asterisk_id')
            ->where('started_at', '<', now()->subSeconds(60))->get()
            ->each(fn (CallLog $ghost) => $this->finalize($ghost, false, 0, 'failed'));

        if (CallLog::active()->where('business_id', $biz)->where('source', 'human')->where('staff_id', $user->id)->exists()) {
            throw new PbxRefused('busy', 'You are already on a call.');
        }

        if ($this->channelsInUse() >= $this->s->maxChannels()) {
            throw new PbxRefused('lines_busy', 'All lines are busy right now. Please try again in a minute.');
        }

        // Admin on a shop that already HAS a seat uses that seat as
        // it stands: ensure() would rotate it to him and break the
        // seller's browser phone. No seat yet = create one.
        if (! $adminBypass || ! PbxSeat::where('business_id', $biz)->exists()) {
            $this->seats->ensure($biz, (int) $user->id);
        }

        $allowed = $adminBypass ? 1800 : $this->balance->allowedSeconds($biz);
        if (! $adminBypass && $allowed < $this->s->minCallSec()) {
            throw new PbxRefused('balance', 'Your call balance is too low to place a call. Please top up and try again.');
        }

        $attempt = 1 + CallLog::finished()->where('business_id', $biz)->where('phone', $phone)
            ->where('source', 'human')->where('direction', 'out')->count();

        $log = CallLog::create([
            'business_id' => $biz,
            'order_id' => $orderId,
            'customer_id' => $this->customerId($biz, $phone),
            'phone' => $phone,
            'staff_id' => $user->id,
            'staff_name' => $user->name,
            'direction' => 'out',
            'source' => 'human',
            'outcome' => 'failed',          // placeholder; state != done keeps it out of every statistic
            'minutes' => 0,
            'state' => 'dialing',
            'attempt_no' => $attempt,
            'started_at' => now(),
            'token_hash' => null,
            'created_at' => now(),
        ]);

        try {
            if (! $adminBypass) {
                $this->balance->hold($biz, $log, $allowed);
            }
        } catch (\Throwable $e) {
            $log->delete();
            throw $e;
        }

        // The authorisation travels WITH the call as a signed token
        // (PbxToken): the bridge verifies the signature itself, so a
        // call no longer dies when the host firewall cuts the VPS's
        // live question to the app mid-call (2026-12-02). The hash is
        // still stored so the older /api/pbx/authorize check, if the
        // bridge ever falls back to it, keeps working unchanged.
        if ($this->s->bridgeSecret() !== '') {
            $token = $this->tokens->issue([
                'kind' => 'seat',
                'call_log_id' => (int) $log->id,
                'business_id' => $biz,
                'endpoint' => PbxSeat::endpointFor($biz),
                'dest' => $phone,
                'max_sec' => min($allowed, $this->s->maxCallSec()),
                'caller_id' => $this->s->trunkNumber(),
            ]);
        } else {
            $token = Str::random(40);
        }
        $log->forceFill(['token_hash' => hash('sha256', $token)])->save();

        return [
            'call_log_id' => (int) $log->id,
            'token' => $token,
            'dest' => $phone,
            'max_sec' => $allowed,
            'caller_id' => $this->s->trunkNumber(),
        ];
    }

    /**
     * Step 2: the VPS asks before it dials. A SIP login alone can never place a call,
     * because the call must match a row the app created, with its token, destination
     * and funds held. This is what stops toll fraud with stolen seat credentials.
     *
     * @return array{allow:bool, reason?:string, max_sec?:int, caller_id?:string, dest?:string, call_log_id?:int}
     */
    public function authorizeOutbound(array $in): array
    {
        $deny = static fn (string $reason): array => ['allow' => false, 'reason' => $reason];

        $endpoint = (string) ($in['endpoint'] ?? '');
        $aid = (string) ($in['asterisk_id'] ?? '');
        $biz = PbxSeat::businessFromEndpoint($endpoint);
        if ($biz === null || $aid === '') {
            return $deny('unknown_endpoint');
        }

        $seat = PbxSeat::where('business_id', $biz)->where('endpoint', $endpoint)->first();
        if (! $seat) {
            return $deny('unknown_endpoint');
        }

        $log = CallLog::where('id', (int) ($in['call_log_id'] ?? 0))->where('business_id', $biz)->first();
        if (! $log || $log->source !== 'human' || $log->direction !== 'out') {
            return $deny('no_call');
        }

        $hold = CallBalanceHold::where('call_log_id', $log->id)->first();

        // A human call row with NO hold can only be one the platform
        // admin placed (startHuman deletes a seller row whose hold
        // fails, and seller calls always hold first). It is still
        // bound to the app-created row, one-time token, destination
        // and 90s expiry below - only the money/seat-setting gates
        // are skipped, so this opens no toll-fraud path.
        $adminFree = $hold === null;

        // The bridge may retry the same question; the same answer comes back.
        if ($log->asterisk_id === $aid && in_array($log->state, CallLog::ACTIVE, true)) {
            return $this->allowPayload($log, $hold);
        }

        if ($log->state !== 'dialing' || ! $log->token_hash) {
            return $deny('bad_state');
        }
        if (! hash_equals((string) $log->token_hash, hash('sha256', (string) ($in['token'] ?? '')))) {
            return $deny('bad_token');
        }
        if ($log->started_at && $log->started_at->lt(now()->subSeconds(90))) {
            return $deny('expired');
        }
        if (PbxPhone::norm($in['dest'] ?? null) !== $log->phone) {
            return $deny('wrong_number');
        }
        if ($adminFree) {
            // The caller on the row is the admin himself, or the
            // shop's seat holder (admin working through view-as).
            $staffIsAdmin = $log->staff_id
                && (bool) User::whereKey($log->staff_id)->value('is_platform_admin');
            if (! $staffIsAdmin && (int) $log->staff_id !== (int) $seat->user_id) {
                return $deny('not_seat');
            }
        } else {
            if ((int) $log->staff_id !== (int) $seat->user_id || $this->s->seatUserId($biz) !== (int) $seat->user_id) {
                return $deny('not_seat');
            }
            if ($hold->state !== 'held') {
                return $deny('no_hold');
            }
        }

        // One-time: binding the line and burning the token in a single guarded update.
        $bound = CallLog::where('id', $log->id)->whereNull('asterisk_id')->update(['asterisk_id' => $aid, 'token_hash' => null]);
        if ($bound !== 1) {
            return $deny('replayed');
        }

        return $this->allowPayload($log->fresh(), $hold);
    }

    private function allowPayload(CallLog $log, ?CallBalanceHold $hold): array
    {
        return [
            'allow' => true,
            // No hold = admin call: same 1800s ceiling startHuman gave it.
            'max_sec' => min($hold ? (int) $hold->seconds : 1800, $this->s->maxCallSec()),
            'caller_id' => $this->s->trunkNumber(),
            'dest' => $log->phone,
            'call_log_id' => (int) $log->id,
        ];
    }

    // ----------------------------------------------------------- incoming

    /**
     * The VPS asks "who is this caller?". The answer decides which shop's browser rings.
     * Returns match=false for a caller no shop knows (logged on the platform as a new caller).
     */
    public function lookupIncoming(string $asteriskId, ?string $phoneRaw, ?string $did = null): array
    {
        $existing = CallLog::where('asterisk_id', $asteriskId)->where('direction', 'in')->first();
        if ($existing) {
            return $this->incomingPayload($existing);
        }

        $phone = PbxPhone::norm($phoneRaw);
        if ($phone === null) {
            PbxUnmatchedCall::firstOrCreate(['asterisk_id' => $asteriskId], ['phone' => mb_substr((string) $phoneRaw, 0, 30), 'created_at' => now()]);

            return ['match' => false, 'play' => 'scalenow/ac-unmatched'];
        }

        $m = $this->matcher->match($phone, $did);
        if ($m === null) {
            PbxUnmatchedCall::firstOrCreate(['asterisk_id' => $asteriskId], ['phone' => $phone, 'created_at' => now()]);
            Log::info('pbx.incoming.unmatched', [
                'asterisk_id' => $asteriskId,
                'did' => PbxSettings::normalizeDid($did),
            ]);

            return ['match' => false, 'play' => 'scalenow/ac-unmatched'];
        }

        $biz = $m['business_id'];
        $seat = PbxSeat::where('business_id', $biz)->first();
        // The seat row is the source of truth for who rings. The
        // pbx.{biz}.staff_id setting can point at someone else (or
        // nobody) while the browser is registered as the seat row's
        // user - e.g. platform admin (user 1, no business) holding
        // seat-4 - and gating on the setting made matched incoming
        // calls return seat_endpoint=null, so the bridge hung up
        // "no seat to ring" while the browser sat registered
        // (owner 2026-12-14). Seat user may live outside the shop.
        $holder = $seat ? User::find((int) $seat->user_id) : null;
        $ringable = $seat && $holder && $this->s->bridgeConfigured();

        $log = CallLog::create([
            'business_id' => $biz,
            'order_id' => $m['order_id'],
            'customer_id' => $this->customerId($biz, $phone),
            'phone' => $phone,
            'staff_id' => $holder?->id,
            'staff_name' => $holder?->name ?? '',
            'direction' => 'in',
            'source' => 'human',
            'outcome' => 'no_answer',
            'minutes' => 0,
            'state' => $ringable ? 'ringing' : 'done',
            'attempt_no' => 1,
            'asterisk_id' => $asteriskId,
            'started_at' => now(),
            'ended_at' => $ringable ? null : now(),
            'end_cause' => $ringable ? null : 'seat_missing',
            'created_at' => now(),
        ]);

        if (! $ringable) {
            $this->afterFinalize($log->fresh(), null);
        } elseif ($holder) {
            // Tab open but minimized / other app in front (owner
            // 2026-12-14): the SIP INVITE alone does not surface on
            // mobile, so push a ringing alert to the seat holder's
            // browsers. Sent synchronously (queue delay would outlast
            // the 30s ring) and never allowed to break the call.
            try {
                $order = $m['order_id'] ? Order::find($m['order_id']) : null;
                $who = trim(($order?->customer_name ? $order->customer_name.' · ' : '').$phone);
                // Seat holder + platform admins (admin works outside
                // view-as and got no alert at all - owner 2026-12-14).
                $recipients = User::where('is_platform_admin', true)->pluck('id')
                    ->push($holder->id)->unique();
                foreach ($recipients as $rid) {
                SendWebPushJob::dispatchSync((int) $rid, 'Incoming call', $who, '/call-center', [
                    'tag' => 'incoming-call-'.$log->id,
                    'requireInteraction' => true,
                    'renotify' => true,
                    'vibrate' => [300, 150, 300, 150, 300],
                    'focusOnly' => true,
                    'urgency' => 'high',
                    'ttl' => 45,
                ]);
                }
            } catch (\Throwable $e) {
                Log::warning('incoming push failed', ['call_log_id' => $log->id, 'error' => $e->getMessage()]);
            }
        }

        Log::info('pbx.incoming.matched', [
            'asterisk_id' => $asteriskId,
            'call_log_id' => $log->id,
            'business_id' => $biz,
            'order_id' => $m['order_id'],
            'seat_endpoint' => $ringable ? $seat->endpoint : null,
            'ring' => $ringable,
            'did' => PbxSettings::normalizeDid($did),
        ]);

        return $this->incomingPayload($log->fresh());
    }

    private function incomingPayload(CallLog $log): array
    {
        $ring = $log->state === 'ringing';

        return [
            'match' => true,
            'ring' => $ring,
            'call_log_id' => (int) $log->id,
            'business_id' => (int) $log->business_id,
            'seat_endpoint' => $ring ? PbxSeat::endpointFor((int) $log->business_id) : null,
            'ring_sec' => 30,
            'play' => $ring ? null : 'scalenow/ac-busy',
        ];
    }

    // ------------------------------------------------------------- events

    /**
     * Bridge events. Claim-first: the first delivery of (asterisk_id, type) does the work,
     * a re-delivery gets the same answer and changes nothing.
     *
     * @throws PbxRefused
     */
    public function handleEvent(array $e): array
    {
        $type = (string) ($e['type'] ?? '');
        if (! in_array($type, self::EVENT_TYPES, true)) {
            throw new PbxRefused('bad_event', 'Unknown event type.');
        }

        if ($type === 'disk_usage') {
            return $this->diskUsage($e);
        }

        $aid = (string) ($e['asterisk_id'] ?? '');
        if ($aid === '') {
            throw new PbxRefused('bad_event', 'asterisk_id is required.');
        }

        // An incoming call has no row until this event creates it:
        // the bridge matched the caller against the synced directory
        // on its own (or could not reach the app to ask), so the row
        // is created here, whenever the event arrives - live push or
        // the per-minute outbox pull. lookupIncoming is idempotent
        // by asterisk_id, and the claim keeps re-deliveries free.
        if ($type === 'incoming') {
            if (! PbxEvent::claim($aid, 'incoming', 0)) {
                return PbxEvent::recall($aid, 'incoming') ?? ['ok' => true, 'duplicate' => true];
            }
            $response = $this->lookupIncoming($aid, isset($e['phone']) ? (string) $e['phone'] : null, isset($e['did']) ? (string) $e['did'] : null);
            PbxEvent::remember($aid, 'incoming', $response);

            return $response;
        }

        // An unmatched incoming caller has no CallLog row (no shop
        // could be attributed); its ended event is still a real
        // missed call, recorded in pbx_unmatched_calls and shown
        // to the platform admin. Acknowledge it instead of 404ing,
        // so the outbox pull does not log a refusal every time.
        if ($type === 'ended' && ! CallLog::where('asterisk_id', $aid)->exists()
            && PbxUnmatchedCall::where('asterisk_id', $aid)->exists()) {
            if (! PbxEvent::claim($aid, 'ended', 0)) {
                return PbxEvent::recall($aid, 'ended') ?? ['ok' => true, 'duplicate' => true];
            }
            PbxEvent::remember($aid, 'ended', ['ok' => true, 'unmatched' => true]);

            return ['ok' => true, 'unmatched' => true];
        }

        $log = $this->resolve($aid, isset($e['call_log_id']) ? (int) $e['call_log_id'] : null);

        // Integration fix (assistant, 2026-12-01): validate the recording path
        // BEFORE the claim. Claiming first would consume the one delivery slot
        // even when the path is refused, so a corrected re-delivery could never
        // land. A refusal here leaves the event unclaimed and retryable.
        if ($type === 'recording_ready') {
            $path = (string) ($e['path'] ?? '');
            if (! preg_match(self::RECORDING_PATTERN, $path, $m) || (int) $m[1] !== (int) $log->business_id) {
                throw new PbxRefused('bad_recording', 'Recording path does not belong to this call.', 422);
            }
        }

        if (! PbxEvent::claim($aid, $type, $log->id)) {
            return PbxEvent::recall($aid, $type) ?? ['ok' => true, 'duplicate' => true];
        }

        $response = ['ok' => true];

        switch ($type) {
            case 'ringing':
                if ($log->state === 'dialing') {
                    $log->forceFill(['state' => 'ringing'])->save();
                }
                break;

            case 'answered':
                if ($log->state !== 'done') {
                    $log->forceFill(['state' => 'in_call', 'answered_at' => $log->answered_at ?? now()])->save();
                }
                break;

            case 'ended':
                $answered = (bool) ($e['answered'] ?? false);
                $sec = (int) ($e['duration_sec'] ?? 0);
                if ($answered && $sec <= 0 && $log->answered_at) {
                    $sec = max(0, (int) $log->answered_at->diffInSeconds(now()));
                }
                $cause = (string) ($e['cause'] ?? ($answered ? 'normal' : 'failed'));
                $this->finalize($log, $answered, $sec, $cause);
                break;

            case 'dtmf':
                $response = app(AutoCallService::class)->handleDtmf($log, (string) ($e['digit'] ?? ''));
                break;

            case 'recording_ready':
                $path = (string) ($e['path'] ?? '');
                if (! preg_match(self::RECORDING_PATTERN, $path, $m) || (int) $m[1] !== (int) $log->business_id) {
                    throw new PbxRefused('bad_recording', 'Recording path does not belong to this call.', 422);
                }
                $log->forceFill(['recording_path' => $path])->save();
                break;
        }

        PbxEvent::remember($aid, $type, $response);

        return $response;
    }

    /** The call this event is about. A call_log_id from one shop can never be bound to another shop's asterisk_id. */
    private function resolve(string $aid, ?int $callLogId): CallLog
    {
        $byAid = CallLog::where('asterisk_id', $aid)->first();

        if ($byAid) {
            if ($callLogId !== null && (int) $byAid->id !== $callLogId) {
                throw new PbxRefused('mismatch', 'Event does not match the call.', 409);
            }

            return $byAid;
        }

        if ($callLogId === null) {
            throw new PbxRefused('unknown_call', 'No call matches this event.', 404);
        }

        $log = CallLog::find($callLogId);
        if (! $log) {
            throw new PbxRefused('unknown_call', 'No call matches this event.', 404);
        }
        if ($log->asterisk_id !== null && $log->asterisk_id !== $aid) {
            throw new PbxRefused('mismatch', 'Event does not match the call.', 409);
        }
        if (! in_array($log->state, ['dialing', 'ringing'], true)) {
            throw new PbxRefused('mismatch', 'Call is not waiting for a line.', 409);
        }

        // Auto calls are bound by their first event (the bridge answers the command before events flow).
        $log->forceFill(['asterisk_id' => $aid])->save();

        return $log->fresh();
    }

    private function diskUsage(array $e): array
    {
        $key = 'disk-'.now()->format('Ymd');
        if (! PbxEvent::claim($key, 'disk_usage')) {
            return ['ok' => true, 'duplicate' => true];
        }
        $pct = (int) ($e['used_pct'] ?? 0);
        if ($pct >= $this->s->diskWarnPct()) {
            $free = (int) ($e['free_mb'] ?? 0);
            $this->tasks->raise('disk-'.now()->format('Ymd'), "Calling server disk is {$pct}% full", "Free space: {$free} MB. Recordings are stored on the VPS; delete old recordings or enlarge the disk.", null);
        }

        return ['ok' => true];
    }

    // ----------------------------------------------------------- finalise

    /** Map a hangup cause to one of the five outcomes the pages already understand. */
    public function outcomeFor(bool $answered, string $cause, string $source, ?string $digit, string $direction = 'out'): string
    {
        if ($answered) {
            return ($source === 'auto' && $digit === null) ? 'no_answer' : 'verified';
        }

        return match ($cause) {
            'phone_off' => 'phone_off',
            'wrong_number' => 'wrong_number',
            'busy', 'no_answer', 'rejected', 'cancelled', 'seat_offline', 'seat_missing' => 'no_answer',
            default => 'failed',
        };
    }

    /**
     * Finish a call exactly once: outcome, minutes, charge, order history, alerts.
     * Safe to call again (a re-delivered end event, the reaper): the second call changes nothing.
     */
    public function finalize(CallLog $log, bool $answered, int $durationSec, string $cause): CallLog
    {
        $charge = null;
        $wasOpen = false;

        $log = DB::transaction(function () use ($log, $answered, $durationSec, $cause, &$charge, &$wasOpen) {
            $row = CallLog::whereKey($log->id)->lockForUpdate()->first();
            if (! $row || $row->state === 'done') {
                return $row ?? $log;
            }
            $wasOpen = true;

            $sec = $answered ? max(0, $durationSec) : 0;
            $row->forceFill([
                'state' => 'done',
                'ended_at' => now(),
                'duration_sec' => $sec,
                'minutes' => $answered ? max(1, (int) ceil($sec / 60)) : 0,
                'outcome' => $this->outcomeFor($answered, $cause, (string) $row->source, $row->dtmf_digit, (string) $row->direction),
                'end_cause' => mb_substr($cause, 0, 40),
                'cap_hit' => $cause === 'cap' ? 'duration' : $row->cap_hit,
            ])->save();

            if ($row->direction === 'out' && $row->hold_id) {
                $charge = $this->balance->settle($row, $sec, $answered);
            }

            return $row->fresh();
        });

        if ($wasOpen) {
            $this->afterFinalize($log, $charge);
        }

        return $log;
    }

    private function afterFinalize(CallLog $log, ?float $charge): void
    {
        if ($log->order_id) {
            $order = Order::where('id', $log->order_id)->where('business_id', $log->business_id)->first();
            if ($order) {
                $actor = $log->staff_id ? User::find($log->staff_id) : null;
                $who = $log->source === 'auto' ? 'Auto Call' : ($log->staff_name ?: 'PBX');
                $label = self::LABELS[$log->outcome] ?? $log->outcome;
                $dir = $log->direction === 'in' ? 'Incoming PBX call' : 'PBX call';
                $order->logActivity('action', "{$dir}: {$label} by {$who}", $actor);
                if ($charge !== null && $charge > 0) {
                    $order->logActivity('action', 'PBX call charge: '.number_format($charge, 2).' TK', $actor);
                }
            }
        }

        if ($log->direction === 'in' && $log->outcome !== 'verified') {
            $this->tasks->raise("missed-{$log->id}", 'Missed call: '.$log->phone, 'A customer called and nobody answered. Call back from Missed Calls.', (int) $log->business_id);
        }

        if ($log->end_cause === 'cap') {
            $this->tasks->raise("cap-call-{$log->id}", 'A call was cut at the maximum length', "Call #{$log->id} reached the maximum call length and was ended automatically.", (int) $log->business_id);
        }

        if ($log->source === 'auto') {
            app(AutoCallService::class)->onEnded($log);
        }
    }

    // --------------------------------------------------------------- reaper

    /**
     * Safety net: a call whose end event never arrived must not hold money or a line forever.
     * Runs every minute from the scheduler.
     */
    /**
     * The seller's browser says this call is over (they pressed End,
     * or the session ended at their side). The seat must be free to
     * dial again IMMEDIATELY: the row leaves the busy set now, while
     * the money still waits for the bridge's end event, which carries
     * Asterisk's exact duration and settles exactly once through
     * finalize(). Rows that never reached Asterisk have no event
     * coming, so they close on the spot. If the event somehow never
     * arrives either, reapStuck()'s ending sweep closes the row.
     */
    public function endByUser(CallLog $log): CallLog
    {
        if ($log->state === 'done') {
            return $log;
        }

        if (! $log->asterisk_id) {
            return $this->finalize($log, false, 0, 'cancelled');
        }

        $this->bridge->hangup($log->asterisk_id); // kill any channel still up
        // ended_at doubles as the hangup marker (call_logs has no
        // updated_at); finalize() re-stamps it when the event lands.
        $log->forceFill(['state' => 'ending', 'ended_at' => now()])->save();

        return $log->fresh();
    }

    public function reapStuck(): int
    {
        $n = 0;

        // 'ending' rows: the seller already hung up and redialled
        // freely; only the bridge's end event is missing. Give it a
        // generous window (the per-minute pull normally lands it in
        // seconds), then close the row with the best local truth:
        // answered at answered_at, over at the hangup's ended_at.
        $ending = CallLog::where('state', 'ending')
            ->where('ended_at', '<', now()->subSeconds(120))->get();
        foreach ($ending as $log) {
            $answered = $log->answered_at !== null;
            $sec = $answered && $log->ended_at
                ? min($this->s->maxCallSec(), max(0, (int) $log->answered_at->diffInSeconds($log->ended_at)))
                : 0;
            Log::warning('PBX reaper closing an ending call whose end event never arrived', ['call_log_id' => $log->id]);
            $this->finalize($log, $answered, $sec, 'normal');
            $n++;
        }

        $stuck = CallLog::active()->get()->filter(function (CallLog $l) {
            $age = $l->started_at ? (int) $l->started_at->diffInSeconds(now()) : PHP_INT_MAX;

            return match ($l->state) {
                'dialing' => $age > 180,
                'ringing' => $age > 300,
                default => $age > $this->s->maxCallSec() + 180,
            };
        });

        foreach ($stuck as $log) {
            if ($log->asterisk_id) {
                $this->bridge->hangup($log->asterisk_id);
            }
            $answered = $log->state === 'in_call';
            $sec = $answered && $log->answered_at ? min($this->s->maxCallSec(), (int) $log->answered_at->diffInSeconds(now())) : 0;
            Log::warning('PBX reaper finalising a stuck call', ['call_log_id' => $log->id, 'state' => $log->state]);
            // An unanswered incoming call closed by the reaper is
            // a missed call, never 'failed' - otherwise it would
            // vanish from Missed Calls when the end event is lost.
            $cause = (! $answered && $log->direction === 'in') ? 'no_answer' : 'failed';
            $this->finalize($log, $answered, $sec, $cause);
            $this->tasks->raise("reap-{$log->id}", 'A call was closed by the safety check', "Call #{$log->id} never reported its end. It was closed automatically; check the calling server.", (int) $log->business_id);
            $n++;
        }

        return $n;
    }

    // ---------------------------------------------------------------- views

    /** What the browser polls after hanging up. */
    public function statusPayload(CallLog $log): array
    {
        return [
            'id' => (int) $log->id,
            'state' => $log->state,
            'done' => $log->state === 'done',
            'answered' => $log->answered_at !== null || $log->outcome === 'verified',
            'answered_at' => $log->answered_at?->toIso8601String(),
            'outcome' => $log->state === 'done' ? $log->outcome : null,
            'outcome_label' => $log->state === 'done' ? (self::LABELS[$log->outcome] ?? $log->outcome) : null,
            'duration_sec' => (int) $log->duration_sec,
            'minutes' => (int) $log->minutes,
            'charge' => $log->charge !== null ? (float) $log->charge : null,
            'direction' => $log->direction,
            'has_recording' => (bool) $log->recording_path,
        ];
    }

    private function customerId(int $biz, string $phone): ?int
    {
        $id = DB::table('customers')->where('business_id', $biz)->where('phone', $phone)->value('id');

        return $id ? (int) $id : null;
    }
}
