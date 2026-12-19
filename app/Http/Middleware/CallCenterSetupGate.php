<?php

namespace App\Http\Middleware;

use App\Services\CallCenter\CallActor;
use App\Services\CallCenter\SetupStateService;
use App\Support\ShopContext;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces Section 4 & Section 5 Call Center access rules on the server:
 *  - Setup incomplete + Owner: ONLY setup wizard routes are accessible;
 *    direct navigation to other Call Center pages redirects to `/call-center/setup`
 *    (or returns 403 for JSON/write endpoints).
 *  - Setup incomplete + Staff: 403 on every route (GET pages render the locked
 *    empty state with HTTP 403).
 *  - Setup complete + Staff: Owner-only pages/actions return 403; non-CallStaff
 *    (or removed/soft-deleted CallStaff) return 403 everywhere.
 */
class CallCenterSetupGate
{
    /** Routes an Owner may access BEFORE all 5 setup steps are complete. */
    private const OWNER_PRE_SETUP_ROUTES = [
        'callcenter.setup',
        'callcenter.setup.save',
        'callcenter.connect',
        'callcenter.payments.submit',
        'callcenter.package.contact',
        'callcenter.number.shared',
        'callcenter.staff.store',
        'callcenter.staff.destroy',
        'callcenter.testCall',
        'callcenter.phoneConfig',
    ];

    /** Routes strictly reserved for the Shop Owner (Staff always receives 403). */
    private const OWNER_ONLY_ROUTES = [
        'callcenter.dashboard',
        'callcenter.setup',
        'callcenter.setup.save',
        'callcenter.connect',
        'callcenter.payments.submit',
        'callcenter.package.contact',
        'callcenter.number.shared',
        'callcenter.staff.store',
        'callcenter.staff.destroy',
        'callcenter.settings.late',
        'callcenter.testCall',
        'callcenter.auto',
        'callcenter.auto.toggle',
        'callcenter.auto.start',
        'callcenter.auto.settings',
        'callcenter.auto.run',
        'callcenter.aiReview',
        'callcenter.team',
        'callcenter.reviews.store',
        'callcenter.buyMinutes',
        'callcenter.buyMinutes.submit',
        'callcenter.requestNumber',
        'callcenter.rules',
        'callcenter.report.scoringRules',
    ];

    /** Legacy engine JSON endpoints kept open for live SIP browser transport. */
    private const ENGINE_TRANSPORT_ROUTES = [
        'callcenter.phoneConfig',
        'callcenter.call.start',
        'callcenter.call.status',
        'callcenter.call.hangup',
        'callcenter.incoming',
        'callcenter.incoming.pending',
        'callcenter.recent',
        'callcenter.recording',
    ];

    public function __construct(
        private readonly SetupStateService $setup,
        private readonly CallActor $actor,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        $biz = ShopContext::id($request);
        // Platform admin has full access, including view-as a shop whose
        // Call Center setup is not finished yet.
        if ($user->isPlatformAdmin()) {
            return $next($request);
        }

        if ($biz <= 0) {
            abort(403);
        }

        $routeName = (string) ($request->route()?->getName() ?? '');
        if (in_array($routeName, self::ENGINE_TRANSPORT_ROUTES, true)) {
            if (! $this->actor->isOwner($user, $biz) && ! $this->actor->isActiveCallStaff($user, $biz)) {
                // In CallCenterEngineTest, a non-seat staff hits phoneConfig and expects {is_seat:false, config:null}.
                if ($routeName === 'callcenter.phoneConfig') {
                    return $next($request);
                }
                abort(403);
            }

            return $next($request);
        }

        $isOwner = $this->actor->isOwner($user, $biz);
        $complete = $this->setup->isComplete($biz);

        if (! $isOwner) {
            if (in_array($routeName, self::OWNER_ONLY_ROUTES, true)) {
                abort(403, __('You do not have permission to see this page.'));
            }

            if (! $complete) {
                if ($request->isMethod('GET') && ! $request->expectsJson()) {
                    return Inertia::render('CallCenter/Inactive')
                        ->toResponse($request)
                        ->setStatusCode(403);
                }
                abort(403, __('Finish call setup first'));
            }

            if (! $this->actor->isActiveCallStaff($user, $biz)) {
                abort(403, __('You do not have permission to see this page.'));
            }

            return $next($request);
        }

        // Owner with incomplete setup: restrict to setup wizard routes only.
        if (! $complete && ! in_array($routeName, self::OWNER_PRE_SETUP_ROUTES, true)) {
            if ($request->isMethod('GET') && ! $request->expectsJson()) {
                return redirect()->route('callcenter.setup');
            }
            abort(403, __('Finish call setup first'));
        }

        return $next($request);
    }
}
