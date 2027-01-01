<?php

namespace App\Services;

use App\Models\CourierMethod;
use App\Models\Customer;
use App\Models\IpPhoneBlock;
use App\Models\Order;
use App\Services\Couriers\DriverFactory;
use Illuminate\Support\Facades\Cache;

/**
 * Fraud / success-rate signal for a customer phone inside one business.
 * (a) own-history record computed from the platform's own orders;
 * (b) block-list match. Courier-network checks join here when M3 wires
 * the seller's courier credentials.
 */
class SuccessRateService
{
    /**
     * @return array{rate:?int, verdict:string, note:string, orders:int, delivered:int, returned:int, network_pending:bool}
     *
     * $deferNetwork: never call a courier API from here. The network part is
     * read from the cache only; when a connected courier has no cached entry
     * the result carries network_pending=true and the caller is expected to
     * queue RefreshFraudCheckJob (order intake must never wait on a courier).
     */
    public function forPhone(int $businessId, string $phone, bool $deferNetwork = false): array
    {
        $phone = PhoneNormalizer::normalize($phone);

        $base = Order::where('business_id', $businessId)->where('customer_phone', $phone);
        $orders = (clone $base)->count();
        $delivered = (clone $base)->where('status', 'Delivered')->count();
        $returned = (clone $base)->whereIn('status', ['Returned'])->count();
        $outcomes = $delivered + $returned;
        $rate = $outcomes > 0 ? (int) round($delivered / $outcomes * 100) : null;

        $blocked = IpPhoneBlock::where('business_id', $businessId)
            ->where('type', 'phone')->where('value', $phone)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
        $blacklisted = Customer::where('business_id', $businessId)->where('phone', $phone)->value('is_blacklisted');

        // Courier network check (Central-First Fraud Checker -> Authorized Seller Steadfast Fallback,
        // plus the shop's own connected Pathao/Paperfly/eCourier checks): the couriers' own
        // network-wide record for this phone is the headline figure when any provider answers;
        // this shop's own history stays alongside.
        $networkPending = false;
        $fraudUnavailable = false;
        $network = $this->networkCheck($businessId, $phone, $deferNetwork, $networkPending, $fraudUnavailable);
        $headlineRate = $rate;
        $headline = 'history';
        $networkRates = collect($network)->filter(fn ($n) => $n['rate'] !== null);
        if ($networkRates->isNotEmpty()) {
            // Owner rule 2026-12-13: simple average across every
            // connected courier that answered — never one courier alone.
            $headlineRate = (int) round($networkRates->avg(fn ($n) => (float) $n['rate']));
            $headline = 'network';
        }

        // Minimum sample for a rate-based red flag (Round 2 finding
        // 23): one returned order made a brand-new customer "0% -
        // RED ALERT". A rate only earns the risky verdict once at
        // least 3 completed outcomes stand behind the headline figure
        // (own delivered+returned for a history headline, the summed
        // network outcomes for a network headline). Below that the
        // rate still shows, under the low_sample verdict — never the
        // red alert. A deliberate block/blacklist stays risky at any
        // sample: that is a human decision, not a statistic.
        $sample = $headline === 'network'
            ? (int) $networkRates->sum(fn ($n) => (int) ($n['delivered'] ?? 0) + (int) ($n['returned'] ?? 0))
            : $outcomes;

        if ($blocked || $blacklisted) {
            $verdict = 'risky';
            $note = 'This number is on the block list';
        } elseif ($headlineRate === null) {
            $verdict = 'not_checked';
            $note = $fraudUnavailable ? FraudCheckerService::UNAVAILABLE_MESSAGE : 'No delivery history yet';
        } elseif ($headlineRate < 60 && $sample < 3) {
            $verdict = 'low_sample';
            $note = __(':orders orders · :delivered delivered · :returned returned', ['orders' => $orders, 'delivered' => $delivered, 'returned' => $returned]);
        } elseif ($headlineRate >= 60) {
            $verdict = 'safe';
            // Y3-F11: this note used to be a hardcoded English string -
            // it rendered in English inside the Bangla order page.
            $note = __(':orders orders · :delivered delivered · :returned returned', ['orders' => $orders, 'delivered' => $delivered, 'returned' => $returned]);
        } else {
            $verdict = 'risky';
            $note = __(':orders orders · :delivered delivered · :returned returned', ['orders' => $orders, 'delivered' => $delivered, 'returned' => $returned]);
        }
        if ($headline === 'network' && ! ($blocked || $blacklisted)) {
            $note = __('Courier network :rate% · this shop: :note', ['rate' => $headlineRate, 'note' => $note]);
        }

        return ['rate' => $headlineRate, 'verdict' => $verdict, 'note' => $note, 'sample' => $sample,
            'orders' => $orders, 'delivered' => $delivered, 'returned' => $returned,
            'blocked' => $blocked || $blacklisted,
            'network' => $network, 'headline' => $headline, 'network_pending' => $networkPending,
            'fraud_unavailable' => $fraudUnavailable && $networkRates->isEmpty(),
            'fraud_unavailable_message' => ($fraudUnavailable && $networkRates->isEmpty()) ? FraudCheckerService::UNAVAILABLE_MESSAGE : null];
    }

