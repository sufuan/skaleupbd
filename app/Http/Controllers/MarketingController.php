<?php

namespace App\Http\Controllers;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\MessageTemplate;
use App\Models\SmsCampaign;
use App\Models\SmsLog;
use App\Models\SmsSavedAudience;
use App\Services\AttributionService;
use App\Services\AutomationService;
use App\Services\PhoneNormalizer;
use App\Services\Sms\SmsAttributionService;
use App\Services\Sms\SmsControlGroupService;
use App\Services\Sms\SmsOutboxEngine;
use App\Services\Sms\SmsWalletService;
use App\Services\SmsService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use App\Support\DhakaTime;
use RuntimeException;

class MarketingController extends Controller
{
    public function __construct(
        private readonly SmsService $sms,
        private readonly AutomationService $auto,
        private readonly AttributionService $attr,
    ) {}

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    // ---------- Automation + Templates ----------

    public function automation(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $cfg = $this->auto->config($biz);
        $flows = [];
        foreach (AutomationService::FLOWS as $key => $f) {
            $stats = $this->auto->flowStats($biz, $key);
            $audMap = [
                'winback' => 'dormant_60d',
                'post_return' => 'returned_before',
                'reminder' => 'unconfirmed_today',
            ];
            $audKey = $audMap[$key] ?? null;
            $sendableCount = null;
            if ($audKey) {
                $rawPhones = $this->sms->audiences($biz)[$audKey]['phones'] ?? [];
                $sendableCount = collect($rawPhones)->reject(fn ($p) => $this->sms->marketingSkipReason($biz, $p) !== null)->count();
            }
            $flows[] = [
                'key' => $key, 'group' => $f['group'], 'title' => $f['title'], 'when' => $f['when'],
                'body' => $this->auto->body($biz, $key),
                'enabled' => $key === 'winback' ? false : $cfg[$key]['enabled'],
                'timing' => $cfg[$key]['timing'],
                'suggestion_only' => $key === 'winback',
                'send_url' => $audKey ? '/marketing/sms?audience='.$audKey : null,
                'sendable_count' => $sendableCount,
                'sent_total' => $stats['sent_total'], 'sent_today' => $stats['sent_today'],
            ];
        }
        $templates = MessageTemplate::where('business_id', $biz)->orderBy('id')->get()
            ->map(fn ($t) => ['id' => $t->id, 'key' => $t->key, 'name' => $t->name, 'body' => $t->body,
                'standard' => in_array($t->key, AutomationService::TEMPLATE_KEYS, true) || in_array($t->key, ['offer'], true)]);

        // This page is about AUTOMATION — its strip must count automation
        // sends only. It counted every SMS (campaigns, order SMS, settings
        // tests), so the strip said "1 sent, ৳0" while every flow card
        // truthfully said "run 0 times".
        $month = collect($this->attr->report($biz, Carbon::now()->startOfMonth(), Carbon::now()->endOfDay()))
            ->where('type', 'automation');
        $sentMonth = SmsLog::where('business_id', $biz)->where('status', 'sent')->where('source_type', 'automation')
            ->whereBetween('created_at', [Carbon::now()->startOfMonth(), Carbon::now()])->get();

        return Inertia::render('Marketing/Automation', [
            'flows' => $flows,
            'templates' => $templates,
            'strip' => [
                'sent' => $sentMonth->count(),
                'cost' => round($sentMonth->sum('cost'), 2),
                'orders' => $month->sum('orders'),
                'sales' => round($month->sum('sales'), 2),
            ],
        ]);
    }

    public function saveFlow(Request $request, string $key): RedirectResponse
    {
        abort_unless(isset(AutomationService::FLOWS[$key]), 404);
        $biz = $this->biz($request);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'timing' => ['nullable', 'array'],
            'timing.*' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);
        $cfg = $this->auto->config($biz);
        $cfg[$key]['enabled'] = $data['enabled'];
        foreach (AutomationService::FLOWS[$key]['timing'] as $tk => $default) {
            if (isset($data['timing'][$tk])) {
                $cfg[$key]['timing'][$tk] = (int) $data['timing'][$tk];
            }
        }
        $this->auto->saveConfig($biz, $cfg);

