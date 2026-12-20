<?php

namespace App\Services\Pbx;

use App\Models\CallLog;
use App\Models\Order;
use App\Models\PbxSeat;
use App\Models\User;
use App\Services\OrderService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Automatic order-confirmation calls. The app owns the state and the money; the bridge
 * only plays the announcement, listens for one key and reports it.
 *
 * orders.auto_call_status (the Auto Call board reads these):
 *   off | queued | calling | verified (key 1 confirmed) | tagged (key 2 / no action)
 *   | no_answer (retry due) | failed (attempts used up)
 */
class AutoCallService
{
    public function __construct(
        private readonly PbxSettings $s,
        private readonly CallBalance $balance,
        private readonly BridgeClient $bridge,
        private readonly CallService $calls,
        private readonly PbxTasks $tasks,
    ) {
    }

    // ----------------------------------------------------------- scheduler

    /** Every minute: queue new orders for shops that switched auto calling on, then dial what fits. */
    public function tick(): array
    {
        $summary = ['queued' => 0, 'dialed' => 0];
        if (! $this->s->bridgeConfigured()) {
            return $summary;
        }

        foreach (DB::table('businesses')->pluck('id') as $biz) {
            $biz = (int) $biz;
            if (! $this->s->autoEnabled($biz) || $this->feeBlocked($biz)) {
                continue;
            }
            $since = $this->s->shop($biz, 'enabled_at', null);
            if (! $since) {
                continue;
            }
            $ids = Order::where('business_id', $biz)->where('status', 'Pending')->where('auto_call_status', 'off')
                ->whereIn('source', $this->s->autoSources($biz))
                ->where('created_at', '>=', Carbon::parse($since))
                ->orderBy('id')->limit(100)->pluck('id');
            if ($ids->isNotEmpty()) {
                $summary['queued'] += Order::whereIn('id', $ids)->where('auto_call_status', 'off')->update(['auto_call_status' => 'queued']);
            }
        }

        $hour = (int) now('Asia/Dhaka')->format('G');
        if ($hour < $this->s->autoStartHour() || $hour >= $this->s->autoEndHour()) {
            return $summary; // never ring customers at night
        }

        $summary['dialed'] = $this->dialDue();

        return $summary;
    }

    /** Dial queued orders and retries that are due, within the free line budget. */
    public function dialDue(?array $onlyIds = null, ?int $onlyBiz = null, ?User $adminActor = null): int
    {
        $dialed = 0;
        $q = Order::whereIn('auto_call_status', ['queued', 'no_answer'])->where('status', 'Pending')->orderBy('id')->limit(60);
        if ($onlyIds !== null) {
            $q->whereIn('id', $onlyIds);
        }
        if ($onlyBiz !== null) {
            $q->where('business_id', $onlyBiz);
        }

        foreach ($q->get() as $order) {
            if ($this->freeLines() <= 0) {
                break;
            }
            $biz = (int) $order->business_id;
            if (! $adminActor && $this->feeBlocked($biz)) {
                continue;
            }

            if ($order->auto_call_status === 'no_answer') {
                $attempts = $this->attempts((int) $order->id);
                if ($attempts >= $this->s->autoMaxAttempts($biz)) {
                    Order::where('id', $order->id)->update(['auto_call_status' => 'failed']);
                    continue;
                }
                $last = CallLog::where('order_id', $order->id)->where('source', 'auto')->max('ended_at');
                if ($last && Carbon::parse($last)->gt(now()->subMinutes($this->s->autoRetryGapMin($biz)))) {
                    continue;
                }
            }

            if ($this->dial($order, $adminActor) !== null) {
                $dialed++;
            }
        }

        return $dialed;
    }

    /** Monthly fee overdue / package expired: auto-call must stop too. */
    private function feeBlocked(int $biz): bool
    {
        if (\App\Support\ShopContext::isAdminShop($biz)) {
            return false; // the admin's own shop is never fee-blocked
        }
        if (! \Illuminate\Support\Facades\Schema::hasTable('call_accounts')) {
            return false;
        }
        $account = \App\Models\CallAccount::where('business_id', $biz)->first();

        return $account !== null && ($account->fee_overdue
            || ($account->package_renews_at && $account->package_renews_at->isPast()));
    }

