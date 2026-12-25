<?php

namespace App\Http\Controllers;

use App\Models\Coupon;
use App\Models\Customer;
use App\Models\Order;
use App\Models\SmsCampaign;
use App\Models\SmsDoNotSend;
use App\Models\SmsLog;
use App\Models\SmsOutbox;
use App\Models\SmsSavedAudience;
use App\Services\PhoneNormalizer;
use App\Services\Sms\SmsAttributionService;
use App\Services\Sms\SmsWalletService;
use App\Services\SmsService;
use App\Support\CsvSafe;
use App\Support\DhakaTime;
use App\Support\ShopContext;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 5-Section Marketing Studio controller (Marketing M12 Step 4):
 * - Overview (/marketing/overview)
 * - Customers, Segments & Opt-out CRUD (/marketing/customers)
 * - Real Coupons CRUD (/marketing/coupons)
 * - Saved Audience Filters CRUD (/marketing/audiences)
 * - Formula-safe CSV/Excel Report Export (/marketing/report/export)
 */
class MarketingStudioController extends Controller
{
    public function __construct(
        private readonly SmsService $sms,
        private readonly SmsAttributionService $attr,
        private readonly SmsWalletService $wallet,
    ) {}

    private function biz(Request $request): int
    {
        return ShopContext::id($request);
    }