    /**
     * Run the LIVE check for an existing order and store the outcome on it
     * (the same silent overwrite approve() does). Called by
     * RefreshFraudCheckJob so the snapshot taken at intake — local history
     * plus whatever network results were already cached — is completed by
     * the courier-network figures a few seconds later, off the request path.
     */
    public function refreshOrderSnapshot(Order $order, bool $fresh = false): void
    {
        if ($fresh) {
            // Manual recheck: drop the 10-minute network cache for this
            // phone so Central + Fallback + connected couriers are really asked again.
            $phone = PhoneNormalizer::normalize((string) $order->customer_phone);
            Cache::forget('fraudnet:central:' . $order->business_id . ':' . $phone);
            foreach (CourierMethod::where('business_id', $order->business_id)->pluck('id') as $id) {
                Cache::forget('fraudnet:' . $order->business_id . ':' . $phone . ':' . $id);
            }
        }
        $check = $this->forPhone((int) $order->business_id, (string) $order->customer_phone);
        if ($check['verdict'] !== $order->fraud_verdict
            || $check['rate'] !== $order->fraud_rate
            || $check['note'] !== $order->fraud_note) {
            $order->fraud_verdict = $check['verdict'];
            $order->fraud_rate = $check['rate'];
            $order->fraud_note = $check['note'];
            $order->save();
        }
        // Retroactive auto-approve: a Pending order whose refreshed rate
        // now meets the shop threshold approves itself, whichever caller
        // refreshed the snapshot (job, manual refresh, detail page).
        try {
            app(AutoApproveService::class)->evaluate($order);
        } catch (\Throwable) {
            // Auto-approve must never fail the snapshot refresh.
        }
    }

    /** @return array<int, array{courier:string, rate:?float, delivered:?int, returned:?int, label:?string}> */
    /** @var array<int, \Illuminate\Support\Collection> */
    private array $methodsCache = [];

