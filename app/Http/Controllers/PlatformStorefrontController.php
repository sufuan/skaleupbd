<?php

namespace App\Http\Controllers;

use App\Models\Storefront;
use App\Models\StorefrontReport;
use App\Services\StorefrontService;
use App\Support\DhakaTime;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * M18 — platform admin: every storefront, takedown/restore, custom
 * domain activation (after the cPanel alias is added by hand), and the
 * "report this page" queue.
 */
class PlatformStorefrontController extends Controller
{
    public function __construct(private readonly StorefrontService $svc) {}

    private function guard(Request $request): void
    {
        abort_unless($request->user()?->is_platform_admin, 403);
    }

    public function index(Request $request): Response
    {
        $this->guard($request);
        $productCounts = \App\Models\Product::query()->selectRaw('business_id, count(*) as c')
            ->groupBy('business_id')->pluck('c', 'business_id');
        $owners = \App\Models\User::where('is_owner', true)->orderBy('id')->get(['business_id', 'name'])
            ->groupBy('business_id')->map(fn ($g) => $g->first()->name);
        $storefronts = Storefront::with(['business:id,name', 'domains'])
            ->whereHas('business', fn ($q) => $q->where('public_id', '!=', \App\Support\ShopContext::ADMIN_SHOP))
            ->withCount([
                'orders',
                'reports as open_reports_count' => fn ($q) => $q->where('status', 'open'),
            ])
            ->latest('id')->get()->map(function ($sf) use ($productCounts, $owners) {
            // The domain queue is about the domain WAITING to be added:
            // a verified second domain was invisible (and could never
            // be activated) while the primary still sat pending.
            $waiting = $sf->domains->sortBy('id')->firstWhere('status', 'verified');
            $domain = $waiting?->domain ?? $sf->custom_domain;
            $status = $waiting ? 'verified' : $sf->domain_status;

            return [
                'id' => $sf->id,
                'shop' => $sf->business?->name,
                'sellerName' => $owners[$sf->business_id] ?? null,
                'subdomain' => $sf->subdomain,
                'subdomainUrl' => $sf->subdomainUrl(),
                'customDomain' => $domain,
                // The admin design filters/badges 'pending'; the stored
                // word is pending_dns, so the Domain queue was always 0.
                'domainStatus' => $status === 'pending_dns' ? 'pending' : $status,
                'status' => $sf->status,
                'unpublishedReason' => $sf->unpublished_reason,
                'orders' => (int) ($sf->orders_count ?? 0),
                'products' => (int) ($productCounts[$sf->business_id] ?? 0),
                'createdAt' => DhakaTime::fmt($sf->created_at, 'd M Y'),
                'openReports' => (int) ($sf->open_reports_count ?? 0),
                'adminNote' => $sf->admin_note,
            ];
        })->all();
        $reports = StorefrontReport::with(['business:id,name', 'storefront:id,subdomain'])
            ->latest('id')->limit(100)->get()->map(fn ($r) => [
                'id' => $r->id,
                'shop' => $r->business?->name,
                'subdomain' => $r->storefront?->subdomain,
                'reason' => $r->reason,
                'contact' => $r->contact,
                'pageUrl' => $r->page_url,
                'status' => $r->status,
                'when' => DhakaTime::fmt($r->created_at, 'd M Y, h:i A'),
            ])->all();

        return Inertia::render('Platform/Storefronts', [
            'storefronts' => $storefronts,
            'reports' => $reports,
            'activeDomains' => $this->svc->activeDomainCount(),
            'domainCap' => $this->svc->domainCap(),
            'domainWarnAt' => $this->svc->domainWarnAt(),
        ]);
    }

    public function takedown(Request $request, Storefront $storefront)
    {
        $this->guard($request);
        $data = $request->validate(['note' => ['required', 'string', 'max:500']]);
        $storefront->status = 'taken_down';
        $storefront->admin_note = trim($data['note']);
        $storefront->save();
        $this->svc->forgetHostCache($storefront);

        return back()->with('success', __('Storefront taken down.'));
    }

    public function restore(Request $request, Storefront $storefront)
    {
        $this->guard($request);
        if ($storefront->status !== 'taken_down') {
            // Restore is the takedown undo only - on a live shop it
            // silently unpublished the seller.
            return back()->with('error', __('Only a taken-down storefront can be restored.'));
        }
        $storefront->status = 'draft';
        $storefront->admin_note = null;
        $storefront->save();
        $this->svc->forgetHostCache($storefront);

        return back()->with('success', __('Storefront restored as a draft. The seller can publish it again.'));
    }

    /** The cPanel alias exists now → the domain goes live (cap enforced). */
    public function markDomainAdded(Request $request, Storefront $storefront)
    {
        $this->guard($request);
        // The verified domain row the queue showed (earliest first),
        // which is not always the primary; legacy rows with no domain
        // table entry still activate off the mirror columns.
        $row = $storefront->domains()->where('status', 'verified')->orderBy('id')->first();
        if (! $row && $storefront->domain_status !== 'verified') {
            return back()->with('error', __('Only a verified domain can be activated.'));
        }
        if (! $this->svc->activationAllowed()) {
            return back()->with('error', __('The custom-domain cap (:cap) is reached. This seller goes on the waitlist.', ['cap' => $this->svc->domainCap()]));
        }
        if ($row) {
            $row->status = 'active';
            $row->added_at = now();
            $row->save();
            // Mirror follows the primary as always; when the primary
            // itself just went live this stamps the legacy columns too.
            $this->svc->syncDomainMirror($storefront);
            \Illuminate\Support\Facades\Cache::forget('sfhost:'.$row->domain);
            \Illuminate\Support\Facades\Cache::forget('sfhost:www.'.$row->domain);
        } else {
            $storefront->domain_status = 'active';
            $storefront->domain_added_at = now();
            $storefront->save();
        }
        $this->svc->forgetHostCache($storefront);

        return back()->with('success', __('Custom domain is now active.'));
    }

    public function resolveReport(Request $request, StorefrontReport $report)
    {
        $this->guard($request);
        $data = $request->validate([
            'status' => ['required', 'string', 'in:resolved,dismissed'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $report->status = $data['status'];
        $report->admin_note = $data['note'] ?? null;
        $report->save();

        return back()->with('success', __('Report :status.', ['status' => $data['status']]));
    }
}
