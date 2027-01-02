<?php

namespace App\Services\Zernio;

use App\Models\AppNotification;
use App\Models\ChannelConnection;
use App\Services\Ai\SchemaGuard;
use App\Services\ZernioService;
use Illuminate\Support\Facades\Log;

/**
 * Enforces the owner's Zernio disconnect & deletion lifecycle rules:
 *
 * 1. Explicit seller Disconnect OR subscription end:
 *    - Marks channel_connections.status = 'disconnected'
 *    - Sets zernio_delete_after_at = now() + 7 days
 *    - Reconnecting before the 7-day deadline cancels deletion.
 *    - After 7 days, `zernio:delete-expired-accounts` calls DELETE /v1/accounts/{accountId}.
 *
 * 2. Event-driven disconnect (account.disconnected, account.error,
 *    account.restricted, token expiry):
 *    - NEVER sets zernio_delete_after_at and NEVER schedules deletion.
 *    - Marks status = 'disconnected' + last_error, notifies seller, and shows
 *      the reconnect banner in Settings and Inbox.
 */
class ZernioDisconnectService
{
    public const DELETE_GRACE_DAYS = 7;

    /**
     * Seller explicitly clicks Disconnect for their own shop.
     * Optional $platform ('facebook', 'tiktok', 'instagram') ensures disconnecting
     * one channel never accidentally disconnects another channel on the same shop.
     *
     * @return array{ok: bool, count: int, delete_after_at: ?string}
     */
    public function disconnectBySeller(int $businessId, ?int $connectionId = null, ?int $actorId = null, ?string $platform = null): array
    {
        $query = ChannelConnection::where('business_id', $businessId)
            ->where('channel', ZernioService::CHANNEL);

        if ($connectionId !== null) {
            $query->where('id', $connectionId);
        }

        $connections = $query->get();
        if ($connectionId === null && $platform !== null && trim($platform) !== '') {
            $wanted = strtolower(trim($platform));
            $connections = $connections->filter(function (ChannelConnection $c) use ($wanted) {
                $p = strtolower((string) (($c->meta ?? [])['platform'] ?? 'facebook'));
                if ($wanted === 'facebook') {
                    return ! in_array($p, ['tiktok', 'instagram'], true);
                }

                return $p === $wanted;
            })->values();
        }
        if ($connections->isEmpty()) {
            return ['ok' => false, 'count' => 0, 'delete_after_at' => null];
        }

        $deleteAfter = now()->addDays(self::DELETE_GRACE_DAYS);
        $hasDisconnectedAt = SchemaGuard::hasColumn('channel_connections', 'disconnected_at');
        $hasDeleteAfter = SchemaGuard::hasColumn('channel_connections', 'zernio_delete_after_at');

        foreach ($connections as $conn) {
            $meta = (array) ($conn->meta ?? []);
            $meta['disconnect_reason'] = 'seller_requested';
            $conn->status = 'disconnected';
            if ($hasDisconnectedAt) {
                $conn->disconnected_at = now();
            }
            if ($hasDeleteAfter) {
                $conn->zernio_delete_after_at = $deleteAfter;
            }
            $conn->last_error = null;
            $conn->meta = $meta;
            $conn->save();

            Log::info('Zernio connection disconnected by seller (scheduled deletion in 7 days)', [
                'business_id' => $businessId,
                'connection_id' => $conn->id,
                'actor_id' => $actorId,
                'delete_after_at' => $deleteAfter->toIso8601String(),
            ]);
        }

        return [
            'ok' => true,
            'count' => $connections->count(),
            'delete_after_at' => $deleteAfter->toIso8601String(),
        ];
    }

    /**
     * Callable hook for future subscription-end wiring (intentionally NOT
     * wired into billing/points yet per Phase 2 instruction).
     */
    public function scheduleDisconnectForSubscriptionEnd(int $businessId, string $reason = 'subscription_ended'): int
    {
        $connections = ChannelConnection::where('business_id', $businessId)
            ->where('channel', ZernioService::CHANNEL)
            ->where('status', '!=', 'disconnected')
            ->get();

        $deleteAfter = now()->addDays(self::DELETE_GRACE_DAYS);
        $hasDisconnectedAt = SchemaGuard::hasColumn('channel_connections', 'disconnected_at');
        $hasDeleteAfter = SchemaGuard::hasColumn('channel_connections', 'zernio_delete_after_at');

        foreach ($connections as $conn) {
            $meta = (array) ($conn->meta ?? []);
            $meta['disconnect_reason'] = $reason;
            $conn->status = 'disconnected';
            if ($hasDisconnectedAt) {
                $conn->disconnected_at = now();
            }
            if ($hasDeleteAfter) {
                $conn->zernio_delete_after_at = $deleteAfter;
            }
            $conn->meta = $meta;
            $conn->save();

            Log::info('Zernio connection scheduled for 7-day deletion due to subscription end', [
                'business_id' => $businessId,
                'connection_id' => $conn->id,
                'reason' => $reason,
                'delete_after_at' => $deleteAfter->toIso8601String(),
            ]);
        }

        return $connections->count();
    }

    /**
     * Event-driven disconnect (token expiry / account.disconnected / account.error).
     * NEVER sets zernio_delete_after_at.
     */
    public function handleEventDrivenDisconnect(ChannelConnection $conn, string $eventType, string $reason): void
    {
        $meta = (array) ($conn->meta ?? []);
        $meta['disconnect_reason'] = $eventType;
        $conn->status = 'disconnected';
        if (SchemaGuard::hasColumn('channel_connections', 'disconnected_at')) {
            $conn->disconnected_at = $conn->disconnected_at ?? now();
        }
        $platform = strtolower((string) ($meta['platform'] ?? 'facebook'));
        $platformLabel = match ($platform) {
            'instagram' => 'Instagram',
            'tiktok' => 'TikTok',
            default => 'Facebook Page',
        };
        $conn->last_error = substr(trim($reason) !== '' ? trim($reason) : "{$platformLabel} token expired or disconnected. Please reconnect.", 0, 240);
        // Critical rule: event-driven disconnect NEVER schedules deletion.
        // Do not set zernio_delete_after_at here.
        $conn->meta = $meta;
        $conn->save();

        Log::warning('Zernio event-driven disconnect received (no deletion scheduled)', [
            'business_id' => (int) $conn->business_id,
            'connection_id' => $conn->id,
            'platform' => $platform,
            'event_type' => $eventType,
        ]);

        // Notify the seller (deduplicated to max once per hour per platform).
        $notifKind = $platform === 'facebook' ? 'zernio_reconnect_required' : "zernio_{$platform}_reconnect_required";
        $alreadyNotified = AppNotification::where('business_id', (int) $conn->business_id)
            ->where('kind', $notifKind)
            ->where('created_at', '>=', now()->subHour())
            ->exists();

        if (! $alreadyNotified) {
            $acctName = $conn->display_name ?: $platformLabel;
            AppNotification::create([
                'business_id' => (int) $conn->business_id,
                'kind' => $notifKind,
                'title' => "{$platformLabel} পুনরায় সংযোগ প্রয়োজন",
                'body' => "{$acctName}-এর {$platformLabel} সংযোগ বিচ্ছিন্ন হয়েছে। মেসেজ চালু রাখতে Settings -> Channels থেকে আবার Connect করুন।",
                'link' => '/settings?group=api&tab=channels',
            ]);
        }
    }
}