    /** Auto calls may only use lines the platform keeps free for people. */
    public function freeLines(): int
    {
        return $this->s->maxChannels() - $this->s->reserveChannels() - $this->calls->channelsInUse();
    }

    private function attempts(int $orderId): int
    {
        return CallLog::where('order_id', $orderId)->where('source', 'auto')->count();
    }

    // -------------------------------------------------------- manual start

    /** "Start Auto Call" for the selected orders. Returns how many were queued and how many dialled now. */
    public function start(int $biz, array $orderIds, $actor = null): array
    {
        $ids = Order::where('business_id', $biz)->whereIn('id', array_map('intval', $orderIds))
            ->where('status', 'Pending')->whereIn('auto_call_status', ['off', 'no_answer', 'failed'])
            ->pluck('id')->all();

        if (! $ids) {
            return ['queued' => 0, 'dialed' => 0];
        }

        $queued = Order::whereIn('id', $ids)->update(['auto_call_status' => 'queued']);
        // A batch the platform admin starts by hand is not fee- or
        // balance-gated and takes no hold (owner rule 2026-12-20);
        // the scheduler's own tick() passes no actor, so a seller
        // shop's automatic calls still stop on fee/balance exactly
        // as before.
        $dialed = $this->dialDue($ids, $biz, ($actor instanceof User && $actor->isPlatformAdmin()) ? $actor : null);

        return ['queued' => $queued, 'dialed' => $dialed];
    }

    // --------------------------------------------------------------- dial

    /** Claim the order, hold the money, then ask the bridge to ring. Returns the call or null. */
    public function dial(Order $order, ?User $adminActor = null): ?CallLog
    {
        $biz = (int) $order->business_id;
        $free = $adminActor !== null || \App\Support\ShopContext::isAdminShop($biz);
        $previous = (string) $order->auto_call_status;

        $claimed = Order::where('id', $order->id)->whereIn('auto_call_status', ['queued', 'no_answer'])
            ->where('status', 'Pending')->update(['auto_call_status' => 'calling']);
        if ($claimed !== 1) {
            return null; // another worker took it, or it is no longer pending
        }

        $phone = PbxPhone::norm($order->customer_phone);
        if ($phone === null) {
            Order::where('id', $order->id)->update(['auto_call_status' => 'failed']);
            $order->logActivity('action', 'Auto call skipped: the customer phone number is not valid.', null);

            return null;
        }

        $log = CallLog::create([
            'business_id' => $biz,
            'order_id' => $order->id,
            'customer_id' => DB::table('customers')->where('business_id', $biz)->where('phone', $phone)->value('id'),
            'phone' => $phone,
            'staff_id' => $adminActor?->id,
            'staff_name' => 'Auto Call',
            'direction' => 'out',
            'source' => 'auto',
            'outcome' => 'failed',
            'minutes' => 0,
            'state' => 'dialing',
            'attempt_no' => $this->attempts((int) $order->id) + 1,
            'started_at' => now(),
            'created_at' => now(),
        ]);

        $hold = null;
        try {
            if (! $free) {
                $hold = $this->balance->hold($biz, $log, $this->s->autoMaxSec());
            }
        } catch (PbxRefused $e) {
            $log->delete();
            Order::where('id', $order->id)->update(['auto_call_status' => $previous]);
            if ($e->reason === 'balance') {
                $this->tasks->notifyShop($biz, 'autocall-low', 'Auto calling paused: balance is low', 'Add call balance so confirmation calls can continue.', '/call-center/auto');
            }

            return null;
        }

        try {
            $res = $this->bridge->autoCall([
                'call_log_id' => (int) $log->id,
                'business_id' => $biz,
                'dest' => $phone,
                'caller_id' => $this->s->trunkNumber(),
                'max_sec' => $hold ? (int) $hold->seconds : $this->s->autoMaxSec(),
                'ring_timeout' => 30,
                'announcement' => $this->announcement($order, $biz, (int) $log->id),
                'transfer_endpoint' => PbxSeat::where('business_id', $biz)->value('endpoint'),
                // The key actions travel with the call itself: when
                // the bridge cannot reach the app at the moment a key
                // is pressed (host firewall, 2026-12-02), it acts on
                // these locally and the app applies the order-side
                // effects when the dtmf event is pulled afterwards.
                'key1_action' => (string) $this->s->shop($biz, 'key1_action', 'confirm'),
                'key2_action' => (string) $this->s->shop($biz, 'key2_action', 'tag'),
            ]);
            if (! empty($res['asterisk_id'])) {
                $log->forceFill(['asterisk_id' => (string) $res['asterisk_id']])->save();
            }
        } catch (BridgeError $e) {
            Log::error('Auto call could not be started: '.$e->getMessage(), ['call_log_id' => $log->id]);
            $this->calls->finalize($log->fresh(), false, 0, 'failed');

            return $log->fresh();
        }

        return $log->fresh();
    }

