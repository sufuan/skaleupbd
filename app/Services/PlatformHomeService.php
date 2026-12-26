<?php

namespace App\Services;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Customer;
use App\Models\Order;
use App\Models\PointPack;
use App\Models\SellerPayment;
use App\Models\SellerSubscription;
use App\Models\TokenLedger;
use App\Support\DhakaTime;
use Carbon\Carbon;

/**
 * Platform Home (ধাপ ৩): the platform admin's dashboard face. ONE
 * home for the platform aggregates - PlatformController@dashboard
 * (/admin) and DashboardController@index (/dashboard in platform
 * context) both render exactly this data, so the two URLs can never
 * drift into different definitions.
 *
 * Every number is an aggregate over shops; none of them reads
 * end-customer records. Definitions (prep map section 2):
 *  - total sales = order grand_total summed with Cancelled excluded
 *    (the platform's existing sellerRow definition, NOT the shop
 *    dashboard's Delivered-only one);
 *  - package income (the PACKAGE INCOME / INCOME THIS MONTH cards) =
 *    package payments only, under the same definition as the seller
 *    detail purchase history: pack purchases, the one-time onboarding
 *    fee and their (negative) refunds. Free-form manual payments are
 *    recorded money, but they are not package income and never count
 *    on those cards;
 *  - points sold = token_ledger rows of kind "purchase" (credits,
 *    not money).
 * "Today" and "this month" figures use Dhaka calendar bounds, like
 * every other money figure in the app.
 */
class PlatformHomeService
{
    /**
     * Package payments only — the exact definition the seller detail
     * page's purchase history already uses (PlatformController@show):
     * pack purchases, the one-time onboarding fee, and their refunds.
     */
    private function packagePayments(): \Illuminate\Database\Eloquent\Builder
    {
        return SellerPayment::query()->where(fn ($q) => $q->where('note', 'like', '%pack purchase%')
            ->orWhere('note', 'like', 'Onboarding fee%')
            ->orWhere('note', 'like', 'Refund — %'));
    }

