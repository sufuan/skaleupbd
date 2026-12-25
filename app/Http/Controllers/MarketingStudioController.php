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

    public function overview(Request $request): RedirectResponse
    {
        return redirect('/marketing/sms');
    }

    public function customers(Request $request): RedirectResponse
    {
        return redirect('/customers');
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
