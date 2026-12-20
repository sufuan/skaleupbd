<?php

namespace App\Services\CallCenter;

use App\Models\Business;
use App\Models\CallAccount;
use App\Models\CallAdminAuditLog;
use App\Models\CallEvidence;
use App\Models\CallMinutePack;
use App\Models\CallNumber;
use App\Models\CallPackage;
use App\Models\CallPackageLead;
use App\Models\CallPayment;
use App\Models\CallStaff;
use App\Models\Order;
use App\Services\Pbx\PbxSettings;
use App\Services\SettingsService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Platform-admin operations for the Call Center module.
 * Every mutation writes a CallAdminAuditLog row (prototype §11 texts).
 */
class CallAdminService
{
    public function __construct(
        private readonly CallConfigService $config,
        private readonly CallBalanceService $balance,
        private readonly CallPaymentService $payments,
        private readonly SetupStateService $setup,
        private readonly SettingsService $settings,
        private readonly PbxSettings $pbx,
    ) {}

    public function counts(): array
    {
        return [
            'pending' => CallPayment::where('status', CallPayment::PENDING)->count(),
            'leadsNew' => CallPackageLead::where('status', 'new')->count(),
        ];
    }

    // ------------------------------------------------------------- sellers

    /** All businesses with their call-center state, prototype §6 shape. */
    public function sellers(): array
    {
        $accounts = CallAccount::with(['package', 'number'])->get()->keyBy('business_id');
        $staffCounts = CallStaff::where('is_active', true)
            ->selectRaw('business_id, count(*) as c')->groupBy('business_id')->pluck('c', 'business_id');
        $requested = CallNumber::where('status', CallNumber::REQUESTED)
            ->whereNotNull('business_id')->get()->keyBy('business_id');
        $usage = $this->usageByBusiness(7);

        return Business::orderBy('name')->get()->map(function (Business $b) use ($accounts, $staffCounts, $requested, $usage) {
            $acc = $accounts->get($b->id);
            $pkg = $acc?->package;
            $minutes = $this->balance->minutes((int) $b->id);
            $ever = (bool) ($acc?->ever_had_minutes);
            $steps = $this->setupSteps((int) $b->id, $acc, (int) ($staffCounts[$b->id] ?? 0));
            $complete = ! in_array(false, $steps, true);
            $due = (bool) ($acc?->fee_overdue)
                || ($acc?->package_renews_at && $acc->package_renews_at->isPast() && $pkg !== null);
            $suspended = $acc?->suspended_at !== null;
            $req = $requested->get($b->id);

            $state = match (true) {
                $suspended => 'suspended',
                $due => 'due',
                $req !== null => 'awaiting',
                $pkg === null => 'not_started',
                ! $complete => 'setting_up',
                default => 'active',
            };

            return [
                'id' => (int) $b->id,
                'shop' => (string) $b->name,
                'owner' => (string) ($b->owner_name ?? ''),
                'phone' => (string) ($b->phone ?? ''),
                'package' => $pkg ? [
                    'id' => $pkg->id, 'name' => $pkg->name,
                    'price' => $pkg->price_monthly !== null ? (float) $pkg->price_monthly : null,
                    'staffLimit' => $pkg->staff_limit,
                ] : null,
                'mode' => $acc?->number_mode,
                'number' => $acc?->number?->number,
                'ext' => $acc?->number?->sip_extension,
                'requestedNumber' => $req?->number,
                'staff' => (int) ($staffCounts[$b->id] ?? 0),
                'minutes' => $minutes,
                'ever' => $ever,
                'setup' => $steps,
                'setupComplete' => $complete,
                'state' => $state,
                'late' => (int) ($acc?->late_minutes ?? $this->config->defaultLateMinutes()),
                'renewDays' => $acc?->package_renews_at
                    ? (int) now()->startOfDay()->diffInDays($acc->package_renews_at->copy()->startOfDay(), false)
                    : null,
                'due' => $due,
                'suspended' => $suspended,
                'usage' => $usage[$b->id] ?? ['calls' => 0, 'used' => 0, 'notCalled' => 0, 'latePct' => 0],
            ];
        })->all();
    }

