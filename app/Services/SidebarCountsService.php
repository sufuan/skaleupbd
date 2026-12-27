<?php

namespace App\Services;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\CallLog;
use App\Models\Conversation;
use App\Models\AppNotification;
use App\Models\Order;
use App\Models\Purchase;
use App\Models\SidebarSeen;
use App\Models\User;
use App\Models\WorkTask;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar/topbar badge counts. Every count belongs to ONE sub-menu item
 * (the app shell sums children onto a collapsed parent):
 *
 *   orders_list          → Orders → Order List        (watermarked)
 *   delivery_ready       → Delivery → Ready to Ship   (watermarked)
 *   messages_inbox       → Messages → Inbox           (AI drafts waiting for approval, no watermark)
 *   purchases_toreceive  → Purchase → Purchases       (watermarked)
 *   work_control         → Work Inbox → Work Control  (watermarked)
 *   sellers_pending      → Sellers → Seller Verification, platform only (watermarked)
 *                          (counts businesses awaiting approval — the same
 *                          figure the Sellers page banner shows; it used to
 *                          count pending payment claims, so the badge stayed
 *                          lit after the last seller was approved)
 *   notifications_unread → topbar bell                (real read state)
 *
 * A watermarked count = matching rows that arrived after the user's
 * sidebar_seen watermark for that key (no row → everything counts, as
 * before this feature). Visiting the sub-menu page posts the watermark
 * to now and the badge clears until something new arrives. The
 * watermark is a (seen_at, seen_id) pair: timestamps are stored at
 * second precision, so a row created in the same second as the visit
 * is still recognised as new by its higher id.
 */
class SidebarCountsService
{
    /** Keys that use the seen-watermark (POST /sidebar-counts/seen). */
    public const WATERMARKED = [
        'orders_list',
        'delivery_ready',
        'purchases_toreceive',
        'work_control',
        'sellers_pending',
    ];

    public function isWatermarked(string $key): bool
    {
        return in_array($key, self::WATERMARKED, true);
    }

    /** Keep only rows that arrived after the key's watermark. */
    private function afterWatermark(Builder $query, ?SidebarSeen $seen, string $column = 'created_at'): Builder
    {
        if (! $seen) {
            return $query;
        }

        return $query->where(function (Builder $w) use ($seen, $column) {
            $w->where($column, '>', $seen->seen_at)
                ->orWhere(fn (Builder $w2) => $w2->where($column, $seen->seen_at)->where('id', '>', $seen->seen_id));
        });
    }