    // ------------------------------------------------------- announcement

    /** @return array{mode:string, text?:string, key:string} */
    public function announcement(Order $order, int $biz, int $callLogId): array
    {
        $source = (string) $this->s->shop($biz, 'voice_source', 'text');
        if (in_array($source, ['upload', 'record'], true) && (bool) $this->s->shop($biz, 'audio_ready', false)) {
            return ['mode' => 'file', 'key' => 'ann-'.$biz];
        }

        return ['mode' => 'tts', 'key' => 'cl'.$callLogId, 'text' => $this->renderText($order, $biz)];
    }

    /** The shop's text with the order's real product, address and COD total filled in. */
    public function renderText(Order $order, int $biz): string
    {
        $f = $this->facts($order, $biz);

        $custom = trim((string) $this->s->shop($biz, 'announcement', ''));
        if ($custom !== '') {
            $text = preg_replace_callback('/\{(name|shop|product|address|total|invoice)\}/', fn ($m) => (string) ($f[$m[1]] ?? ''), $custom);

            return trim((string) preg_replace('/\s{2,}/u', ' ', (string) $text));
        }

        $parts = ['আসসালামু আলাইকুম'.($f['name'] ? ' '.$f['name'] : '').'।'];
        $parts[] = ($f['shop'] ? $f['shop'].' থেকে ' : '').($f['product'] ? 'আপনি '.$f['product'].' অর্ডার করেছেন।' : 'আপনি একটি অর্ডার করেছেন।');
        if ($f['address']) {
            $parts[] = 'ডেলিভারির ঠিকানা '.$f['address'].'।';
        }
        if ($f['total']) {
            $parts[] = 'মোট '.$f['total'].' টাকা।';
        }

        return implode(' ', $parts);
    }