    /** Seller shop ids: every shop except the platform admin's own. */
    public static function sellerIds(): array
    {
        return Business::where('public_id', '!=', \App\Support\ShopContext::ADMIN_SHOP)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * The sellers page bucket for one row (redesign
     * classifySellerFilterBucket): approval first, so a pending or
     * suspended shop never reads Active just because a pack is live.
     * The Overview cards count these same buckets - one shop, one
     * bucket, on every admin screen.
     */
    public static function bucket(array $row): string
    {
        $approval = strtolower((string) ($row['approval_status'] ?? 'approved'));
        $status = strtolower((string) ($row['status'] ?? ''));
        if ($approval === 'pending') {
            return 'pending';
        }
        if ($approval === 'rejected' || $approval === 'suspended' || $status === 'suspended') {
            return 'suspended';
        }
        if ($status === 'expired' || $status === 'cancelled') {
            return 'expired';
        }

        return $status === 'active' ? 'active' : 'other';
    }

    private function currentSub(int $businessId): ?SellerSubscription
    {
        return SellerSubscription::where('business_id', $businessId)->with('package')
            ->orderByDesc('id')->first();
    }

    /**
     * Previously-rejected flag for the approval queue (Hunt Y4 F3):
     * a PENDING shop whose normalised mobile or owner email matches a
     * REJECTED shop is very likely the same seller re-registering -
     * the queue showed no link at all, so the admin decided blind.
     * Display only; the decision stays human.
     */
    private function previouslyRejected(Business $b): bool
    {
        if (($b->status ?? null) !== 'pending') {
            return false;
        }
        $settings = app(\App\Services\SettingsService::class);
        // A shop's contact mobile lives in its business.{id}.mobile
        // setting (that is where registration puts it); the profile
        // phone column is the fallback. Both are compared normalised.
        $contacts = function (Business $x) use ($settings): array {
            $phones = [];
            foreach ([$x->phone, $settings->get("business.{$x->id}.mobile")] as $p) {
                $n = \App\Services\PhoneNormalizer::normalize(is_string($p) ? $p : null);
                if ($n !== '') {
                    $phones[] = $n;
                }
            }

            return [strtolower(trim((string) $x->email)), $phones];
        };
        [$email, $phones] = $contacts($b);
        if ($email === '' && $phones === []) {
            return false;
        }
        foreach (Business::where('status', 'rejected')->where('id', '!=', $b->id)->get() as $r) {
            [$rEmail, $rPhones] = $contacts($r);
            if ($email !== '' && $rEmail === $email) {
                return true;
            }
            if (array_intersect($phones, $rPhones) !== []) {
                return true;
            }
        }

        return false;
    }

    /** One row of the per-shop health list (moved verbatim from PlatformController). */
    public function sellerRow(Business $b): array
    {
        $sub = $this->currentSub($b->id);
        $orders = Order::where('business_id', $b->id);
        $live = $sub && $sub->isLive();
        $wallet = BusinessWallet::where('business_id', $b->id)->first();

        // M19 truth: the points wallet decides the pack display. The
        // legacy subscription only fills the gap for a shop that has a
        // subscription but never bought points (pre-M19 records).
        $packName = $sub?->package?->name;
        $status = $sub ? ($live ? 'active' : ($sub->status === 'cancelled' ? 'cancelled' : 'expired')) : 'none';
        $expiresAt = $sub?->expires_at?->format('d M Y');
        $daysLeft = $sub ? (int) today()->diffInDays($sub->expires_at, false) : null;
        if ($wallet && $wallet->first_purchase_at) {
            $until = $wallet->cycle_end ?? $wallet->wallet_expires_at;
            $packName = $wallet->packName() ?? $packName;
            $status = ($until && $until->isPast()) ? 'expired' : 'active';
            $expiresAt = $until?->format('d M Y');
            $daysLeft = $until ? (int) today()->diffInDays($until, false) : null;
        }
        // Granted points (Hunt W W11): a shop the platform credited by
        // hand has a wallet with a usable balance but no pack purchase,
        // so neither branch above fires and the shop read "No package"
        // while actively trading. Active means: the shop can take
        // orders - a current pack (handled above) OR a positive points
        // balance.
        if ($status === 'none' && $wallet && (int) $wallet->balance > 0) {
            $status = 'active';
        }

        // The approval card's one-click credit (redesign
        // getRegistrationApprovalCredit): the OPEN first-purchase
        // claim's frozen snapshot, never the live pack row - editing
        // a pack after a seller registered must not change what the
        // card promises or what approval credits. Null once the shop
        // has bought anything (upgrades are not registration).
        $registration = null;
        if (! $wallet?->first_purchase_at) {
            $registration = \App\Models\SellerPaymentClaim::where('business_id', $b->id)
                ->where('kind', \App\Models\SellerPaymentClaim::KIND_PACK)
                ->whereIn('status', [\App\Models\SellerPaymentClaim::PENDING_PAYMENT, \App\Models\SellerPaymentClaim::PENDING_REVIEW])
                ->oldest('id')->first();
        }

        return [
            'id' => $b->id,
            'name' => $b->name,
            'public_id' => $b->public_id,
            'approval_status' => $b->status ?: 'approved',
            'previously_rejected' => $this->previouslyRejected($b),
            'status_note' => $b->status_note,
            'approved_at' => DhakaTime::fmt($b->approved_at, 'd M Y, h:i A'),
            'owner_name' => $b->owner_name,
            // Y1-F1: a self-registered seller's mobile lives in the
            // business.{id}.mobile setting (registration stores it
            // there); the profile phone column is only filled later.
            // Fall back to the setting so the platform can always
            // reach the seller - the same source the
            // previously-rejected flag above reads.
            'phone' => $b->phone ?: app(\App\Services\SettingsService::class)->get("business.{$b->id}.mobile"),
            'email' => $b->email,
            'address' => $b->address,
            'joined' => DhakaTime::fmt($b->created_at, 'd M Y'),
            'package' => $packName,
            'package_price' => $sub ? (float) $sub->amount : null,
            'status' => $status,
            'expires_at' => $expiresAt,
            'days_left' => $daysLeft,
            'paid_total' => (float) SellerPayment::where('business_id', $b->id)->sum('amount'),
            'token_balance' => $wallet ? (int) $wallet->balance : 0,
            'token_pack' => $wallet?->packName(),
            'token_until' => ($wallet?->cycle_end ?? $wallet?->wallet_expires_at)?->format('d M Y'),
            'orders' => (clone $orders)->count(),
            // Booked order value, cancelled excluded — deliberately NOT the
            // sellers' Delivered-only revenue, so the platform UI labels it
            // "Booked order value", never "Sales"/"Revenue" (one number, one
            // definition, one name). Delivered-only made every active seller
            // read ৳0 until parcels completed.
            'revenue' => (float) (clone $orders)->whereNotIn('status', ['Cancelled'])->sum('grand_total'),
            'customers' => Customer::where('business_id', $b->id)->count(),
            'registration_package' => $registration?->pack_name,
            'registration_package_id' => $registration?->pack_id ? (int) $registration->pack_id : null,
            'registration_credits' => $registration ? (int) $registration->pack_credits : null,
            'registration_price_bdt' => $registration ? (float) $registration->amount_bdt : null,
            'registration_validity_type' => $registration?->validity_type,
        ];
    }

    /** The full prop set for the Platform/Dashboard page. */
    public function dashboardData(): array
    {
        $sellers = Business::where('public_id', '!=', \App\Support\ShopContext::ADMIN_SHOP)->orderBy('name')->get()->map(fn ($b) => $this->sellerRow($b));
        // The admin's own shop (owner rule 2026-12-20) is outside every
        // platform figure: his orders, money rows and wallet are not a
        // seller, an income or a point sold, so the cards always agree
        // with the seller rows under them.
        $sellerIds = $sellers->pluck('id')->all();
        $payments = SellerPayment::with('business')->whereIn('business_id', $sellerIds)->latest('paid_at')->limit(10)->get();
        $bucket = fn (string $name) => $sellers->filter(fn ($r) => self::bucket($r) === $name);
        $expiring = $bucket('active')->filter(fn ($r) => $r['days_left'] !== null && $r['days_left'] <= 7)->values();

        // Dhaka calendar month bounds (the old whereYear/whereMonth on
        // stored UTC instants mis-bucketed the first six Dhaka hours
        // of each month - same warning as DashboardController@earnings).
        $monthStart = Carbon::now(DhakaTime::TZ)->startOfMonth()->utc();
        $monthEnd = Carbon::now(DhakaTime::TZ)->endOfMonth()->utc();
        $monthIncome = (float) $this->packagePayments()->whereIn('business_id', $sellerIds)->whereBetween('paid_at', [$monthStart, $monthEnd])->sum('amount');
        [$todayFrom, $todayTo] = DhakaTime::dayBoundsUtc(DhakaTime::today());

        $packCounts = $sellerIds !== []
            ? BusinessWallet::whereIn('business_id', $sellerIds)
                ->whereNotNull('pack_id')
                ->selectRaw('pack_id, COUNT(*) as cnt')
                ->groupBy('pack_id')
                ->pluck('cnt', 'pack_id')
            : collect();

        return [
            'stats' => [
                'sellers' => $sellers->count(),
                'active' => $bucket('active')->count(),
                'expired' => $bucket('expired')->count(),
                'suspended' => $bucket('suspended')->count(),
                'income_total' => (float) $this->packagePayments()->whereIn('business_id', $sellerIds)->sum('amount'),
                'income_month' => $monthIncome,
                'expiring_soon' => $expiring->count(),
                // ধাপ ৩ additions (prep map section 2, items 2-6).
                'pending_approvals' => $bucket('pending')->count(),
                'new_today' => Business::where('public_id', '!=', \App\Support\ShopContext::ADMIN_SHOP)->whereBetween('created_at', [$todayFrom, $todayTo])->count(),
                'orders_total' => Order::whereIn('business_id', $sellerIds)->count(),
                'sales_total' => (float) Order::whereIn('business_id', $sellerIds)->whereNotIn('status', ['Cancelled'])->sum('grand_total'),
                'points_sold' => (int) TokenLedger::whereIn('business_id', $sellerIds)->where('kind', 'purchase')->sum('amount'),
            ],
            'sellers' => $sellers->all(),
            'recentPayments' => $payments->map(fn ($p) => [
                'id' => $p->id, 'seller' => $p->business?->name, 'amount' => (float) $p->amount,
                'method' => $p->method, 'note' => $p->note, 'when' => DhakaTime::fmt($p->paid_at, 'd M Y, h:i A'),
            ])->all(),
            'topSellers' => $sellers->sortByDesc('revenue')->take(5)->values()->all(),
            'expiring' => $expiring->all(),
            'packages' => PointPack::where('is_active', true)->orderBy('sort')->get()->map(fn ($p) => [
                'name' => $p->name, 'price' => (float) $p->price_bdt,
                'sellers' => (int) ($packCounts[$p->id] ?? 0),
            ])->all(),
        ];
    }
}
