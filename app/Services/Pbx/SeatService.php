<?php

namespace App\Services\Pbx;

use App\Models\PbxSeat;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * The browser-phone seat. Exactly one per shop (the shop's calling staff member).
 * The seller never sees a SIP username or password: the app creates, rotates and
 * pushes them, and hands them only to the seat holder's own browser.
 */
class SeatService
{
    public function __construct(private readonly PbxSettings $s, private readonly BridgeClient $bridge)
    {
    }

    /** Make sure the seat exists for this user; a different holder means fresh credentials. */
    public function ensure(int $biz, int $userId): PbxSeat
    {
        $seat = PbxSeat::where('business_id', $biz)->first();

        if (! $seat) {
            $seat = new PbxSeat(['business_id' => $biz, 'user_id' => $userId, 'endpoint' => PbxSeat::endpointFor($biz)]);
            $seat->setPassword($this->newPassword());
            $seat->rotated_at = now();
            $seat->save();
            $this->trySync($seat);

            return $seat;
        }

        if ((int) $seat->user_id !== $userId) {
            return $this->rotate($biz, $userId);
        }

        return $seat;
    }

    /** New credentials (staff changed, or an admin forces it). The old password stops working at once. */
    public function rotate(int $biz, int $userId): PbxSeat
    {
        $seat = PbxSeat::where('business_id', $biz)->first()
            ?? new PbxSeat(['business_id' => $biz, 'endpoint' => PbxSeat::endpointFor($biz)]);

        $seat->user_id = $userId;
        $seat->setPassword($this->newPassword());
        $seat->rotated_at = now();
        $seat->synced_at = null;
        $seat->save();
        $this->trySync($seat);

        return $seat->fresh();
    }

    public function remove(int $biz): void
    {
        $seat = PbxSeat::where('business_id', $biz)->first();
        if (! $seat) {
            return;
        }
        try {
            $this->bridge->seat('delete', $seat->endpoint, null);
        } catch (BridgeError) {
            // The VPS reconciles its seat list on the next successful sync; the row is gone here either way.
        }
        $seat->delete();
    }

    public function trySync(PbxSeat $seat): bool
    {
        if (! $this->s->bridgeConfigured()) {
            return false;
        }
        try {
            $this->bridge->seat('upsert', $seat->endpoint, $seat->password());
            $seat->forceFill(['synced_at' => now()])->save();

            return true;
        } catch (BridgeError) {
            return false;
        }
    }

    /** Scheduler: push every seat the VPS has not acknowledged yet. */
    public function syncPending(): int
    {
        $n = 0;
        foreach (PbxSeat::whereNull('synced_at')->get() as $seat) {
            $n += $this->trySync($seat) ? 1 : 0;
        }

        return $n;
    }

    /** Everything the seat holder's browser needs to register. Never returned to anyone else. */
    public function phoneConfig(int $biz, User $user): array
    {
        $seat = $this->ensure($biz, (int) $user->id);
        $this->syncIfStale($seat);

        return [
            'wss_url' => $this->s->wssUrl(),
            'sip_domain' => $this->s->sipDomain(),
            'username' => $seat->endpoint,
            'password' => $seat->password(),
            'display_name' => (string) $user->name,
            'stun' => $this->s->stun(),
            'synced' => $seat->synced_at !== null,
        ];
    }

    /**
     * The shop's EXISTING seat config for a platform admin working
     * inside the shop through view-as-seller (owner rule 2026-12-10):
     * the admin registers his browser with the seat the shop already
     * has. Deliberately NOT ensure(): no creation, no rotation - the
     * real seat holder's credentials and registration never change
     * because the admin tested a call. Null when the shop has no
     * seat yet (the admin connects one first, like the owner would).
     */
    public function phoneConfigForShop(int $biz, string $displayName): ?array
    {
        $seat = PbxSeat::where('business_id', $biz)->first();
        if (! $seat) {
            return null;
        }
        $this->syncIfStale($seat);

        return [
            'wss_url' => $this->s->wssUrl(),
            'sip_domain' => $this->s->sipDomain(),
            'username' => $seat->endpoint,
            'password' => $seat->password(),
            'display_name' => $displayName,
            'stun' => $this->s->stun(),
            'synced' => $seat->synced_at !== null,
        ];
    }

    /** Self-heal: a seat the VPS never acknowledged (or acknowledged
     *  long ago, before a VPS rebuild) is re-pushed when its browser
     *  asks for config, so registration never fails on a missing
     *  endpoint. Throttled by the synced_at stamp itself. */
    private function syncIfStale(PbxSeat $seat): void
    {
        if ($seat->synced_at === null || $seat->synced_at->lt(now()->subHours(6))) {
            $this->trySync($seat);
            $seat->refresh();
        }
    }

    private function newPassword(): string
    {
        return Str::random(28); // letters and digits only: safe inside pjsip.conf
    }
}
