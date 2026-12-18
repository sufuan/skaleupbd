<?php

namespace App\Services\Pbx;

use App\Models\CallLog;
use App\Models\PbxSeat;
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
    public function match(string $phone, ?string $did = null): ?array
    {
        // Dedicated number: whoever dialled it is that shop's
        // customer, known or not (owner 2026-12-15).
        // Unknown non-shared DID: NEVER fall back to the live seller.
        $didClean = PbxSettings::normalizeDid($did);
        $sharedClean = PbxSettings::normalizeDid($this->s->trunkNumber());
        if ($didClean !== '' && $didClean !== $sharedClean) {
            $didBiz = $this->s->shopForDid($didClean);
            if ($didBiz === null) {
                return null;
            }
            $order = $this->openOrder($phone, null, $didBiz);

            return ['business_id' => $didBiz, 'order_id' => $order ? (int) $order->id : null];
        }
        $since = now()->subHours($this->s->matchWindowHours());

        // Recent callback first; then ANY past outgoing call - a
        // customer the shop once called ringing back after the
        // window must still reach that shop, not die unmatched
        // after 5s of ringback (owner 2026-12-14).
        // business_id <= 0 rows are platform-admin junk (seat-0),
        // never a shop: they must not match, ring, or count
        // against the sole-seat fallback (owner 2026-12-14).
        $call = CallLog::where('phone', $phone)->where('direction', 'out')->where('business_id', '>', 0)->where('source', '!=', 'manual')
            ->where('created_at', '>=', $since)->orderByDesc('created_at')->orderByDesc('id')->first()
            ?? CallLog::where('phone', $phone)->where('direction', 'out')->where('business_id', '>', 0)->where('source', '!=', 'manual')
                ->orderByDesc('created_at')->orderByDesc('id')->first();

        if ($call) {
            $biz = (int) $call->business_id;
            $order = $this->openOrder($phone, $since, $biz);

            return ['business_id' => $biz, 'order_id' => $order ? (int) $order->id : ($call->order_id ? (int) $call->order_id : null)];
        }

        $order = $this->openOrder($phone, $since, null) ?? $this->openOrder($phone, null, null);
        if ($order) {
            return ['business_id' => (int) $order->business_id, 'order_id' => (int) $order->id];
        }

        // Unknown caller on the shared number. With several shops
        // ringing one would leak another shop's customer, so no
        // fallback then. But while exactly ONE shop has a seat +
        // PBX number (owner test calls, first pilot seller), that
        // shop is the only possible destination - ring it instead
        // of dying unmatched. Package never gates incoming routing:
        // a seat that exists rings, whatever the pack says.
        $biz = $this->soleSeatShop();

        return $biz !== null ? ['business_id' => $biz, 'order_id' => null] : null;
    }

    /** The only shop with a seat row and a PBX number, else null. */
    public function soleSeatShop(): ?int
    {
        $shops = PbxSeat::query()->where('business_id', '>', 0)->pluck('business_id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0 && $this->s->number($id) !== '')
            ->unique()
            ->values();

        return $shops->count() === 1 ? $shops->first() : null;
    }

    private function openOrder(string $phone, $since, ?int $biz): ?object
    {
        // Orders store the phone as typed (+8801..., 8801..., 01...);
        // the caller arrives normalized. Match every stored shape.
        $variants = [$phone, '88'.$phone, '+88'.$phone];
        $q = DB::table('orders')->where('business_id', '>', 0)->whereIn('customer_phone', $variants)
            ->whereNotIn('status', self::CLOSED_STATUSES)
            ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since));
        if ($biz !== null) {
            $q->where('business_id', $biz);
        }

        return $q->orderByDesc('created_at')->orderByDesc('id')->first();
    }
}