    public function overview(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        [$from] = DhakaTime::dayBoundsUtc(Carbon::now('Asia/Dhaka')->startOfMonth()->toDateString());
        [, $to] = DhakaTime::dayBoundsUtc(DhakaTime::today());

        $reportRows = $this->attr->report($biz, $from, $to);
        $sent = (int) collect($reportRows)->sum('sent');
        $deliveredOrders = (int) collect($reportRows)->sum('orders');
        $deliveredSales = round((float) collect($reportRows)->sum('sales'), 2);
        $smsCost = round((float) collect($reportRows)->sum('sms_cost'), 2);
        $hasCompleteCost = collect($reportRows)->every(fn ($r) => (bool) ($r['has_complete_cost'] ?? true));
        $profit = $hasCompleteCost ? round((float) collect($reportRows)->sum('profit'), 2) : null;

        $recentCampaigns = SmsCampaign::where('business_id', $biz)
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'status' => $c->status,
                'is_draft' => (bool) ($c->is_draft ?? false),
                'mode' => $c->mode ?? 'own',
                'recipients' => (int) ($c->sent_count ?? $c->recipients),
                'total_cost' => (float) $c->total_cost,
                'date' => DhakaTime::fmt($c->created_at, 'd M'),
            ]);

        return Inertia::render('Marketing/Overview', [
            'kpis' => [
                'sent_month' => $sent,
                'delivered_orders' => $deliveredOrders,
                'delivered_sales' => $deliveredSales,
                'sms_cost' => $smsCost,
                'sales_minus_sms' => round($deliveredSales - $smsCost, 2),
                'has_complete_cost' => $hasCompleteCost,
                'profit' => $profit,
                'wallet_balance' => round($this->wallet->availablePaisa($biz) / 100, 2),
                'channel_mode' => $this->sms->channelMode($biz),
                'dnd_count' => $this->sms->doNotSendCount($biz),
                'active_coupons' => Schema::hasTable('coupons')
                    ? Coupon::where('business_id', $biz)->where('active', true)->count()
                    : 0,
            ],
            'recent_campaigns' => $recentCampaigns,
        ]);
    }

    public function customers(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $segment = (string) $request->query('segment', 'all');
        $q = trim((string) $request->query('q', ''));

        $allCustomers = Customer::where('business_id', $biz)
            ->select(['id', 'name', 'phone', 'district', 'loyalty_points', 'created_at'])
            ->get();

        $orderStats = Order::where('business_id', $biz)
            ->selectRaw("
                customer_phone,
                COUNT(*) as total_orders,
                SUM(CASE WHEN status = 'Delivered' THEN 1 ELSE 0 END) as delivered_orders,
                SUM(CASE WHEN status = 'Returned' THEN 1 ELSE 0 END) as returned_orders,
                SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END) as pending_orders,
                SUM(CASE WHEN status = 'Delivered' THEN grand_total ELSE 0 END) as total_spent,
                MAX(created_at) as last_order_at
            ")
            ->whereNotIn('status', ['Cancelled'])
            ->groupBy('customer_phone')
            ->get();

        $statsBy880 = [];
        foreach ($orderStats as $os) {
            $k = PhoneNormalizer::to880((string) $os->customer_phone);
            if ($k === '') {
                continue;
            }
            if (! isset($statsBy880[$k])) {
                $statsBy880[$k] = [
                    'total_orders' => 0,
                    'delivered_orders' => 0,
                    'returned_orders' => 0,
                    'pending_orders' => 0,
                    'total_spent' => 0.0,
                    'last_order_at' => null,
                ];
            }
            $statsBy880[$k]['total_orders'] += (int) $os->total_orders;
            $statsBy880[$k]['delivered_orders'] += (int) $os->delivered_orders;
            $statsBy880[$k]['returned_orders'] += (int) $os->returned_orders;
            $statsBy880[$k]['pending_orders'] += (int) $os->pending_orders;
            $statsBy880[$k]['total_spent'] += (float) $os->total_spent;
            $last = $os->last_order_at ? Carbon::parse($os->last_order_at) : null;
            if ($last && (! $statsBy880[$k]['last_order_at'] || $last->gt($statsBy880[$k]['last_order_at']))) {
                $statsBy880[$k]['last_order_at'] = $last;
            }
        }

        $optOuts = SmsDoNotSend::where('business_id', $biz)->latest('id')->get();
        $optOutPhones = [];
        foreach ($optOuts as $oo) {
            $optOutPhones[PhoneNormalizer::to880((string) $oo->phone)] = $oo->id;
        }

        $cut30 = Carbon::now()->subDays(30);
        $cut60 = Carbon::now()->subDays(60);

        $counts = [
            'all' => 0,
            'bought_30d' => 0,
            'vip' => 0,
            'repeat' => 0,
            'dormant_60d' => 0,
            'outside_dhaka' => 0,
            'returned_before' => 0,
            'opted_out' => count($optOuts),
        ];

        $rows = [];
        foreach ($allCustomers as $c) {
            $p880 = PhoneNormalizer::to880((string) $c->phone);
            if ($p880 === '') {
                continue;
            }
            $st = $statsBy880[$p880] ?? [
                'total_orders' => 0, 'delivered_orders' => 0, 'returned_orders' => 0,
                'pending_orders' => 0, 'total_spent' => 0.0, 'last_order_at' => null,
            ];
            $isOptOut = isset($optOutPhones[$p880]);
            $isVip = $st['total_spent'] >= 5000 || $st['delivered_orders'] >= 3;
            $isRepeat = $st['delivered_orders'] >= 2;
            $is30 = $st['last_order_at'] && $st['last_order_at']->gte($cut30);
            $isDormant = $st['last_order_at'] && $st['last_order_at']->lt($cut60);
            $isOutside = $c->district && mb_strtolower(trim($c->district)) !== 'dhaka';
            $hasReturn = $st['returned_orders'] > 0;

            $counts['all']++;
            if ($is30) $counts['bought_30d']++;
            if ($isVip) $counts['vip']++;
            if ($isRepeat) $counts['repeat']++;
            if ($isDormant) $counts['dormant_60d']++;
            if ($isOutside) $counts['outside_dhaka']++;
            if ($hasReturn) $counts['returned_before']++;

            $matchesSeg = match ($segment) {
                'bought_30d' => $is30,
                'vip' => $isVip,
                'repeat' => $isRepeat,
                'dormant_60d' => $isDormant,
                'outside_dhaka' => $isOutside,
                'returned_before' => $hasReturn,
                'opted_out' => $isOptOut,
                default => true,
            };
            if (! $matchesSeg) {
                continue;
            }
            if ($q !== '') {
                $needle = mb_strtolower($q);
                $hay = mb_strtolower(($c->name ?? '').' '.$p880.' '.PhoneNormalizer::normalize($p880).' '.($c->district ?? ''));
                if (! str_contains($hay, $needle)) {
                    continue;
                }
            }

            $rows[] = [
                'id' => $c->id,
                'name' => $c->name ?: 'Customer',
                'phone' => $p880,
                'district' => $c->district ?: '',
                'loyalty_points' => (int) ($c->loyalty_points ?? 0),
                'total_orders' => $st['total_orders'],
                'delivered_orders' => $st['delivered_orders'],
                'total_spent' => round($st['total_spent'], 2),
                'last_order_at' => $st['last_order_at'] ? DhakaTime::fmt($st['last_order_at'], 'd M Y') : '-',
                'is_opt_out' => $isOptOut,
                'opt_out_id' => $optOutPhones[$p880] ?? null,
            ];
        }

        usort($rows, fn ($a, $b) => $b['total_spent'] <=> $a['total_spent']);

        return Inertia::render('Marketing/Customers', [
            'segment' => $segment,
            'q' => $q,
            'counts' => $counts,
            'customers' => array_slice($rows, 0, 200),
            'opt_outs' => $optOuts->map(fn ($o) => [
                'id' => $o->id,
                'phone' => PhoneNormalizer::to880((string) $o->phone) ?: (string) $o->phone,
                'reason' => $o->reason ?? '',
                'created_at' => $o->created_at ? DhakaTime::fmt($o->created_at, 'd M Y') : '',
            ]),
        ]);
    }

    public function storeOptOut(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'phone' => ['required', 'string', 'max:30'],
            'reason' => ['nullable', 'string', 'max:180'],
        ]);
        if (! PhoneNormalizer::isValidBdMobile($data['phone'])) {
            return back()->with('error', __('Enter a valid Bangladesh mobile number (01... or 8801...).'));
        }
        $phone880 = PhoneNormalizer::to880($data['phone']);
        $exists = SmsDoNotSend::where('business_id', $biz)
            ->whereIn('phone', PhoneNormalizer::variants($phone880))
            ->exists();
        if (! $exists) {
            SmsDoNotSend::create([
                'business_id' => $biz,
                'phone' => $phone880,
                'reason' => $data['reason'] ?? 'Manual opt-out',
            ]);
        }

        return back()->with('success', __('Number added to Do Not Send list.'));
    }

    public function destroyOptOut(Request $request, SmsDoNotSend $optOut): RedirectResponse
    {
        abort_unless((int) $optOut->business_id === $this->biz($request), 403);
        $optOut->delete();

        return back()->with('success', __('Number removed from Do Not Send list.'));
    }

    // ---------- Real Coupons CRUD (replaces hardcoded FEST10 / RETURN50) ----------

    public function coupons(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $rows = Coupon::where('business_id', $biz)->latest('id')->get()->map(fn ($c) => [
            'id' => $c->id,
            'code' => $c->code,
            'type' => $c->type,
            'value' => (float) $c->value,
            'discount_label' => $c->discountLabel(),
            'min_order' => (float) $c->min_order,
            'max_uses' => $c->max_uses,
            'used_count' => (int) $c->used_count,
            'expires_at' => $c->expires_at ? $c->expires_at->toDateString() : '',
            'active' => (bool) $c->active,
            'description' => $c->description ?? '',
        ]);

        return Inertia::render('Marketing/Coupons', ['coupons' => $rows]);
    }

    public function storeCoupon(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/'],
            'type' => ['required', 'string', 'in:percent,fixed'],
            'value' => ['required', 'numeric', 'min:1', 'max:100000'],
            'min_order' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'max_uses' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'expires_at' => ['nullable', 'date'],
            'active' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:200'],
        ]);
        $code = strtoupper(trim($data['code']));
        if ($data['type'] === 'percent' && (float) $data['value'] > 100) {
            return back()->with('error', __('Percentage discount cannot exceed 100%.'));
        }
        if (Coupon::where('business_id', $biz)->where('code', $code)->exists()) {
            return back()->with('error', __('This coupon code already exists for your shop.'));
        }

        Coupon::create([
            'business_id' => $biz,
            'code' => $code,
            'type' => $data['type'],
            'value' => $data['value'],
            'min_order' => $data['min_order'] ?? 0,
            'max_uses' => $data['max_uses'] ?? null,
            'expires_at' => ! empty($data['expires_at']) ? Carbon::parse($data['expires_at'])->endOfDay() : null,
            'active' => (bool) ($data['active'] ?? true),
            'description' => $data['description'] ?? null,
        ]);

        return back()->with('success', __('Coupon created'));
    }

    public function updateCoupon(Request $request, Coupon $coupon): RedirectResponse
    {
        abort_unless((int) $coupon->business_id === $this->biz($request), 403);
        $data = $request->validate([
            'active' => ['sometimes', 'boolean'],
            'value' => ['sometimes', 'numeric', 'min:1', 'max:100000'],
            'min_order' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'max_uses' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'description' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);
        if (array_key_exists('expires_at', $data)) {
            $data['expires_at'] = $data['expires_at'] ? Carbon::parse($data['expires_at'])->endOfDay() : null;
        }
        $coupon->update($data);

        return back()->with('success', __('Coupon updated'));
    }

    public function destroyCoupon(Request $request, Coupon $coupon): RedirectResponse
    {
        abort_unless((int) $coupon->business_id === $this->biz($request), 403);
        $coupon->delete();

        return back()->with('success', __('Coupon deleted'));
    }

    // ---------- Saved Audience Filters ----------

    public function storeSavedAudience(Request $request): RedirectResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'audience_key' => ['required', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:180'],
        ]);

        SmsSavedAudience::create([
            'business_id' => $biz,
            'name' => $data['name'],
            'filters_json' => ['audience_key' => $data['audience_key'], 'note' => $data['note'] ?? ''],
        ]);

        return back()->with('success', __('Audience filter saved'));
    }

    public function destroySavedAudience(Request $request, SmsSavedAudience $audience): RedirectResponse
    {
        abort_unless((int) $audience->business_id === $this->biz($request), 403);
        $audience->delete();

        return back()->with('success', __('Saved filter removed'));
    }

    // ---------- Formula-safe CSV / Excel Export ----------

    public function exportReport(Request $request): StreamedResponse
    {
        $biz = $this->biz($request);
        $preset = (string) $request->query('preset', 'month');
        $todayDhaka = Carbon::now('Asia/Dhaka');
        $toDate = $todayDhaka->toDateString();
        $fromDate = match ($preset) {
            'today' => $toDate,
            '7d' => $todayDhaka->copy()->subDays(6)->toDateString(),
            'custom' => (string) ($request->query('from') ?: $todayDhaka->copy()->startOfMonth()->toDateString()),
            default => $todayDhaka->copy()->startOfMonth()->toDateString(),
        };
        if ($preset === 'custom' && $request->query('to')) {
            $toDate = (string) $request->query('to');
        }
        [$from] = DhakaTime::dayBoundsUtc($fromDate);
        [, $to] = DhakaTime::dayBoundsUtc($toDate);
        $rows = $this->attr->report($biz, $from, $to);

        $filename = "marketing-report-{$fromDate}-to-{$toDate}.csv";

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM for clean Bangla display in Microsoft Excel
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CsvSafe::row([
                'Source', 'Type', 'Sent', 'Delivered Orders', 'Pending Orders', 'Cancel/Return',
                'Delivered Sales (BDT)', 'SMS Cost (BDT)', 'Sales Minus SMS (BDT)', 'Profit (BDT)',
                'Cost Complete', 'Coupon Orders', 'Last-touch Orders',
            ]));
            foreach ($rows as $r) {
                fputcsv($out, CsvSafe::row([
                    $r['label'],
                    $r['type'],
                    (int) $r['sent'],
                    (int) $r['orders'],
                    (int) ($r['pending_orders'] ?? 0),
                    (int) ($r['cancelled_returned_orders'] ?? 0),
                    (float) $r['sales'],
                    (float) $r['sms_cost'],
                    (float) ($r['sales_minus_sms'] ?? 0),
                    $r['profit'] === null ? 'Cost missing' : (float) $r['profit'],
                    ($r['has_complete_cost'] ?? true) ? 'Yes' : 'No',
                    (int) ($r['coupon_orders'] ?? 0),
                    (int) ($r['last_touch_orders'] ?? 0),
                ]));
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
