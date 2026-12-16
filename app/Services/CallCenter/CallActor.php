<?php

namespace App\Services\CallCenter;

use App\Models\CallStaff;
use App\Models\User;
use App\Support\RouteRegistry;

/**
 * Resolves a user's Call Center role inside a seller business (Owner vs Staff)
 * and enforces strict tenant + role boundaries on the server.
 */
class CallActor
{
    public function isOwner(User $user, int $businessId): bool
    {
        if ($user->isPlatformAdmin()) {
            return true;
        }

        return $businessId > 0
            && (int) $user->business_id === $businessId
            && RouteRegistry::isOwnerLevel($user);
    }

    public function staffRecord(User $user, int $businessId): ?CallStaff
    {
        if ($businessId <= 0 || (int) $user->business_id !== $businessId) {
            return null;
        }

        return CallStaff::where('business_id', $businessId)
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->first();
    }

    /** True when the user belongs to this shop as a non-owner staff member. */
    public function isShopStaffUser(User $user, int $businessId): bool
    {
        return $businessId > 0
            && ! $user->isPlatformAdmin()
            && (int) $user->business_id === $businessId
            && ! RouteRegistry::isOwnerLevel($user)
            && $user->staff_active !== false;
    }

    /** True when the user is an active Call Center staff member (added in Step 3). */
    public function isActiveCallStaff(User $user, int $businessId): bool
    {
        return $this->isShopStaffUser($user, $businessId)
            && $this->staffRecord($user, $businessId) !== null;
    }

    /** Either the shop owner (or platform admin viewing shop) or an active CallStaff. */
    public function canWorkInCallCenter(User $user, int $businessId): bool
    {
        return $this->isOwner($user, $businessId) || $this->isActiveCallStaff($user, $businessId);
    }

    /** Normalize Bengali digits and dashes/spaces in a BD mobile number. */
    public static function normalizeBdMobile(?string $raw): string
    {
        $ascii = strtr(trim((string) $raw), [
            '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
            '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
            '-' => '', ' ' => '',
        ]);

        return $ascii;
    }

    public static function isValidBdMobile(string $phone): bool
    {
        return (bool) preg_match('/^01\d{9}$/', $phone);
    }
}
