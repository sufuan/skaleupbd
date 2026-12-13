<?php

namespace App\Services;

use App\Models\Business;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Device Approvals login gate.
 *
 * Every successful password login records its device: the browser
 * carries a long-lived random device-id cookie (set on first login
 * when absent), and the row is keyed by sha256 of that id, so the
 * same browser is recognised across IP changes while the raw id
 * never sits in the database. User agent and IP are recorded on
 * every login for the owner's review list.
 *
 * Rules:
 *  - A platform admin is never blocked; his devices are approved.
 *  - The shop owner's FIRST device is auto-approved, so turning the
 *    switch on can never lock the owner out of his own shop.
 *  - While the shop does not require approval, new devices are
 *    approved on sight (and a pending one is promoted), so turning
 *    the switch on later does not block devices already in use.
 *    A rejected device stays rejected in the list, it just is not
 *    blocked while the switch is off.
 *  - While the shop requires approval, a pending or rejected device
 *    is blocked until the owner (or a platform admin in view-as)
 *    approves it in Settings -> Device Approvals.
 */
class DeviceApprovalService
{
    public const COOKIE = 'scalenow_device_id';

    /**
     * Record this login's device and decide whether it may enter.
     *
     * @return array{device: UserDevice, blocked: bool, message: ?string, cookie: ?Cookie}
     *         cookie is set when a fresh device id was issued and
     *         must ride on the response (success or blocked alike,
     *         or the next attempt would look like another device).
     */
    public function recordLogin(Request $request, User $user): array
    {
        $deviceId = (string) $request->cookie(self::COOKIE, '');
        $cookie = null;
        if (! preg_match('/^[A-Za-z0-9_-]{32,128}$/', $deviceId)) {
            $deviceId = Str::random(64);
            $cookie = cookie(self::COOKIE, $deviceId, 60 * 24 * 365 * 5, '/', null, $request->secure(), true, false, 'lax');
        }
        $hash = hash('sha256', $deviceId);

        $businessId = $user->isPlatformAdmin() ? null : ($user->business_id ? (int) $user->business_id : null);
        $require = $businessId !== null
            && (bool) Business::whereKey($businessId)->value('require_device_approval');
        $isOwner = $businessId !== null
            && ((bool) $user->is_owner || $user->role === 'admin');

        $device = UserDevice::where('user_id', $user->id)->where('device_hash', $hash)->first();
        $isFirstDevice = ! UserDevice::where('user_id', $user->id)->exists();

        if (! $device) {
            $autoApprove = $user->isPlatformAdmin() || ! $require || ($isOwner && $isFirstDevice);
            $device = UserDevice::create([
                'business_id' => $businessId,
                'user_id' => $user->id,
                'device_hash' => $hash,
                'status' => $autoApprove ? UserDevice::STATUS_APPROVED : UserDevice::STATUS_PENDING,
                'approved_at' => $autoApprove ? now() : null,
            ]);
        } elseif ($user->isPlatformAdmin() || (! $require && $device->status === UserDevice::STATUS_PENDING)) {
            // Platform devices are always approved; with the switch
            // off a waiting device is let in and marked approved.
            $device->status = UserDevice::STATUS_APPROVED;
            $device->approved_at ??= now();
        }

        $device->business_id = $businessId;
        $device->user_agent = Str::limit((string) $request->userAgent(), 500, '');
        $device->ip = $request->ip();
        $device->last_seen_at = now();
        $device->save();

        $blocked = $require && ! $user->isPlatformAdmin() && ! $device->isApproved();

        return [
            'device' => $device,
            'blocked' => $blocked,
            'message' => $blocked
                ? ($device->status === UserDevice::STATUS_REJECTED
                    ? __('This device was rejected by the shop admin, so it cannot sign in. Please contact the shop owner.')
                    : __('This is a new device. It is waiting for approval from the shop admin - once approved, sign in again from this device.'))
                : null,
            'cookie' => $cookie,
        ];
    }

    public function requiredFor(?int $businessId): bool
    {
        return $businessId !== null && $businessId > 0
            && (bool) Business::whereKey($businessId)->value('require_device_approval');
    }
}
