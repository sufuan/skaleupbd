<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerLoyaltyLedger;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Per-shop Customer Loyalty Points engine backed by an immutable ledger
 * (customer_loyalty_ledgers) and cached balance on customers.loyalty_points.
 *
 * Default rule: 1 point per ৳100 of Delivered order grand_total.
 * Reverses automatically if a Delivered order is later Returned or Cancelled.
 * Idempotency keys guarantee zero double-awards on retries or status bounces.
 */
class CustomerLoyaltyService
{
    public const DEFAULT_TAKA_PER_POINT = 100;

    public function __construct(private readonly SettingsService $settings) {}

    public function takaPerPoint(int $businessId): int
    {
        $raw = (int) $this->settings->get("customers.{$businessId}.loyalty_taka_per_point", self::DEFAULT_TAKA_PER_POINT);

        return max(10, $raw ?: self::DEFAULT_TAKA_PER_POINT);
    }

    public function earnForOrder(Order $order, ?User $actor = null): ?CustomerLoyaltyLedger
    {
        if (! $order->customer_id || ! Schema::hasTable('customer_loyalty_ledgers')) {
            return null;
        }
        if ($order->status !== 'Delivered') {
            return null;
        }

        $divisor = $this->takaPerPoint((int) $order->business_id);
        $points = (int) floor(max(0, (float) $order->grand_total) / $divisor);
        if ($points <= 0) {
            return null;
        }

        $key = "earn:order:{$order->id}";

        return DB::transaction(function () use ($order, $points, $key, $actor) {
            if (CustomerLoyaltyLedger::where('idempotency_key', $key)->exists()) {
                return null;
            }
            $customer = Customer::where('business_id', $order->business_id)
                ->whereKey($order->customer_id)
                ->lockForUpdate()
                ->first();
            if (! $customer) {
                return null;
            }

            $newBalance = max(0, (int) $customer->loyalty_points + $points);
            $customer->loyalty_points = $newBalance;
            $customer->save();

            return CustomerLoyaltyLedger::create([
                'business_id' => $order->business_id,
                'customer_id' => $customer->id,
                'order_id' => $order->id,
                'type' => 'earn',
                'points' => $points,
                'balance_after' => $newBalance,
                'idempotency_key' => $key,
                'note' => "Earned from delivered order {$order->invoice_no}",
                'created_by' => $actor?->id,
                'created_at' => now(),
            ]);
        });
    }

    public function reverseForOrder(Order $order, ?User $actor = null): ?CustomerLoyaltyLedger
    {
        if (! $order->customer_id || ! Schema::hasTable('customer_loyalty_ledgers')) {
            return null;
        }

        $earnKey = "earn:order:{$order->id}";
        $revKey = "reverse:order:{$order->id}";

        return DB::transaction(function () use ($order, $earnKey, $revKey, $actor) {
            if (CustomerLoyaltyLedger::where('idempotency_key', $revKey)->exists()) {
                return null;
            }
            $earned = CustomerLoyaltyLedger::where('idempotency_key', $earnKey)->first();
            if (! $earned || (int) $earned->points <= 0) {
                return null;
            }

            $customer = Customer::where('business_id', $order->business_id)
                ->whereKey($order->customer_id)
                ->lockForUpdate()
                ->first();
            if (! $customer) {
                return null;
            }

            $deduct = (int) $earned->points;
            $newBalance = max(0, (int) $customer->loyalty_points - $deduct);
            $customer->loyalty_points = $newBalance;
            $customer->save();

            return CustomerLoyaltyLedger::create([
                'business_id' => $order->business_id,
                'customer_id' => $customer->id,
                'order_id' => $order->id,
                'type' => 'reverse',
                'points' => -$deduct,
                'balance_after' => $newBalance,
                'idempotency_key' => $revKey,
                'note' => "Reversed points for {$order->status} order {$order->invoice_no}",
                'created_by' => $actor?->id,
                'created_at' => now(),
            ]);
        });
    }

    /** Manual seller adjustment: earn (bonus) or redeem (spend). */
    public function adjust(Customer $customer, string $type, int $points, string $note, ?User $actor = null): CustomerLoyaltyLedger
    {
        if (! in_array($type, ['earn', 'redeem', 'adjust'], true)) {
            throw new RuntimeException('Invalid loyalty point action.');
        }
        if ($points <= 0) {
            throw new RuntimeException('Points must be greater than zero.');
        }

        $signed = $type === 'redeem' ? -$points : $points;

        return DB::transaction(function () use ($customer, $type, $signed, $note, $actor) {
            $locked = Customer::where('business_id', $customer->business_id)
                ->whereKey($customer->id)
                ->lockForUpdate()
                ->firstOrFail();

            $current = (int) $locked->loyalty_points;
            if ($signed < 0 && ($current + $signed) < 0) {
                throw new RuntimeException('Not enough loyalty points to redeem.');
            }

            $newBalance = $current + $signed;
            $locked->loyalty_points = $newBalance;
            $locked->save();

            return CustomerLoyaltyLedger::create([
                'business_id' => $locked->business_id,
                'customer_id' => $locked->id,
                'order_id' => null,
                'type' => $type,
                'points' => $signed,
                'balance_after' => $newBalance,
                'idempotency_key' => null,
                'note' => mb_substr(trim($note), 0, 255) ?: ($type === 'redeem' ? 'Points redeemed' : 'Manual points adjustment'),
                'created_by' => $actor?->id,
                'created_at' => now(),
            ]);
        });
    }

    /** Idempotent backfill for existing Delivered orders of a business. */
    public function backfillDelivered(int $businessId): int
    {
        $awarded = 0;
        Order::where('business_id', $businessId)
            ->where('status', 'Delivered')
            ->whereNotNull('customer_id')
            ->orderBy('id')
            ->chunkById(200, function ($orders) use (&$awarded) {
                foreach ($orders as $order) {
                    if ($this->earnForOrder($order) !== null) {
                        $awarded++;
                    }
                }
            });

        return $awarded;
    }
}