    /** ASSUMPTION (verify): column and relation names for address, total and items. Missing facts are simply left out. */
    private function facts(Order $order, int $biz): array
    {
        // Integration fix (assistant, 2026-12-01): strtr with two string arguments maps
        // single BYTES, which corrupts the multi-byte Bangla digits (malformed UTF-8 made
        // the bridge payload un-encodable and crashed dial()). The array form maps whole
        // strings and is safe.
        $bn = static fn (string $s): string => strtr($s, ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯']);

        $total = $order->total ?? $order->grand_total ?? $order->total_amount ?? null;
        $totalText = '';
        if (is_numeric($total)) {
            $t = (float) $total;
            $totalText = $bn(floor($t) == $t ? (string) (int) $t : number_format($t, 2, '.', ''));
        }

        $product = null;
        try {
            $first = $order->items()->first();
            $product = $first?->product_name ?? $first?->name ?? null;
        } catch (\Throwable) {
            // no items relation: the sentence is spoken without a product name
        }

        return [
            'name' => (string) ($order->customer_name ?? ''),
            'shop' => (string) DB::table('businesses')->where('id', $biz)->value('name'),
            'product' => $product ? (string) $product : '',
            'address' => (string) ($order->customer_address ?? $order->address ?? ''),
            'total' => $totalText,
            'invoice' => (string) ($order->invoice_no ?? ''),
        ];
    }

    // --------------------------------------------------------------- keys

    /**
     * The customer pressed a key. Everything lands on the order through OrderService:
     * a confirmation is a real approve, never a direct write to orders.status.
     *
     * @return array{ok:bool, play?:string|null, hangup?:bool, transfer?:string|null, ignored?:bool}
     */
    public function handleDtmf(CallLog $log, string $digit): array
    {
        if ($log->source !== 'auto' || ! $log->order_id) {
            return ['ok' => false, 'play' => 'scalenow/ac-invalid', 'hangup' => true];
        }
        if (! in_array($digit, ['1', '2'], true)) {
            return ['ok' => true, 'ignored' => true];
        }

        // The order must belong to the call's own shop; a mismatch is refused and alarmed.
        $order = Order::where('id', $log->order_id)->where('business_id', $log->business_id)->first();
        if (! $order) {
            Log::critical('Auto call key press for an order outside the call\'s shop was refused', ['call_log_id' => $log->id, 'order_id' => $log->order_id]);

            return ['ok' => false, 'play' => 'scalenow/ac-invalid', 'hangup' => true];
        }

        $biz = (int) $log->business_id;
        $log->forceFill(['dtmf_digit' => $digit])->save();
        $action = (string) $this->s->shop($biz, $digit === '1' ? 'key1_action' : 'key2_action', $digit === '1' ? 'confirm' : 'tag');
        $actor = $this->actor($biz);

        if ($action === 'confirm') {
            try {
                app(OrderService::class)->approve($order, $actor);
                Order::where('id', $order->id)->update(['auto_call_status' => 'verified']);
                $order->logActivity('action', 'Auto call: customer pressed 1, order confirmed.', $actor);

                return ['ok' => true, 'play' => 'scalenow/ac-thanks-confirm', 'hangup' => true];
            } catch (\Throwable $e) {
                Order::where('id', $order->id)->update(['auto_call_status' => 'tagged']);
                $order->logActivity('action', 'Auto call: customer pressed 1 but the order could not be approved ('.mb_substr($e->getMessage(), 0, 120).'). Please review it.', $actor);
                $this->tasks->raise("autocall-approve-{$order->id}", 'Auto call could not approve an order', "Order #{$order->invoice_no}: the customer pressed 1 but approval failed. Review it manually.", $biz);

                return ['ok' => true, 'play' => 'scalenow/ac-thanks-tag', 'hangup' => true];
            }
        }

        if ($action === 'transfer') {
            Order::where('id', $order->id)->update(['auto_call_status' => 'tagged']);
            $order->logActivity('action', "Auto call: customer pressed {$digit}, transferred to the calling staff.", $actor);

            return ['ok' => true, 'play' => null, 'hangup' => false, 'transfer' => PbxSeat::where('business_id', $biz)->value('endpoint')];
        }

        // tag and none: record the answer only; the order's status never changes here.
        Order::where('id', $order->id)->update(['auto_call_status' => 'tagged']);
        $order->logActivity('action', $action === 'tag'
            ? "Auto call: customer pressed {$digit} (tagged, status unchanged)."
            : "Auto call: customer pressed {$digit} (recorded, no action).", $actor);

        return ['ok' => true, 'play' => 'scalenow/ac-thanks-tag', 'hangup' => true];
    }

    /** After a call ends without a key: schedule the retry or give up. */
    public function onEnded(CallLog $log): void
    {
        if ($log->source !== 'auto' || ! $log->order_id) {
            return;
        }
        $order = Order::where('id', $log->order_id)->where('business_id', $log->business_id)->first();
        if (! $order || in_array($order->auto_call_status, ['verified', 'tagged'], true)) {
            return;
        }

        $biz = (int) $log->business_id;
        $attempts = $this->attempts((int) $order->id);
        $max = $this->s->autoMaxAttempts($biz);
        $final = $order->status !== 'Pending' || $attempts >= $max;

        Order::where('id', $order->id)->update(['auto_call_status' => $final ? 'failed' : 'no_answer']);
        $label = CallService::LABELS[$log->outcome] ?? $log->outcome;
        $order->logActivity('action', "Auto call attempt {$attempts}/{$max}: {$label}.", null);
        if ($final && $order->status === 'Pending') {
            $order->logActivity('action', "Auto call gave up after {$attempts} attempts. Please call the customer.", null);
        }
    }

    private function actor(int $biz): ?User
    {
        $id = $this->s->seatUserId($biz);

        return ($id ? User::where('id', $id)->where('business_id', $biz)->first() : null)
            ?? User::where('business_id', $biz)->orderBy('id')->first();
    }
}