    private function networkCheck(int $businessId, string $phone, bool $deferNetwork = false, ?bool &$pending = null, ?bool &$unavailable = null): array
    {
        $out = [];
        $answeredTypes = [];
        $fraudSvc = app(FraudCheckerService::class);

        // Step A (Priority 1 + 2): Independent Central-First Fraud Checker with Authorized Seller Steadfast Fallback
        $centralCacheKey = 'fraudnet:central:' . $businessId . ':' . $phone;
        $centralCached = Cache::get($centralCacheKey);
        $centralRes = null;

        if ($deferNetwork) {
            if ($centralCached === null) {
                $pending = true;
            } elseif (is_array($centralCached) && array_key_exists('done', $centralCached)) {
                $centralRes = $centralCached['result'] ?? null;
            }
        } else {
            if ($centralCached !== null && is_array($centralCached) && array_key_exists('done', $centralCached)) {
                $centralRes = $centralCached['result'] ?? null;
            } else {
                $centralRes = $fraudSvc->executeFraudCheck($phone, $businessId);
                // Short cache (2m) when unavailable so recovery is prompt; 10m when checked cleanly.
                $ttl = ($centralRes['status'] ?? '') === 'unavailable' ? now()->addMinutes(2) : now()->addMinutes(10);
                Cache::put($centralCacheKey, ['done' => true, 'result' => $centralRes], $ttl);
            }
        }

        if (is_array($centralRes)) {
            if (($centralRes['ok'] ?? false) === true && ! empty($centralRes['couriers']) && is_array($centralRes['couriers'])) {
                foreach ($centralRes['couriers'] as $cType => $cData) {
                    if (! is_array($cData) || ($cData['rate'] ?? null) === null) {
                        continue;
                    }
                    $label = CourierMethod::LABELS[$cType] ?? ucfirst(strtolower((string) $cType));
                    $out[] = [
                        'courier' => $label,
                        'type' => (string) $cType,
                        'rate' => (float) $cData['rate'],
                        'delivered' => $cData['delivered'] ?? null,
                        'returned' => $cData['returned'] ?? null,
                        'label' => $cData['label'] ?? null,
                    ];
                    $answeredTypes[(string) $cType] = true;
                }
            } elseif (($centralRes['status'] ?? '') === 'unavailable') {
                $unavailable = true;
            }
        }

        // Step B: Shop's own connected direct courier checks (Pathao, Paperfly, eCourier, and own Steadfast if not yet answered)
        $required = [
            'STEADFAST' => ['api_key', 'api_secret'],
            // Pathao merchant panel fraud check needs panel email + password (works for BOTH V1 and V2 connections)
            'PATHAO' => ['client_email', 'password'],
            'ECOURIER' => ['api_key', 'api_secret', 'user_id'],
            // Paperfly Smart Check signs in with the shop's own panel login.
            'PAPERFLY' => ['username', 'password'],
        ];
        $methods = $this->methodsCache[$businessId] ??= CourierMethod::where('business_id', $businessId)
            ->where('is_active', true)
            ->whereIn('courier_type', array_keys($required))
            ->get();
        foreach ($methods as $method) {
            if (isset($answeredTypes[$method->courier_type])) {
                continue; // Already answered by Central/Fallback — never make duplicate calls for the same courier
            }
            if (! config('couriers.mock') && ! DriverFactory::hasRealCredentials($method, $required[$method->courier_type])) {
                continue; // placeholder credentials — not really connected, never call out
            }
            $cacheKey = 'fraudnet:' . $businessId . ':' . $phone . ':' . $method->id;
            if ($deferNetwork) {
                $cached = Cache::get($cacheKey);
                if ($cached === null) {
                    $pending = true;
                    continue;
                }
                $result = $this->unwrapFraudResult($cached);
            } else {
                $cached = Cache::get($cacheKey);
                if ($cached !== null) {
                    $result = $this->unwrapFraudResult($cached);
                } else {
                    $result = DriverFactory::for($method)->fraudCheck($phone, $method);
                    Cache::put($cacheKey, ['done' => true, 'result' => $result], now()->addMinutes(10));
                }
            }
            if ($result !== null) {
                $out[] = ['courier' => $method->label(), 'type' => $method->courier_type] + $result;
                $answeredTypes[$method->courier_type] = true;
            }
        }

        return $out;
    }

    /**
     * Unwrap a cached fraud-check entry. New entries are stored as
     * ['done' => true, 'result' => ?array]; entries written before the
     * wrapper existed are the bare result array (or a bare null, which
     * Cache::get already reports as a miss — the refresh job then re-runs
     * the check and rewrites it in the wrapped form).
     */
    private function unwrapFraudResult(mixed $cached): ?array
    {
        if (is_array($cached) && array_key_exists('done', $cached)) {
            $result = $cached['result'] ?? null;

            return is_array($result) ? $result : null;
        }

        return is_array($cached) ? $cached : null;
    }
}
