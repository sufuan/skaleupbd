<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Order;
use Illuminate\Support\Facades\Schema;

/**
 * Delivered-order archive (owner order 2026-12-17).
 *
 * A Delivered order moves out of the default order list N days after
 * delivered_at (default 30, per-shop on/off + days in Settings ->
 * Advanced). Archive is ONLY a visibility flag (orders.archived_at):
 * status, money, stock and points are never touched, and no report,
 * P&L, dashboard or success-rate query filters on it - archived
 * orders keep counting everywhere they counted before. The Archived
 * tab on the order list shows them; manual archive/unarchive is
 * always available for a Delivered order.
 */
class OrderArchiveService
{
    public function __construct(private readonly SettingsService $settings) {}

    /** @return array{enabled: bool, days: int} */
    public function config(int $biz): array
    {
        return [
            'enabled' => (bool) $this->settings->bizGet($biz, "orders.{$biz}.auto_archive_enabled", 'orders.auto_archive_enabled', true),
            'days' => max(1, min(3650, (int) $this->settings->bizGet($biz, "orders.{$biz}.auto_archive_days", 'orders.auto_archive_days', 30))),
        ];
    }

    /**
     * Archive every due Delivered order, shop by shop (each shop's own
     * on/off + days). Query-level update: no model events, no observer
     * side effects, updated_at untouched so nothing that reads it
     * (money period fallbacks included) can shift.
     *
     * @return array{archived: int, businesses: int}
     */
    public function sweep(): array
    {
        if (! Schema::hasColumn('orders', 'archived_at')) {
            return ['archived' => 0, 'businesses' => 0];
        }
        $archived = 0;
        $businesses = 0;
        foreach (Business::pluck('id') as $biz) {
            $cfg = $this->config((int) $biz);
            if (! $cfg['enabled']) {
                continue;
            }
            $businesses++;
            $archived += Order::where('business_id', $biz)
                ->where('status', 'Delivered')
                ->whereNull('archived_at')
                ->whereNotNull('delivered_at')
                ->where('delivered_at', '<=', now()->subDays($cfg['days']))
                ->update(['archived_at' => now()]);
        }

        return ['archived' => $archived, 'businesses' => $businesses];
    }

    public function archive(Order $order): void
    {
        // Query update, like the sweep: updated_at must not move.
        Order::whereKey($order->id)->update(['archived_at' => now()]);
        $order->archived_at = now();
    }

    public function unarchive(Order $order): void
    {
        Order::whereKey($order->id)->update(['archived_at' => null]);
        $order->archived_at = null;
    }
}