        return back()->with('success', __('Automation saved'));
    }

    public function storeTemplate(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:1000'],
        ]);
        MessageTemplate::create(['business_id' => $biz, 'key' => 'tpl-'.Str::lower(Str::random(8)),
            'name' => $data['name'], 'body' => $data['body']]);

        return back()->with('success', __('Template added'));
    }

    public function updateTemplate(Request $request, MessageTemplate $template): RedirectResponse
    {
        abort_unless((int) $template->business_id === $this->biz($request), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:1000'],
        ]);
        $template->update($data);

        return back()->with('success', __('Template saved'));
    }

    public function deleteTemplate(Request $request, MessageTemplate $template): RedirectResponse
    {
        abort_unless((int) $template->business_id === $this->biz($request), 403);
        abort_if(in_array($template->key, AutomationService::TEMPLATE_KEYS, true), 422, 'Flow templates cannot be deleted');
        $template->delete();

        return back()->with('success', __('Template deleted'));
    }

    // ---------- SMS Marketing ----------

    public function sms(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $wallet = app(SmsWalletService::class);
        $channelMode = $this->sms->channelMode($biz);
        $audiences = [];
        foreach ($this->sms->audiences($biz) as $key => $a) {
            // Sendable = the phones a send would really reach right now:
            // the do-not-send list AND the frequency caps, through the
            // same check the sender itself applies (SmsService::
            // marketingSkipReason) - never a second, looser count.
            $sendable = collect($a['phones'])->reject(fn ($p) => $this->sms->marketingSkipReason($biz, $p) !== null)->count();
            $audiences[] = ['key' => $key, 'label' => $a['label'], 'count' => count($a['phones']), 'sendable' => $sendable];
        }
        $templates = MessageTemplate::where('business_id', $biz)->orderBy('id')->get(['id', 'name', 'body']);

        $campaigns = SmsCampaign::where('business_id', $biz)->latest()->limit(20)->get();
        $attrRows = $campaigns->isEmpty() ? collect()
            : collect($this->attr->report($biz, $campaigns->min('created_at') ?? Carbon::now(), Carbon::now()->endOfDay()))
                ->where('type', 'campaign')->keyBy('key');
        $campaignRows = $campaigns->map(function ($c) use ($attrRows) {
            $a = $attrRows->get((string) $c->id);

            return [
                'id' => $c->id,
                'name' => $c->name,
                'audience_label' => $c->audience_label,
                'mode' => $c->mode ?? 'own',
                'recipients' => $c->recipients,
                'sent_count' => (int) ($c->sent_count ?? $c->recipients),
                'failed_count' => (int) ($c->failed_count ?? 0),
                'unknown_count' => (int) ($c->unknown_count ?? 0),
                'skipped_optout' => (int) ($c->skipped_optout ?? 0),
                'skipped_cap' => (int) ($c->skipped_cap ?? 0),
                'skipped_invalid' => (int) ($c->skipped_invalid ?? 0),
                'total_cost' => (float) $c->total_cost,
                'status' => $c->status,
                'orders' => $a['orders'] ?? 0,
                'sales' => $a['sales'] ?? 0.0,
                'profit' => $a['profit'] ?? 0.0,
                'date' => DhakaTime::fmt($c->created_at, 'd M'),
            ];
        });

        $lastMonth = SmsLog::where('business_id', $biz)->where('created_at', '>=', Carbon::now()->subDays(30))
            ->where('source_type', '!=', 'test')->get();
        $sentOk = $lastMonth->where('status', 'sent')->count();
        $attempts = $lastMonth->whereIn('status', ['sent', 'failed'])->count();

        $coupons = \Illuminate\Support\Facades\Schema::hasTable('coupons')
            ? Coupon::where('business_id', $biz)->where('active', true)->orderBy('code')->get()
                ->filter(fn ($c) => $c->isCurrentlyActive())
                ->map(fn ($c) => ['id' => $c->id, 'code' => $c->code, 'discount_label' => $c->discountLabel()])
                ->values()->all()
            : [];
        $savedAudiences = \Illuminate\Support\Facades\Schema::hasTable('sms_saved_audiences')
            ? SmsSavedAudience::where('business_id', $biz)->latest('id')->get(['id', 'name', 'filters_json'])
            : [];

        $optOuts = \App\Models\SmsDoNotSend::where('business_id', $biz)->latest('id')->get()
            ->map(fn ($o) => [
                'id' => $o->id,
                'phone' => PhoneNormalizer::to880((string) $o->phone) ?: (string) $o->phone,
                'reason' => $o->reason ?? '',
                'created_at' => $o->created_at ? DhakaTime::fmt($o->created_at, 'd M Y') : '',
            ])->all();

        $selectedAud = (string) $request->query('audience', '');
        if ($selectedAud !== '' && ! collect($audiences)->contains(fn ($a) => $a['key'] === $selectedAud)) {
            $selectedAud = '';
        }

        return Inertia::render('Marketing/Sms', [
            'balance' => $this->sms->balance($biz),
            'rate' => $this->sms->rate($biz),
            'channel_mode' => $channelMode,
            'platform_rate_configured' => $wallet->isPlatformRateConfigured(),
            'wallet_summary' => $wallet->summary($biz),
            'success_rate' => $attempts > 0 ? (int) round($sentOk / $attempts * 100) : null,
            'audiences' => $audiences,
            'selected_audience' => $selectedAud,
            'dnd_count' => count($optOuts),
            'opt_outs' => $optOuts,
            'templates' => $templates,
            'coupons' => $coupons,
            'saved_audiences' => $savedAudiences,
            'campaigns' => $campaignRows,
        ]);
    }

    /**
     * Build rich recipient rows (phone, name, customer_id) for an audience key.
     *
     * @param  string[]  $phones
     * @return array<int, array{phone: string, name: string, customer_id: ?int}>
     */
    private function enrichRecipients(int $biz, array $phones): array
    {
        $allVariants = [];
        foreach ($phones as $p) {
            foreach (PhoneNormalizer::variants($p) as $v) {
                $allVariants[] = $v;
            }
        }
        $customers = Customer::where('business_id', $biz)
            ->when($allVariants !== [], fn ($q) => $q->whereIn('phone', array_unique($allVariants)))
            ->get(['id', 'phone', 'name']);

        $byPhone880 = [];
        foreach ($customers as $c) {
            $k = PhoneNormalizer::to880($c->phone);
            if ($k !== '' && ! isset($byPhone880[$k])) {
                $byPhone880[$k] = $c;
            }
        }

        $out = [];
        foreach ($phones as $p) {
            $k = PhoneNormalizer::to880($p);
            $c = $byPhone880[$k] ?? null;
            $out[] = [
                'phone' => (string) $p,
                'name' => trim((string) ($c?->name ?? '')) ?: 'Customer',
                'customer_id' => $c?->id,
            ];
        }

        return $out;
    }

    /** Live exact server-side estimate (145 GSM-7 / 70-67 Unicode after per-recipient {name} substitution). */
    public function estimate(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'audience_key' => ['required', 'string'],
            'message' => ['nullable', 'string', 'max:1000'],
            'coupon' => ['nullable', 'string', 'max:40'],
        ]);
        $audiences = $this->sms->audiences($biz);
        abort_unless(isset($audiences[$data['audience_key']]), 422);

        $body = (string) ($data['message'] ?? '');
        $globalVars = [];
        if (! empty($data['coupon'])) {
            $globalVars['coupon'] = strtoupper(trim($data['coupon']));
            $couponModel = \Illuminate\Support\Facades\Schema::hasTable('coupons')
                ? Coupon::where('business_id', $biz)->where('code', $globalVars['coupon'])->first()
                : null;
            if ($couponModel) {
                $globalVars['discount'] = $couponModel->discountLabel();
            }
            if (! str_contains($body, $globalVars['coupon']) && ! str_contains($body, '{coupon}')) {
                $body .= ' Code: '.$globalVars['coupon'];
            }
        }

        $recipients = $this->enrichRecipients($biz, $audiences[$data['audience_key']]['phones']);
        $est = app(SmsOutboxEngine::class)->estimate($biz, $recipients, $body, $globalVars);

        return response()->json($est);
    }

    public function sendCampaign(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'audience_key' => ['required', 'string'],
            'message' => ['required', 'string', 'max:1000'],
            'coupon' => ['nullable', 'string', 'max:40'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'control_enabled' => ['nullable', 'boolean'],
            'control_pct' => ['nullable', 'integer', 'min:5', 'max:30'],
        ]);
        $audiences = $this->sms->audiences($biz);
        abort_unless(isset($audiences[$data['audience_key']]), 422);
        $audience = $audiences[$data['audience_key']];

        $body = $data['message'];
        $globalVars = [];
        if (! empty($data['coupon'])) {
            $code = strtoupper(trim($data['coupon']));
            $globalVars['coupon'] = $code;
            $couponModel = \Illuminate\Support\Facades\Schema::hasTable('coupons')
                ? Coupon::where('business_id', $biz)->where('code', $code)->first()
                : null;
            if ($couponModel) {
                $globalVars['discount'] = $couponModel->discountLabel();
            }
            $body = $this->auto->fill($body, $globalVars);
            $data['coupon'] = $code;
        }
        if (! empty($data['coupon']) && ! str_contains($body, $data['coupon'])) {
            $body .= ' Code: '.$data['coupon'];
        }
        // Allow per-recipient {name}; reject any other unfilled placeholder.
        $checkBody = str_replace('{name}', '', $body);
        if (preg_match_all('/\{[a-z_]+\}/', $checkBody, $mm) && $mm[0]) {
            return back()->with('error', __('The campaign was not sent - the message still has unfilled placeholders (:placeholders). Remove them or fill them in first.', ['placeholders' => implode(', ', array_unique($mm[0]))]));
        }

        // Idempotency guard against accidental double-submit on the Send button.
        if (! empty($data['idempotency_key'])) {
            $existing = SmsCampaign::where('business_id', $biz)
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();
            if ($existing) {
                return back()->with('success', __('This campaign has already been queued.'));
            }
        }

        $name = Str::limit(trim(preg_replace('/\s+/', ' ', $data['message'])), 42, '…');
        $campaign = SmsCampaign::create([
            'business_id' => $biz,
            'name' => $name,
            'audience_key' => $data['audience_key'],
            'audience_label' => $audience['label'],
            'message' => $body,
            'coupon' => $data['coupon'] ?? null,
            'parts' => $this->sms->parts($body),
            'status' => 'queued',
            'sent_by' => $request->user()->id,
            'idempotency_key' => $data['idempotency_key'] ?? null,
        ]);

        $recipients = $this->enrichRecipients($biz, $audience['phones']);
        $controlEnabled = (bool) ($data['control_enabled'] ?? false);
        $controlPct = (int) ($data['control_pct'] ?? 10);
        $controlSplit = app(SmsControlGroupService::class)->split(
            $biz,
            $campaign,
            $recipients,
            $controlEnabled,
            $controlPct,
            app(SmsAttributionService::class)->windowDays($biz),
        );
        $sendRecipients = $controlSplit['send_recipients'];
        $controlPhones = $controlSplit['control_phones'];

        $engine = app(SmsOutboxEngine::class);

        try {
            $res = $engine->launchCampaign(
                $biz,
                $campaign,
                $sendRecipients,
                $body,
                $globalVars,
                $request->user(),
                runSync: count($sendRecipients) <= 10,
                controlPhones: $controlPhones,
            );
        } catch (RuntimeException $e) {
            $campaign->update(['status' => 'not_sent', 'completed_at' => now()]);

            return back()->with('error', $e->getMessage());
        }

        if ($res['queued'] === 0) {
            return back()->with('error', empty($audience['phones'])
                ? __('No SMS could be sent - this audience has no customers with a phone number right now.')
                : __('No SMS could be sent - every recipient was stopped by the do-not-send list or the daily/weekly SMS limit.'));
        }

        $campaign->refresh();
        if (in_array($campaign->status, ['queued', 'sending'], true)) {
            return back()->with('success', __('Campaign queued for :count people. It will send in safe batches.', ['count' => $res['queued']]));
        }

        if ((int) $campaign->sent_count === 0) {
            return back()->with('error', __('Campaign finished but no SMS could be delivered. Check your SMS settings.'));
        }

        return back()->with('success', __('Campaign sent - :sent SMS delivered, cost :cost', [
            'sent' => (int) $campaign->sent_count,
            'cost' => '৳'.number_format((float) $campaign->total_cost, 2),
        ]));
    }

    public function pauseCampaign(Request $request, SmsCampaign $campaign): RedirectResponse
    {
        abort_unless((int) $campaign->business_id === $this->biz($request), 403);
        app(SmsOutboxEngine::class)->pauseCampaign($campaign);

        return back()->with('success', __('Campaign paused'));
    }

    public function resumeCampaign(Request $request, SmsCampaign $campaign): RedirectResponse
    {
        abort_unless((int) $campaign->business_id === $this->biz($request), 403);
        app(SmsOutboxEngine::class)->resumeCampaign($campaign);

        return back()->with('success', __('Campaign resumed'));
    }

    public function cancelCampaign(Request $request, SmsCampaign $campaign): RedirectResponse
    {
        abort_unless((int) $campaign->business_id === $this->biz($request), 403);
        $refundPaisa = app(SmsOutboxEngine::class)->cancelCampaign($campaign);

        return back()->with('success', $refundPaisa > 0
            ? __('Campaign cancelled. :amount refunded to your SMS balance.', ['amount' => '৳'.number_format($refundPaisa / 100, 2)])
            : __('Campaign cancelled.'));
    }

    // ---------- SMS Report ----------

    public function report(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $preset = $request->query('preset', 'month');
        // Windows are Dhaka calendar days (the seller's days), converted
        // to UTC instants for the stored timestamps — the old code used
        // UTC days, so "today" was yesterday until 6 AM Dhaka time.
        $todayDhaka = Carbon::now('Asia/Dhaka');
        $toDate = $todayDhaka->toDateString();
        $fromDate = match ($preset) {
            'today' => $toDate,
            '7d' => $todayDhaka->copy()->subDays(6)->toDateString(),
            'custom' => $request->query('from') ?: $todayDhaka->copy()->startOfMonth()->toDateString(),
            default => $todayDhaka->copy()->startOfMonth()->toDateString(),
        };
        if ($preset === 'custom' && $request->query('to')) {
            $toDate = (string) $request->query('to');
        }
        [$from] = \App\Support\DhakaTime::dayBoundsUtc($fromDate);
        [, $to] = \App\Support\DhakaTime::dayBoundsUtc($toDate);
        $rows = $this->attr->report($biz, $from, $to);
        $hasCompleteCost = collect($rows)->every(fn ($r) => (bool) ($r['has_complete_cost'] ?? true));
        $totalSales = round(collect($rows)->sum('sales'), 2);
        $totalCost = round(collect($rows)->sum('sms_cost'), 2);

        return Inertia::render('Marketing/Report', [
            'rows' => $rows,
            'totals' => [
                'sent' => collect($rows)->sum('sent'),
                'orders' => collect($rows)->sum('orders'),
                'pending_orders' => collect($rows)->sum('pending_orders'),
                'cancelled_returned_orders' => collect($rows)->sum('cancelled_returned_orders'),
                'sales' => $totalSales,
                'sms_cost' => $totalCost,
                'sales_minus_sms' => round($totalSales - $totalCost, 2),
                'has_complete_cost' => $hasCompleteCost,
                'profit' => $hasCompleteCost ? round(collect($rows)->sum('profit'), 2) : null,
            ],
            'window_days' => $this->attr->windowDays($biz),
            'preset' => $preset,
            'from' => $fromDate, 'to' => $toDate,
        ]);
    }

    public function saveWindow(Request $request): RedirectResponse
    {
        $data = $request->validate(['days' => ['required', 'integer', 'min:1', 'max:90']]);
        $biz = $this->biz($request);
        $this->sms->setSetting($biz, 'attribution_days', (int) $data['days']);
        app(SmsAttributionService::class)->recomputeBusiness($biz);

        return back()->with('success', __('Report rule saved'));
    }
}
