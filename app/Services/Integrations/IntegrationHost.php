<?php

// Goes in: app/Services/Integrations/IntegrationHost.php (new file).
//
// THE ONLY FILE THAT TOUCHES EXISTING PLATFORM CODE I HAVE NOT SEEN. Four methods marked WIRE.
// Everything else in the integration layer calls these instead of reaching into the platform directly,
// so the integrator wires four small things once and every later stage reuses them.

namespace App\Services\Integrations;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class IntegrationHost
{
    /**
     * WIRED: the shop's current point balance, from the real wallet
     * (TokenService::balance - the same figure the billing pages show).
     * The owner's rule is literal: zero points means our services stop,
     * so this is the raw balance, not TokenService::canAfford() (which
     * compares against the dynamic points-per-order figure).
     */
    public function pointsAvailable(int $businessId): int
    {
        return app(\App\Services\TokenService::class)->balance($businessId);
    }

    /**
     * Zero points means the connection is suspended (the owner's
     * rule) - except the platform admin's own shop, which is outside
     * the points economy and never suspends (TokenService::pointsExempt).
     */
    public function hasPoints(int $businessId): bool
    {
        return app(\App\Services\TokenService::class)->pointsExempt($businessId)
            || $this->pointsAvailable($businessId) > 0;
    }

    /**
     * The one displayed connection status. 'paused' is a DERIVED
     * zero-points state, never a stored truth: disabled stays
     * disabled, zero points pauses everything else, and a row stored
     * as paused (old seed/data) is active again once points exist.
     */
    public function effectiveStatus(?string $stored, int $businessId): string
    {
        if ($stored === 'disabled') {
            return 'disabled';
        }
        if (! $this->hasPoints($businessId)) {
            return 'paused';
        }

        return $stored === 'paused' || ! $stored ? 'active' : $stored;
    }

    /**
     * The shop this request is about, resolved the same way every
     * other shop page resolves it (ShopContext): the seller's own
     * business, or — for a platform admin inside view-as-seller —
     * the viewed shop. Reading $user->business_id directly 403'd
     * every integration endpoint for the admin in view-as (he
     * belongs to no shop), including /storefront/connect, whose
     * Woo state comes through WooConnectController::show().
     * The id never comes from the request, so one shop can never
     * reach another shop's connection through these endpoints.
     */
    public function currentBusinessId(Request $request): int
    {
        $id = \App\Support\ShopContext::id($request);
        abort_if($id <= 0, 403);

        return $id;
    }

    /** The shop's public id (the "businessId" shown on the Connect page). Assumes businesses.public_id. */
    public function businessPublicId(int $businessId): string
    {
        return (string) (DB::table('businesses')->where('id', $businessId)->value('public_id') ?? '');
    }

    /**
     * WIRE 3: write to the existing audit log. Default writes a structured log line.
     * Never pass secrets, keys, or payload bodies in $meta.
     */
    public function audit(int $businessId, ?int $userId, string $action, array $meta = []): void
    {
        Log::info('integration.audit', ['business_id' => $businessId, 'user_id' => $userId, 'action' => $action] + $meta);
    }

    /**
     * WIRED: create a real Work Inbox task for the shop. WorkInboxService
     * requires a User actor, so the task is raised in the shop owner's
     * name (the shopOwner pattern) and assigned to them. If the shop has
     * no owner user at all, fall back to the log line rather than fail.
     */
    public function workInboxTask(int $businessId, string $title, string $body): void
    {
        $owner = \App\Models\User::shopOwner($businessId);

        if (! $owner) {
            Log::warning('integration.work_inbox', ['business_id' => $businessId, 'title' => $title]);

            return;
        }

        app(\App\Services\WorkInboxService::class)->createManual($businessId, $owner, [
            'title' => $title,
            'detail' => $body,
            'assign' => 'self',
        ]);
    }
}
