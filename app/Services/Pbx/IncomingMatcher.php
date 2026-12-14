<?php

namespace App\Services\Pbx;

use App\Models\CallLog;
use Illuminate\Support\Facades\DB;

/**
 * One 096 number, many shops. The caller's number is matched to ONE shop:
 *  1. the shop that most recently called this number (a callback), inside the window;
 *  2. otherwise the shop with this number's most recent open order, inside the window.
 */
class IncomingMatcher
{
    /** ASSUMPTION (verify): statuses that mean an order is finished. Everything else is "open". */
    public const CLOSED_STATUSES = ['Delivered', 'Cancelled', 'Returned', 'Completed', 'Rejected'];

    public function __construct(private readonly PbxSettings $s)
    {
    }

    /** @return array{business_id:int, order_id:?int}|null */
    public function match(string $phone): ?array
    {
        $since = now()->subHours($this->s->matchWindowHours());

        // Recent callback first; then ANY past outgoing call - a
        // customer the shop once called ringing back after the
        // window must still reach that shop, not die unmatched
        // after 5s of ringback (owner 2026-12-14).
        $call = CallLog::where('phone', $phone)->where('direction', 'out')
            ->where('created_at', '>=', $since)->orderByDesc('created_at')->orderByDesc('id')->first()
            ?? CallLog::where('phone', $phone)->where('direction', 'out')
                ->orderByDesc('created_at')->orderByDesc('id')->first();

        if ($call) {
            $biz = (int) $call->business_id;
            $order = $this->openOrder($phone, $since, $biz);

            return ['business_id' => $biz, 'order_id' => $order ? (int) $order->id : ($call->order_id ? (int) $call->order_id : null)];
        }

        $order = $this->openOrder($phone, $since, null) ?? $this->openOrder($phone, null, null);

        return $order ? ['business_id' => (int) $order->business_id, 'order_id' => (int) $order->id] : null;
    }

    private function openOrder(string $phone, $since, ?int $biz): ?object
    {
        $q = DB::table('orders')->where('customer_phone', $phone)
            ->whereNotIn('status', self::CLOSED_STATUSES)
            ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since));
        if ($biz !== null) {
            $q->where('business_id', $biz);
        }

        return $q->orderByDesc('created_at')->orderByDesc('id')->first();
    }
}
