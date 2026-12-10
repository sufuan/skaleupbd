<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Console\Command;

/**
 * Automatic courier status sync (owner order 2026-12-10).
 *
 * A seller who connects a courier must never have to register a webhook
 * URL or invent / sync a "webhook secret" in the courier's panel, so
 * delivery statuses cannot depend on webhooks alone. This sweep asks
 * each courier's own API for the live status of every in-flight parcel
 * and applies it through BookingService::forceCheck - the same guarded
 * path as a manual status check (money guards, forward-only rules and
 * row locking all live there).
 *
 * Place in: app/Console/Commands/SyncCourierStatuses.php
 *
 * Register in routes/console.php:
 *   Schedule::command('courier:sync-statuses')->everyFifteenMinutes()->withoutOverlapping();
 */
final class SyncCourierStatuses extends Command
{
    protected $signature = 'courier:sync-statuses';
    protected $description = 'Pull live delivery statuses from courier APIs for in-flight orders and apply them automatically.';

    public function handle(BookingService $booking): int
    {
        $orders = Order::query()
            ->whereNotNull('courier_method_id')
            ->whereNotNull('tracking_id')
            ->whereIn('status', ['Processing', 'Shipped'])
            ->whereHas('courierMethod', fn ($q) => $q
                ->where('is_active', true)
                ->where('courier_type', '!=', 'OTHERS'))
            ->where(fn ($q) => $q
                ->whereNull('courier_checked_at')
                ->orWhere('courier_checked_at', '<=', now()->subMinutes(10)))
            // Never-checked parcels first, then the longest-waiting.
            ->orderByRaw('CASE WHEN courier_checked_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('courier_checked_at')
            ->limit(200)
            ->get();

        $checked = 0;
        foreach ($orders as $order) {
            try {
                // Stamp FIRST: a courier that errors must throttle too,
                // not be retried on every run for the whole 15 minutes.
                $order->update(['courier_checked_at' => now()]);

                $owner = User::shopOwner((int) $order->business_id);
                if (! $owner) {
                    continue;
                }

                $booking->forceCheck($order, $owner);
                $checked++;
            } catch (\Throwable $e) {
                // One bad parcel (or one courier outage) never kills the run.
                report($e);
            }
        }

        $this->info("Courier status sync: {$checked} order(s) checked of {$orders->count()} due.");

        return self::SUCCESS;
    }
}
