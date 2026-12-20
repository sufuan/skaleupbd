<?php

namespace App\Services\CallCenter;

use App\Models\CallAccount;
use App\Models\CallStaff;
use App\Models\User;
use App\Services\Pbx\PbxSettings;
use App\Services\Pbx\SeatService;
use App\Services\SettingsService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Manages a shop's Call Center staff (selected from HRM `users` of the same shop).
 *
 * - Enforces the active package's `staff_limit` on the server under row lock.
 * - Enforces 11-digit `01...` phone format and blocks duplicate phone/user per shop.
 * - Soft-deletes removed staff so historical `call_evidence` and reports remain intact.
 */
class CallStaffService
{
    public function __construct(
        private readonly SetupStateService $setup,
        private readonly SettingsService $settings,
        private readonly PbxSettings $pbx,
        private readonly SeatService $seats,
    ) {}

    public function staffLimit(int $businessId): int
    {
        $account = CallAccount::where('business_id', $businessId)->first();

        return max(1, (int) ($account?->package?->staff_limit ?? 3));
    }

    /** @return array<int, array{id: int, user_id: int, name: string, phone: string}> */
    public function activeList(int $businessId): array
    {
        return CallStaff::with('user:id,name')
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->map(fn (CallStaff $s) => [
                'id' => $s->id,
                'user_id' => (int) $s->user_id,
                'name' => (string) ($s->user?->name ?? 'Staff #'.$s->user_id),
                'phone' => (string) $s->phone,
            ])->all();
    }

    /**
     * Active HRM users of this shop who are not currently in Call Center staff.
     *
     * @return array<int, array{id: int, name: string, role: string}>
     */
    public function hrmCandidates(int $businessId): array
    {
        $takenIds = CallStaff::where('business_id', $businessId)
            ->where('is_active', true)
            ->pluck('user_id')
            ->all();

        return User::where('business_id', $businessId)
            ->where('is_platform_admin', false)
            ->where(fn ($q) => $q->whereNull('staff_active')->orWhere('staff_active', true))
            ->when($takenIds !== [], fn ($q) => $q->whereNotIn('id', $takenIds))
            ->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(fn (User $u) => [
                'id' => (int) $u->id,
                'name' => (string) $u->name,
                'role' => (string) ($u->role ?? 'staff'),
            ])->all();
    }

    public function addStaff(int $businessId, int $userId, ?string $rawPhone, ?User $actor = null): CallStaff
    {
        $isAdmin = (bool) $actor?->isPlatformAdmin();
        if (! $isAdmin && ! $this->setup->isStepUnlocked($businessId, 3)) {
            throw new DomainException(__('Opens after the previous step'));
        }

        $phone = CallActor::normalizeBdMobile($rawPhone);
        if (! CallActor::isValidBdMobile($phone)) {
            throw ValidationException::withMessages(['phone' => __('Enter a valid 11 digit number')]);
        }

        // The admin may also add HIMSELF (his own shop has no HRM
        // users); everybody else must be an HRM user of this shop.
        $hrmUser = ($isAdmin && $userId === (int) $actor->id)
            ? $actor
            : User::where('business_id', $businessId)
                ->where('is_platform_admin', false)
                ->where(fn ($q) => $q->whereNull('staff_active')->orWhere('staff_active', true))
                ->find($userId);
        if (! $hrmUser) {
            throw ValidationException::withMessages(['user_id' => __('Pick a staff member from HRM')]);
        }

        $staff = DB::transaction(function () use ($businessId, $hrmUser, $phone, $isAdmin) {
            CallAccount::forBusiness($businessId);
            $account = CallAccount::where('business_id', $businessId)->lockForUpdate()->firstOrFail();
            $limit = max(1, (int) ($account->package?->staff_limit ?? 3));

            $activeCount = CallStaff::where('business_id', $businessId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->count();
            if (! $isAdmin && $activeCount >= $limit) {
                throw new DomainException(__('Staff limit reached. Upgrade your package for more.'));
            }

            $userExists = CallStaff::where('business_id', $businessId)
                ->where('user_id', $hrmUser->id)
                ->where('is_active', true)
                ->exists();
            if ($userExists) {
                throw ValidationException::withMessages(['user_id' => __('This staff member is already added.')]);
            }

            $phoneExists = CallStaff::where('business_id', $businessId)
                ->where('phone', $phone)
                ->where('is_active', true)
                ->exists();
            if ($phoneExists) {
                throw ValidationException::withMessages(['phone' => __('This phone number is already used by another staff member.')]);
            }

            $archived = CallStaff::withTrashed()
                ->where('business_id', $businessId)
                ->where('user_id', $hrmUser->id)
                ->latest('id')
                ->first();

            if ($archived) {
                if ($archived->trashed()) {
                    $archived->restore();
                }
                $archived->update(['phone' => $phone, 'is_active' => true]);

                return $archived->fresh();
            }

            return CallStaff::create([
                'business_id' => $businessId,
                'user_id' => $hrmUser->id,
                'phone' => $phone,
                'is_active' => true,
            ]);
        });

        // Keep the production engine's single seat aligned if unset so real browser calling works.
        if ($this->pbx->seatUserId($businessId) === null) {
            $this->settings->setLogged("pbx.{$businessId}.staff_id", (int) $hrmUser->id, $actor);
            try {
                $this->seats->ensure($businessId, (int) $hrmUser->id);
            } catch (\Throwable $e) {
                Log::warning('Seat sync on CallStaff add skipped: '.$e->getMessage());
            }
        }

        return $staff;
    }

    public function removeStaff(int $businessId, int $callStaffId, ?User $actor = null): void
    {
        $staff = CallStaff::where('business_id', $businessId)
            ->where('is_active', true)
            ->findOrFail($callStaffId);

        DB::transaction(function () use ($staff) {
            $staff->update(['is_active' => false]);
            $staff->delete();
        });

        if ($this->pbx->seatUserId($businessId) === (int) $staff->user_id) {
            $nextUserId = CallStaff::where('business_id', $businessId)->where('is_active', true)->orderBy('id')->value('user_id');
            $this->settings->setLogged("pbx.{$businessId}.staff_id", $nextUserId ? (int) $nextUserId : null, $actor);
            try {
                if ($nextUserId) {
                    $this->seats->ensure($businessId, (int) $nextUserId);
                } else {
                    $this->seats->remove($businessId);
                }
            } catch (\Throwable $e) {
                Log::warning('Seat sync on CallStaff remove skipped: '.$e->getMessage());
            }
        }
    }
}