    /** @return bool[] 5 setup steps (package, number, staff, minutes, test) */
    private function setupSteps(int $businessId, ?CallAccount $acc, int $staffCount): array
    {
        if ($acc === null) {
            return [false, false, $staffCount > 0, false, false];
        }
        $pendingPkg = CallPayment::where('business_id', $businessId)
            ->where('kind', 'package')->where('status', CallPayment::PENDING)->exists();

        return [
            $acc->call_package_id !== null && ! $pendingPkg,
            $acc->number_mode === 'shared' || ($acc->number_mode === 'own' && $acc->call_number_id !== null),
            $staffCount > 0,
            (bool) $acc->ever_had_minutes,
            (bool) $acc->test_call_passed,
        ];
    }

    public function adjustMinutes(int $businessId, int $minutes, string $reason, ?int $adminId): void
    {
        if ($minutes === 0) {
            throw ValidationException::withMessages(['minutes' => __('Enter a non-zero number')]);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('Add a reason')]);
        }
        $shop = $this->shopName($businessId);
        DB::transaction(function () use ($businessId, $minutes, $reason, $adminId, $shop) {
            $current = $this->balance->minutes($businessId);
            if ($current + $minutes < 0) {
                throw ValidationException::withMessages(['minutes' => __('Balance would go negative')]);
            }
            if ($minutes > 0) {
                $this->balance->creditMinutes($businessId, $minutes);
                CallAccount::forBusiness($businessId)->update(['ever_had_minutes' => true]);
            } else {
                $this->balance->debitMinutes($businessId, abs($minutes));
            }
            $sign = $minutes > 0 ? '+'.$minutes : (string) $minutes;
            CallAdminAuditLog::record($adminId, 'adjust_minutes', "{$shop}: {$sign} মিনিট (".trim($reason).')',
                ['business_id' => $businessId, 'minutes' => $minutes]);
        });
    }

    public function markFeeDue(int $businessId, ?int $adminId): void
    {
        $acc = CallAccount::forBusiness($businessId);
        $acc->update(['fee_overdue' => true, 'package_renews_at' => now()->subDay()]);
        CallAdminAuditLog::record($adminId, 'fee_due', $this->shopName($businessId).': ফি বকেয়া করা হয়েছে', ['business_id' => $businessId]);
    }

    public function markFeePaid(int $businessId, ?int $adminId): void
    {
        $acc = CallAccount::forBusiness($businessId);
        $acc->update(['fee_overdue' => false, 'package_renews_at' => now()->addDays(30)]);
        CallAdminAuditLog::record($adminId, 'fee_paid', $this->shopName($businessId).': ফি পরিশোধ করা হয়েছে', ['business_id' => $businessId]);
    }

    public function suspend(int $businessId, ?int $adminId): void
    {
        CallAccount::forBusiness($businessId)->update(['suspended_at' => now()]);
        CallAdminAuditLog::record($adminId, 'suspend', $this->shopName($businessId).' স্থগিত করা হয়েছে', ['business_id' => $businessId]);
    }

    public function activate(int $businessId, ?int $adminId): void
    {
        CallAccount::forBusiness($businessId)->update(['suspended_at' => null]);
        CallAdminAuditLog::record($adminId, 'activate', $this->shopName($businessId).' চালু করা হয়েছে', ['business_id' => $businessId]);
    }

    public function releaseNumber(int $businessId, ?int $adminId): void
    {
        DB::transaction(function () use ($businessId, $adminId) {
            $acc = CallAccount::where('business_id', $businessId)->lockForUpdate()->first();
            if (! $acc || $acc->call_number_id === null) {
                throw new DomainException(__('No own number assigned'));
            }
            $number = CallNumber::whereKey($acc->call_number_id)->lockForUpdate()->first();
            $numText = $number?->number ?? '';
            $number?->update([
                'status' => CallNumber::AVAILABLE, 'business_id' => null,
                'sip_extension' => null, 'requested_at' => null, 'assigned_at' => null,
            ]);
            $acc->update(['call_number_id' => null, 'number_mode' => null, 'test_call_passed' => false]);
            CallAdminAuditLog::record($adminId, 'release_number',
                $this->shopName($businessId)."-এর কাছ থেকে {$numText} ছাড়ানো হয়েছে",
                ['business_id' => $businessId, 'number' => $numText]);
        });
    }

    public function changePackage(int $businessId, int $packageId, ?int $adminId): void
    {
        $pkg = CallPackage::findOrFail($packageId);
        $staff = CallStaff::where('business_id', $businessId)->where('is_active', true)->count();
        if ($pkg->staff_limit !== null && $staff > $pkg->staff_limit) {
            throw ValidationException::withMessages([
                'package_id' => __('Seller has more staff than this package allows'),
            ]);
        }
        CallAccount::forBusiness($businessId)->update(['call_package_id' => $pkg->id]);
        CallAdminAuditLog::record($adminId, 'change_package',
            $this->shopName($businessId).'-এর প্যাকেজ বদলে '.$pkg->name,
            ['business_id' => $businessId, 'package_id' => $pkg->id]);
    }

    // ------------------------------------------------------------ payments

    public function payments(): array
    {
        $shops = Business::pluck('name', 'id');
        $owners = Business::pluck('owner_name', 'id');
        $trxCounts = CallPayment::selectRaw('trx_id, count(*) as c')->groupBy('trx_id')->pluck('c', 'trx_id');

        return CallPayment::orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')->limit(500)->get()
            ->map(function (CallPayment $p) use ($shops, $owners, $trxCounts) {
                $meta = $p->meta ?? [];
                $pkg = isset($meta['package_id']) ? CallPackage::find((int) $meta['package_id']) : null;
                $number = isset($meta['number_id']) ? CallNumber::find((int) $meta['number_id']) : null;

                return [
                    'id' => $p->id,
                    'businessId' => (int) $p->business_id,
                    'shop' => (string) ($shops[$p->business_id] ?? ('#'.$p->business_id)),
                    'owner' => (string) ($owners[$p->business_id] ?? ''),
                    'kind' => $p->kind,
                    'title' => (string) ($meta['title'] ?? $p->kind),
                    'amount' => (float) $p->amount,
                    'expected' => $p->status === CallPayment::PENDING ? $this->expectedAmount($p, $pkg, $number) : (float) $p->amount,
                    'method' => $p->method,
                    'from' => $p->from_number,
                    'trx' => $p->trx_id,
                    'agoMin' => (int) $p->created_at->diffInMinutes(now()),
                    'status' => $p->status,
                    'rejectReason' => $p->reject_reason,
                    'duplicate' => (int) ($trxCounts[$p->trx_id] ?? 0) > 1,
                    'meta' => [
                        'packageName' => $pkg?->name,
                        'staffLimit' => $pkg?->staff_limit,
                        'number' => $number?->number ?? ($meta['number'] ?? null),
                        'ext' => $number?->sip_extension,
                        'minutes' => isset($meta['minutes']) ? (int) $meta['minutes'] : null,
                    ],
                    'balanceMinutes' => $this->balance->minutes((int) $p->business_id),
                ];
            })->all();
    }

    private function expectedAmount(CallPayment $p, ?CallPackage $pkg, ?CallNumber $number): float
    {
        return match ($p->kind) {
            'package' => (float) ($pkg?->price_monthly ?? 0),
            'number' => (float) ($number?->fee ?? 0) + $this->config->installFee(),
            'minutes' => (int) (($p->meta ?? [])['minutes'] ?? 0) * $this->config->perMinuteRate(),
            'renewal' => (float) (CallAccount::where('business_id', $p->business_id)->first()?->package?->price_monthly ?? 0),
            default => (float) $p->amount,
        };
    }

    public function approve(int $paymentId, ?string $extension, int $bonusMinutes, ?int $adminId): void
    {
        $payment = CallPayment::findOrFail($paymentId);
        if ($payment->status !== CallPayment::PENDING) {
            throw new DomainException(__('Already handled'));
        }
        $approved = $this->payments->approvePayment($paymentId, $adminId, $extension, max(0, $bonusMinutes));
        $title = (string) (($approved->meta ?? [])['title'] ?? $approved->kind);
        CallAdminAuditLog::record($adminId, 'approve_payment',
            $this->shopName((int) $approved->business_id)."-এর পেমেন্ট অনুমোদন ({$title})",
            ['payment_id' => $approved->id, 'business_id' => (int) $approved->business_id, 'bonus_minutes' => max(0, $bonusMinutes)]);
    }

    public function reject(int $paymentId, string $reason, ?int $adminId): void
    {
        $payment = CallPayment::findOrFail($paymentId);
        if ($payment->status !== CallPayment::PENDING) {
            throw new DomainException(__('Already handled'));
        }
        $rejected = $this->payments->rejectPayment($paymentId, $reason, $adminId);
        $title = (string) (($rejected->meta ?? [])['title'] ?? $rejected->kind);
        CallAdminAuditLog::record($adminId, 'reject_payment',
            $this->shopName((int) $rejected->business_id)."-এর পেমেন্ট বাতিল ({$title}): ".trim($reason),
            ['payment_id' => $rejected->id, 'business_id' => (int) $rejected->business_id]);
    }

    // -------------------------------------------------------------- numbers

    public function numbers(): array
    {
        $shops = Business::pluck('name', 'id');
        $accounts = CallAccount::with('package')->get()->keyBy('business_id');

        return CallNumber::orderBy('number')->get()->map(fn (CallNumber $n) => [
            'id' => $n->id,
            'number' => $n->number,
            'provider' => $n->provider ?? '',
            'status' => $n->status,
            'shop' => $n->business_id ? (string) ($shops[$n->business_id] ?? '') : null,
            'packageName' => $n->business_id ? $accounts->get($n->business_id)?->package?->name : null,
            'ext' => $n->sip_extension,
            'sale' => (float) $n->fee,
            'cost' => (float) ($n->cost ?? 0),
            'host' => $n->sip_host ?? '',
            'username' => $n->sip_username ?? '',
            'hasPassword' => ! empty($n->getRawOriginal('sip_password')),
        ])->all();
    }

    public function saveNumber(array $data, ?int $numberId, ?int $adminId): CallNumber
    {
        return DB::transaction(function () use ($data, $numberId, $adminId) {
            $number = $numberId ? CallNumber::whereKey($numberId)->lockForUpdate()->firstOrFail() : new CallNumber;
            $number->fill([
                'number' => $data['number'],
                'provider' => $data['provider'],
                'sip_host' => $data['host'],
                'sip_username' => $data['username'],
                'cost' => $data['cost'],
                'fee' => $data['sale'],
            ]);
            if (! empty($data['password'])) {
                $number->sip_password = $data['password'];
            }
            if (! $number->exists) {
                $number->status = CallNumber::AVAILABLE;
                $number->acquired_at = now();
            }
            $number->save();
            CallAdminAuditLog::record($adminId, $numberId ? 'edit_number' : 'add_number',
                $numberId ? "নম্বর {$number->number} আপডেট" : "নম্বর {$number->number} স্টকে যোগ",
                ['number_id' => $number->id]);
            return $number;
        });
    }

    public function deleteNumber(int $numberId, ?int $adminId): void
    {
        DB::transaction(function () use ($numberId, $adminId) {
            $number = CallNumber::whereKey($numberId)->lockForUpdate()->firstOrFail();
            if ($number->status !== CallNumber::AVAILABLE) {
                throw new DomainException(__('Only an available number can be removed'));
            }
            $text = $number->number;
            $number->delete();
            CallAdminAuditLog::record($adminId, 'remove_number', "নম্বর {$text} সরানো হয়েছে", ['number' => $text]);
        });
    }

    // -------------------------------------------------------------- pricing

    public function updateSettings(array $data, ?int $adminId): void
    {
        $old = $this->config->adminSettings();
        $this->settings->set('callcenter.number_fee', max(0, (float) $data['numFee']), $adminId);
        $this->settings->set('callcenter.install_fee', max(0, (float) $data['install']), $adminId);
        $this->settings->set('callcenter.vat', max(0, (float) $data['vat']), $adminId);
        $this->settings->set('callcenter.min_recharge', max(0, (int) $data['minRech']), $adminId);
        $this->settings->set('callcenter.default_late_minutes', max(0, (int) $data['late']), $adminId);
        $this->settings->set('callcenter.pay.bkash', trim((string) $data['bkash']), $adminId);
        $this->settings->set('callcenter.pay.nagad', trim((string) $data['nagad']), $adminId);
        // Rate + shared number live in the engine settings (single source).
        $this->settings->set('autocall.rate', max(0.01, (float) $data['rate']), $adminId);
        $this->settings->set('pbx.trunk_number', trim((string) $data['shared']), $adminId);
        // Mirror live rate back into platform_settings.call_center_pricing so both screens agree.
        try {
            app(\App\Services\PlatformDynamicSettings::class)->save('call_center_pricing', [
                'rate_per_minute_bdt' => max(0.01, (float) $data['rate']),
            ], $adminId);
        } catch (\Throwable) {
            // Never break Call Center admin settings if platform_settings table is absent.
        }
        $new = $this->config->adminSettings();
        if ($old !== $new) {
            CallAdminAuditLog::record($adminId, 'update_settings', 'কল সেন্টার সেটিংস আপডেট',
                ['old' => $old, 'new' => $new]);
        }
    }

    public function updatePackage(int $id, array $data, ?int $adminId): void
    {
        $pkg = CallPackage::findOrFail($id);
        $old = ['price' => $pkg->price_monthly, 'staff' => $pkg->staff_limit, 'active' => (bool) $pkg->is_active];
        $pkg->update([
            'price_monthly' => $pkg->is_contact_only ? $pkg->price_monthly : max(0, (float) $data['price']),
            'staff_limit' => max(1, (int) $data['staffLimit']),
            'is_active' => (bool) $data['isActive'],
        ]);
        CallAdminAuditLog::record($adminId, 'update_package', "প্যাকেজ {$pkg->name} আপডেট",
            ['package_id' => $pkg->id, 'old' => $old,
             'new' => ['price' => $pkg->price_monthly, 'staff' => $pkg->staff_limit, 'active' => (bool) $pkg->is_active]]);
    }

    public function updatePack(int $id, array $data, ?int $adminId): void
    {
        DB::transaction(function () use ($id, $data, $adminId) {
            $pack = CallMinutePack::whereKey($id)->lockForUpdate()->firstOrFail();
            if (! empty($data['isFeatured'])) {
                CallMinutePack::whereKeyNot($id)->update(['is_featured' => false]);
            }
            $pack->update([
                'amount' => max(1, (float) $data['amount']),
                'is_featured' => (bool) $data['isFeatured'],
                'is_active' => (bool) $data['isActive'],
            ]);
            CallAdminAuditLog::record($adminId, 'update_pack', "মিনিট প্যাক {$pack->name} আপডেট",
                ['pack_id' => $pack->id, 'amount' => (float) $pack->amount]);
        });
    }

    // ---------------------------------------------------------------- leads

    public function leads(): array
    {
        $shops = Business::pluck('name', 'id');

        return CallPackageLead::orderByDesc('created_at')->limit(500)->get()->map(fn (CallPackageLead $l) => [
            'id' => $l->id,
            'name' => $l->name ?: (string) ($shops[$l->business_id] ?? ('#'.$l->business_id)),
            'phone' => $l->phone,
            'agoMin' => (int) $l->created_at->diffInMinutes(now()),
            'status' => $l->status,
            'note' => $l->note ?? '',
        ])->all();
    }

    public function leadStatus(int $id, string $status, ?int $adminId): void
    {
        $lead = CallPackageLead::findOrFail($id);
        $lead->update(['status' => $status]);
        $name = $lead->name ?: $this->shopName((int) $lead->business_id);
        CallAdminAuditLog::record($adminId, 'lead_status', "{$name}: যোগাযোগের অনুরোধ {$status}", ['lead_id' => $lead->id]);
    }

    public function leadNote(int $id, string $note): void
    {
        CallPackageLead::findOrFail($id)->update(['note' => mb_substr($note, 0, 1000)]);
    }

    // -------------------------------------------------------------- reports

    public function overview(): array
    {
        $sellers = $this->sellers();
        $approved = CallPayment::where('status', CallPayment::APPROVED)->get();
        $chart = [];
        for ($d = 6; $d >= 0; $d--) {
            $day = now()->subDays($d)->toDateString();
            $chart[] = [
                'daysAgo' => $d,
                'amount' => (float) $approved->filter(
                    fn ($p) => ($p->reviewed_at ?? $p->created_at)->toDateString() === $day
                )->sum('amount'),
            ];
        }
        $byKind = ['package' => 0.0, 'number' => 0.0, 'minutes' => 0.0, 'renewal' => 0.0];
        foreach ($approved as $p) {
            if (isset($byKind[$p->kind])) {
                $byKind[$p->kind] += (float) $p->amount;
            }
        }
        $numbers = CallNumber::all();
        $pending = CallPayment::where('status', CallPayment::PENDING)->orderBy('created_at')->get();
        $low = array_values(array_filter($sellers, fn ($s) => $s['ever'] && $s['minutes'] < 30));
        $due = array_values(array_filter($sellers, fn ($s) => $s['due']));

        return [
            'stats' => [
                'pending' => $pending->count(),
                'active' => count(array_filter($sellers, fn ($s) => $s['state'] === 'active')),
                'totalSellers' => count($sellers),
                'revenue7' => array_sum(array_column($chart, 'amount')),
                'minutesHeld' => array_sum(array_column($sellers, 'minutes')),
            ],
            'attention' => [
                'pending' => $pending->count(),
                'oldestAgoMin' => $pending->first() ? (int) $pending->first()->created_at->diffInMinutes(now()) : 0,
                'dueNames' => array_column($due, 'shop'),
                'low' => array_map(fn ($s) => ['name' => $s['shop'], 'minutes' => $s['minutes']], $low),
                'newLeads' => CallPackageLead::where('status', 'new')->count(),
                'availableNumbers' => $numbers->where('status', CallNumber::AVAILABLE)->count(),
            ],
            'chart' => $chart,
            'stock' => [
                'available' => $numbers->where('status', CallNumber::AVAILABLE)->count(),
                'requested' => $numbers->where('status', CallNumber::REQUESTED)->count(),
                'assigned' => $numbers->where('status', CallNumber::ASSIGNED)->count(),
                'profit' => (float) $numbers->where('status', CallNumber::ASSIGNED)
                    ->sum(fn ($n) => (float) $n->fee - (float) ($n->cost ?? 0)),
            ],
            'revenueByKind' => $byKind + ['total' => array_sum($byKind)],
        ];
    }

    public function usage(int $days): array
    {
        $usage = $this->usageByBusiness($days);
        $shops = Business::pluck('name', 'id');
        $owners = Business::pluck('owner_name', 'id');
        $rows = [];
        foreach ($usage as $biz => $u) {
            if ($u['calls'] <= 0) {
                continue;
            }
            $rows[] = [
                'shop' => (string) ($shops[$biz] ?? ('#'.$biz)),
                'owner' => (string) ($owners[$biz] ?? ''),
                'calls' => $u['calls'], 'used' => $u['used'],
                'notCalled' => $u['notCalled'], 'latePct' => $u['latePct'],
                'balance' => $this->balance->minutes((int) $biz),
            ];
        }
        usort($rows, fn ($a, $b) => $b['used'] <=> $a['used']);

        return [
            'range' => $days,
            'rows' => $rows,
            'stats' => [
                'calls' => array_sum(array_column($rows, 'calls')),
                'used' => array_sum(array_column($rows, 'used')),
                'notCalled' => array_sum(array_column($rows, 'notCalled')),
                'avgLate' => $rows ? (int) round(array_sum(array_column($rows, 'latePct')) / count($rows)) : 0,
            ],
        ];
    }

    /** Per-business usage from real evidence + orders in range. */
    private function usageByBusiness(int $days): array
    {
        $from = now()->subDays($days);
        $out = [];
        $evidence = CallEvidence::where('created_at', '>=', $from)
            ->selectRaw('business_id, count(*) as calls, sum(minutes_charged) as used')
            ->groupBy('business_id')->get();
        foreach ($evidence as $row) {
            $out[(int) $row->business_id] = [
                'calls' => (int) $row->calls, 'used' => (int) $row->used,
                'notCalled' => 0, 'latePct' => 0,
            ];
        }
        // Orders in range never called + late rate from order_call_state.
        if (\Illuminate\Support\Facades\Schema::hasTable('orders')) {
            $orders = Order::where('created_at', '>=', $from)
                ->selectRaw('business_id, count(*) as total')->groupBy('business_id')->pluck('total', 'business_id');
            $called = \App\Models\OrderCallState::where('created_at', '>=', $from)
                ->selectRaw('business_id, count(*) as total, sum(case when first_call_delay_minutes > 30 then 1 else 0 end) as late')
                ->groupBy('business_id')->get()->keyBy('business_id');
            foreach ($orders as $biz => $total) {
                $biz = (int) $biz;
                $out[$biz] ??= ['calls' => 0, 'used' => 0, 'notCalled' => 0, 'latePct' => 0];
                $calledCount = (int) ($called->get($biz)?->total ?? 0);
                $out[$biz]['notCalled'] = max(0, (int) $total - $calledCount);
                $out[$biz]['latePct'] = $calledCount > 0
                    ? (int) round(((int) ($called->get($biz)?->late ?? 0)) / $calledCount * 100) : 0;
            }
        }

        return $out;
    }

    public function audit(): array
    {
        $admins = \App\Models\User::pluck('name', 'id');

        return CallAdminAuditLog::orderByDesc('id')->limit(500)->get()->map(fn (CallAdminAuditLog $e) => [
            'id' => $e->id,
            'text' => $e->text,
            'who' => (string) ($admins[$e->admin_user_id] ?? 'অ্যাডমিন'),
            'agoMin' => $e->created_at ? (int) $e->created_at->diffInMinutes(now()) : 0,
        ])->all();
    }

    private function shopName(int $businessId): string
    {
        return (string) (Business::whereKey($businessId)->value('name') ?? ('#'.$businessId));
    }
}
