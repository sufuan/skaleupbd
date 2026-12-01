<?php

namespace App\Services\Pbx;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Raises work for people. Every cap hit, disk warning and stuck call lands here.
 * One task per dedupe key per day, so a flood of events never floods Work Inbox.
 *
 * ASSUMPTION (verify): WorkInboxService::createManual() takes one array. If the real
 * signature differs, change the marked line. A failure here is logged and never
 * breaks a call.
 */
class PbxTasks
{
    public function raise(string $dedupeKey, string $title, string $body, ?int $businessId = null): bool
    {
        if (! Cache::add('pbx-task:'.$dedupeKey, 1, now()->endOfDay())) {
            return false;
        }

        Log::warning('PBX alert: '.$title, ['body' => $body, 'business_id' => $businessId]);

        try {
            // Integration fix (assistant, 2026-12-01): the real signature is
            // createManual(int $biz, User $actor, array $data) with a 'detail' key.
            // Platform-wide alerts (no business) have no shop inbox: the log line
            // above is their record. Shop alerts go to the shop's pool, recorded
            // against the shop's first user (its owner) as the creating actor.
            if ($businessId) {
                $actor = \App\Models\User::where('business_id', $businessId)->orderBy('id')->first();
                if ($actor) {
                    app(\App\Services\WorkInboxService::class)->createManual($businessId, $actor, [
                        'title' => $title,
                        'detail' => $body,
                        'priority' => 'urgent',
                        'assign' => 'pool',
                    ]);
                }
            }
        } catch (\Throwable $e) {
            Log::error('PBX task could not be created in Work Inbox: '.$e->getMessage(), ['title' => $title]);
        }

        return true;
    }

    public function notifyShop(int $businessId, string $dedupeKey, string $title, string $body, ?string $link = null): bool
    {
        if (! Cache::add('pbx-note:'.$businessId.':'.$dedupeKey, 1, now()->endOfDay())) {
            return false;
        }

        try {
            \App\Models\AppNotification::create([
                'business_id' => $businessId,
                'kind' => 'pbx',
                'title' => $title,
                'body' => $body,
                'link' => $link,
            ]);
        } catch (\Throwable $e) {
            Log::error('PBX notification failed: '.$e->getMessage(), ['title' => $title]);
        }

        return true;
    }
}