    /**
     * @param  ?int  $bizOverride  the viewed shop in view-as-seller
     *                             (ধাপ ৩): shop counts resolve that
     *                             shop, while the seen watermarks stay
     *                             the signed-in user's own rows.
     * @return array<string, int>
     */
    public function countsFor(?User $user, ?int $bizOverride = null): array
    {
        $biz = $bizOverride ?? $user?->business_id ?? ($user?->isPlatformAdmin() ? \App\Support\ShopContext::adminShopId() : null);
        $seen = ($user && Schema::hasTable('sidebar_seen'))
            ? SidebarSeen::where('user_id', $user->id)->get()->keyBy('key')
            : collect();

        $hasOrders = $biz && Schema::hasTable('orders');
        $notifViewAsBiz = ($user?->is_platform_admin && $bizOverride && ! \App\Support\ShopContext::isAdminShop((int) $bizOverride))
            ? (int) $bizOverride
            : null;
        $hasNotifs = $user && Schema::hasTable('app_notifications') && Schema::hasColumn('app_notifications', 'business_id');
        $notifItems = $hasNotifs
            ? AppNotification::visibleTo($user, $notifViewAsBiz)
                ->latest('id')
                ->limit(8)
                ->get()
                ->map(fn ($n) => [
                    'id' => $n->id,
                    'kind' => $n->kind,
                    'title' => $n->title,
                    'body' => $n->body,
                    'link' => $n->link,
                    'read' => $n->read_at !== null,
                    'time' => $n->created_at?->diffForHumans(),
                ])->all()
            : [];

        $adminAll = $user?->is_platform_admin
            && (! $biz || \App\Support\ShopContext::isAdminShop((int) $biz));

        $latestInbound = null;
        if (Schema::hasTable('chat_messages') && Schema::hasTable('conversations') && ($adminAll || $biz)) {
            $m = ChatMessage::where('direction', 'in')
                ->when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
                ->latest('id')
                ->first(['id', 'conversation_id', 'body', 'created_at']);
            if ($m) {
                $conv = Conversation::find($m->conversation_id, ['id', 'customer_name', 'channel']);
                $latestInbound = [
                    'id' => (int) $m->id,
                    'conversation_id' => (int) $m->conversation_id,
                    'customer_name' => (string) ($conv?->customer_name ?: 'Customer'),
                    'channel' => (string) ($conv?->channel ?: 'facebook'),
                    'body' => mb_substr(trim((string) ($m->body ?? '')), 0, 120, 'UTF-8'),
                    'created_at' => $m->created_at?->toIso8601String(),
                ];
            }
        }

        return [
            'orders_list' => $hasOrders
                ? $this->afterWatermark(Order::where('business_id', $biz)->where('status', 'Pending'), $seen['orders_list'] ?? null)->count()
                : 0,
            // Approximation: orders carry no "entered Processing" stamp,
            // so updated_at stands in for it — a Processing order edited
            // after the watermark re-surfaces the badge. Accepted: the
            // badge means "something changed here since you looked".
            'delivery_ready' => $hasOrders
                ? $this->afterWatermark(Order::where('business_id', $biz)->whereIn('status', ['Ready to Ship', 'Processing']), $seen['delivery_ready'] ?? null, 'updated_at')->count()
                : 0,
            'notifications_unread' => $hasNotifs
                ? AppNotification::visibleTo($user, $notifViewAsBiz)->whereNull('read_at')->count()
                : 0,
            'notifications_items' => $notifItems,
            'latest_inbound' => $latestInbound,
            // ONE shared definition (Inbox Phase 1): count of distinct
            // conversations that have unread customer messages (unread_count > 0).
            // Matches the Inbox "Unread" filter 1:1; 1 customer sending 10
            // messages still counts as 1 unread conversation.
            // Platform admin outside view-as-seller sees unread across ALL shops.
            'messages_inbox' => Schema::hasTable('conversations')
                ? ($adminAll
                    ? Conversation::where('unread_count', '>', 0)->count()
                    : ($biz ? Conversation::where('business_id', $biz)->where('unread_count', '>', 0)->count() : 0))
                : 0,
            'purchases_toreceive' => $biz && Schema::hasTable('purchases')
                ? $this->afterWatermark(
                    Purchase::where('business_id', $biz)
                        ->whereHas('items', fn ($q) => $q->whereRaw('qty_received + qty_damaged < qty_ordered')),
                    $seen['purchases_toreceive'] ?? null,
                )->count()
                : 0,
            'work_control' => $biz && Schema::hasTable('work_tasks')
                ? $this->afterWatermark(WorkTask::where('business_id', $biz)->whereIn('status', WorkTask::OPEN_STATUSES), $seen['work_control'] ?? null)->count()
                : 0,
            'callcenter_pending_payments' => $user?->is_platform_admin && Schema::hasTable('call_payments')
                ? \App\Models\CallPayment::where('status', 'pending')->count() : 0,
            'callcenter_new_leads' => $user?->is_platform_admin && Schema::hasTable('call_package_leads')
                ? \App\Models\CallPackageLead::where('status', 'new')->count() : 0,
            'sellers_pending' => $user?->is_platform_admin && Schema::hasTable('businesses')
                ? $this->afterWatermark(
                    Business::where('status', 'pending'),
                    $seen['sellers_pending'] ?? null,
                )->count()
                : 0,
            // Call Center: phones whose latest call went unanswered and
            // are still waiting for a call back (same rule as the
            // Missed Calls page). Computed from the newest 500 logs -
            // a badge count, not a report.
            // Platform admin outside any shop sees Missed Calls from
            // EVERY shop plus unmatched callers (same as the page) -
            // the badge used to require a shop, so it stayed 0 for
            // the admin while the page filled up (owner 2026-12-14).
            'callcenter_missed' => Schema::hasTable('call_logs') && ($biz || $user?->is_platform_admin)
                ? (function () use ($biz, $user) {
                    // Platform context, not "no shop": the admin now
                    // resolves his own shop for every other badge, and
                    // that must not shrink this one back to one shop
                    // (owner 2026-12-14 above). In view-as the viewed
                    // shop is not his own, so it reads that shop only.
                    $adminAll = $user?->is_platform_admin
                        && (! $biz || \App\Support\ShopContext::isAdminShop((int) $biz));
                    if (! $adminAll && $biz && Schema::hasTable('missed_callbacks') && Schema::hasTable('call_accounts')) {
                        if (! app(\App\Services\CallCenter\SetupStateService::class)->isComplete((int) $biz)) {
                            return 0;
                        }

                        return \App\Models\MissedCallback::where('business_id', $biz)->whereNull('result')->count();
                    }
                    $seenPhones = [];
                    $pending = 0;
                    $logs = CallLog::when(! $adminAll, fn ($q) => $q->where('business_id', $biz))
                        ->finished()->latest('created_at')->latest('id')->limit(500)
                        ->get(['business_id', 'phone', 'outcome']);
                    foreach ($logs as $l) {
                        $key = $l->business_id.':'.$l->phone;
                        if (isset($seenPhones[$key])) {
                            continue;
                        }
                        $seenPhones[$key] = true;
                        if (in_array($l->outcome, \App\Http\Controllers\CallCenterController::MISSED, true)) {
                            $pending++;
                        }
                    }
                    if ($adminAll && Schema::hasTable('pbx_unmatched_calls')) {
                        $pending += \App\Models\PbxUnmatchedCall::distinct()->count('phone');
                    }

                    return $pending;
                })()
                : 0,
        ];
    }

    /** Mark a watermarked key as seen "now" for this user; returns fresh counts. */
    public function markSeen(User $user, string $key, ?int $bizOverride = null): array
    {
        $maxId = match ($key) {
            'orders_list', 'delivery_ready' => Schema::hasTable('orders') ? (int) Order::max('id') : 0,
            'purchases_toreceive' => Schema::hasTable('purchases') ? (int) Purchase::max('id') : 0,
            'work_control' => Schema::hasTable('work_tasks') ? (int) WorkTask::max('id') : 0,
            'sellers_pending' => Schema::hasTable('businesses') ? (int) Business::max('id') : 0,
            default => 0,
        };

        SidebarSeen::updateOrCreate(
            ['user_id' => $user->id, 'key' => $key],
            ['business_id' => $user->business_id, 'seen_at' => now(), 'seen_id' => $maxId],
        );

        // The same shop the counts were read for, or clearing a badge
        // answered with another shop's (or no shop's) numbers.
        return $this->countsFor($user, $bizOverride);
    }
}
