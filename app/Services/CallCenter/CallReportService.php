<?php

namespace App\Services\CallCenter;

use App\Models\CallAccount;
use App\Models\CallEvidence;
use App\Models\MissedCallback;
use App\Models\Order;
use App\Models\OrderCallState;
use App\Models\User;
use App\Support\DhakaTime;

/**
 * Queries and aggregates Dashboard, Order Calls list, History, Missed Callbacks
 * and Staff/My Reports with strict seller (`business_id`) and role (`isOwner` vs self) scoping.
 */
class CallReportService
{
    /** Order statuses shown in the Call Center order queue (plus any order already confirmed in order_call_state). */
    public const QUEUE_ORDER_STATUSES = ['Pending', 'Processing'];

    public function __construct(
        private readonly CallActor $actor,
        private readonly CallBalanceService $balance,
        private readonly OrderCallService $orderCalls,
    ) {}

    /**
     * Eligible orders for the Order Calls screen & Dashboard counters.
     *
     * @return array<int, array<string, mixed>>
     */
    public function orderCallRows(int $businessId, User $viewer): array
    {
        $isOwner = $this->actor->isOwner($viewer, $businessId);
        $account = CallAccount::forBusiness($businessId);

        $confirmedOrderIds = OrderCallState::where('business_id', $businessId)
            ->where('state', 'done')
            ->latest('confirmed_at')
            ->limit(100)
            ->pluck('order_id')
            ->all();

        $orders = Order::where('business_id', $businessId)
            ->where(function ($q) use ($confirmedOrderIds) {
                $q->whereIn('status', self::QUEUE_ORDER_STATUSES);
                if ($confirmedOrderIds !== []) {
                    $q->orWhereIn('id', $confirmedOrderIds);
                }
            })
            ->latest('id')
            ->limit(150)
            ->get();

        if ($orders->isEmpty()) {
            return [];
        }

        $states = OrderCallState::where('business_id', $businessId)
            ->whereIn('order_id', $orders->pluck('id'))
            ->get()
            ->keyBy('order_id');

        $claimerIds = $states->pluck('claimed_by_user_id')->filter()->unique()->all();
        $claimers = $claimerIds !== []
            ? User::whereIn('id', $claimerIds)->pluck('name', 'id')
            : collect();

        $now = now();
        $rows = [];
        foreach ($orders as $order) {
            /** @var OrderCallState|null $state */
            $state = $states->get($order->id);
            $info = $this->orderCalls->orderInfo($account, $order, $state, $now);

            // Staff never see orders escalated to "With owner".
            if (! $isOwner && $info['state'] === 'owner') {
                continue;
            }

            $claimedById = $info['claimed_by_user_id'];
            $claimedByName = $claimedById ? (string) ($claimers[$claimedById] ?? '') : null;
            $lockedByOther = ! $isOwner && $claimedById !== null && $claimedById !== (int) $viewer->id;
            $claimedBySelf = $claimedById !== null && $claimedById === (int) $viewer->id;

            $rows[] = [
                'id' => (int) $order->id,
                'invoice' => (string) ($order->invoice_no ?: '#'.$order->id),
                'customer_name' => (string) ($order->customer_name ?: __('Unknown')),
                'customer_phone' => (string) ($order->customer_phone ?? ''),
                'source' => (string) ($order->source ?: 'WEB'),
                'created_at_iso' => $order->created_at?->toIso8601String(),
                'age_minutes' => $info['age_minutes'],
                'first_call_delay' => $info['first_call_delay'],
                'tries' => $info['tries'],
                'state' => $info['state'],
                'category' => $info['category'],
                'tone' => $info['tone'],
                'late' => $info['late'],
                'claimed_by_user_id' => $claimedById,
                'claimed_by_name' => $claimedByName ?: null,
                'claimed_by_self' => $claimedBySelf,
                'locked_by_other' => $lockedByOther,
            ];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    public function dashboardData(int $businessId, User $owner): array
    {
        [$dayStart, $dayEnd] = DhakaTime::dayBoundsUtc(DhakaTime::today());

        $todayRows = CallEvidence::where('business_id', $businessId)
            ->whereBetween('started_at', [$dayStart, $dayEnd])
            ->get();

        $callsToday = $todayRows->count();
        $answeredToday = $todayRows->where('status', 'answered')->count();
        $confirmedToday = OrderCallState::where('business_id', $businessId)
            ->where('state', 'done')
            ->whereBetween('confirmed_at', [$dayStart, $dayEnd])
            ->count();

        $allOrders = $this->orderCallRows($businessId, $owner);
        $nocallCount = count(array_filter($allOrders, fn (array $r) => $r['category'] === 'nocall'));
        $lateCount = count(array_filter($allOrders, fn (array $r) => $r['late'] && $r['state'] !== 'done'));
        $ownerCount = count(array_filter($allOrders, fn (array $r) => $r['state'] === 'owner'));

        $hours = [];
        if ($callsToday > 0) {
            $byHour = [];
            foreach ($todayRows as $ev) {
                $h = (int) (DhakaTime::fmt($ev->started_at, 'G') ?? now(DhakaTime::TZ)->format('G'));
                $byHour[$h] = ($byHour[$h] ?? 0) + 1;
            }
            $counts = [];
            for ($h = 8; $h <= 21; $h++) {
                $counts[$h] = $byHour[$h] ?? 0;
            }
            $max = max($counts);
            for ($h = 8; $h <= 21; $h++) {
                $hours[] = [
                    'hour' => $h,
                    'label' => $h > 12 ? $h - 12 : $h,
                    'count' => $counts[$h],
                    'peak' => $max > 0 && $counts[$h] === $max,
                ];
            }
        }

        $missed = $this->missedCallbackRows($businessId);
        $minutes = $this->balance->minutes($businessId);

        return [
            'stats' => [
                'calls_today' => $callsToday,
                'answered_pct' => $callsToday > 0 ? (int) round($answeredToday / $callsToday * 100) : null,
                'confirmed_today' => $confirmedToday,
                'not_called' => $nocallCount,
                'late' => $lateCount,
                'with_owner' => $ownerCount,
                'minutes' => $minutes,
                'low_balance' => ! $owner->isPlatformAdmin() && $minutes < 30,
                'callbacks_due' => count($missed),
            ],
            'hours' => $hours,
            'callbacks_preview' => array_slice($missed, 0, 2),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function missedCallbackRows(int $businessId): array
    {
        $items = MissedCallback::where('business_id', $businessId)
            ->whereNull('result')
            ->orderByDesc('last_missed_at')
            ->orderByDesc('id')
            ->get();

        if ($items->isEmpty()) {
            return [];
        }

        $orderIds = $items->pluck('order_id')->filter()->unique()->all();
        $orders = $orderIds !== []
            ? Order::where('business_id', $businessId)->whereIn('id', $orderIds)->pluck('invoice_no', 'id')
            : collect();

        $now = now();

        return $items->map(function (MissedCallback $m) use ($orders, $now) {
            $at = $m->last_missed_at ?? $m->created_at ?? $now;

            return [
                'id' => (int) $m->id,
                'name' => (string) ($m->name ?: __('Unknown caller')),
                'phone' => (string) $m->customer_phone,
                'tries' => (int) $m->tries,
                'ago_minutes' => max(0, (int) floor($at->diffInSeconds($now, false) / 60)),
                'last_missed_iso' => $at->toIso8601String(),
                'order_id' => $m->order_id ? (int) $m->order_id : null,
                'invoice' => $m->order_id && isset($orders[$m->order_id]) ? (string) $orders[$m->order_id] : '',
            ];
        })->all();
    }

    /** @return array<string, mixed> */
    public function staffReport(int $businessId, User $viewer): array
    {
        $isOwner = $this->actor->isOwner($viewer, $businessId);
        $account = CallAccount::forBusiness($businessId);
        $lateThreshold = max(5, (int) ($account->late_minutes ?: 30));

        $query = CallEvidence::where('business_id', $businessId)
            ->where('started_at', '>=', now()->subDays(7));

        if (! $isOwner) {
            $query->where('user_id', $viewer->id);
        }

        $logs = $query->orderByDesc('started_at')->get();
        if ($logs->isEmpty()) {
            return [
                'is_owner' => $isOwner,
                'late_minutes' => $lateThreshold,
                'summary' => null,
                'rows' => [],
                'talked_calls' => [],
            ];
        }

        $userIds = $logs->pluck('user_id')->filter()->unique()->all();
        $userNames = $userIds !== [] ? User::whereIn('id', $userIds)->pluck('name', 'id') : collect();

        $orderIds = $logs->pluck('order_id')->filter()->unique()->all();
        $statesByOrder = $orderIds !== []
            ? OrderCallState::where('business_id', $businessId)->whereIn('order_id', $orderIds)->get()->keyBy('order_id')
            : collect();
        $confirmedEvidenceIds = $statesByOrder->pluck('confirmed_evidence_id')->filter()->flip();

        $byStaff = [];
        $allDelays = [];
        $totalCalls = $logs->count();
        $totalAnswered = 0;
        $totalConfirmed = 0;

        foreach ($logs as $ev) {
            $key = $ev->user_id ? 'u:'.$ev->user_id : 'auto';
            $staffName = $ev->user_id
                ? (string) ($userNames[$ev->user_id] ?? ('Staff #'.$ev->user_id))
                : __('Auto call');

            $agg = $byStaff[$key] ?? [
                'staff_name' => $staffName,
                'calls' => 0,
                'answered' => 0,
                'confirmed' => 0,
                'no_answer' => 0,
                'delays' => [],
            ];

            $agg['calls']++;
            if ($ev->status === 'answered') {
                $agg['answered']++;
                $totalAnswered++;
            } elseif ($ev->direction === 'out') {
                $agg['no_answer']++;
            }

            if ($confirmedEvidenceIds->has($ev->id)) {
                $agg['confirmed']++;
                $totalConfirmed++;
            }

            if ($ev->direction === 'out' && $ev->order_id && isset($statesByOrder[$ev->order_id])) {
                $delay = $statesByOrder[$ev->order_id]->first_call_delay_minutes;
                if ($delay !== null) {
                    $agg['delays'][] = (int) $delay;
                    $allDelays[] = (int) $delay;
                }
            }

            $byStaff[$key] = $agg;
        }

        $rows = array_values($byStaff);
        usort($rows, fn (array $a, array $b) => ($b['confirmed'] <=> $a['confirmed']) ?: ($b['calls'] <=> $a['calls']));

        $formattedRows = array_map(function (array $r) use ($lateThreshold) {
            $avg = $r['delays'] !== [] ? (int) round(array_sum($r['delays']) / count($r['delays'])) : null;

            return [
                'staff_name' => $r['staff_name'],
                'calls' => $r['calls'],
                'answered' => $r['answered'],
                'confirmed' => $r['confirmed'],
                'no_answer' => $r['no_answer'],
                'avg_delay' => $avg,
                'is_late' => $avg !== null && $avg > $lateThreshold,
            ];
        }, $rows);

        $avgAll = $allDelays !== [] ? (int) round(array_sum($allDelays) / count($allDelays)) : null;

        return [
            'is_owner' => $isOwner,
            'late_minutes' => $lateThreshold,
            'summary' => [
                'total_calls' => $totalCalls,
                'answered_pct' => (int) round($totalAnswered / $totalCalls * 100),
                'confirmed_orders' => $totalConfirmed,
                'avg_delay' => $avgAll,
            ],
            'rows' => $formattedRows,
            'talked_calls' => $isOwner ? $this->recentTalkedCallsForReview($businessId) : [],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function recentTalkedCallsForReview(int $businessId): array
    {
        $talked = CallEvidence::where('business_id', $businessId)
            ->where('status', 'answered')
            ->latest('started_at')
            ->limit(6)
            ->get();

        if ($talked->isEmpty()) {
            return [];
        }

        $userIds = $talked->pluck('user_id')->filter()->unique()->all();
        $names = $userIds !== [] ? User::whereIn('id', $userIds)->pluck('name', 'id') : collect();
        $now = now();

        return $talked->map(function (CallEvidence $ev) use ($names, $now) {
            $at = $ev->started_at ?? $ev->created_at ?? $now;

            return [
                'id' => (int) $ev->id,
                'customer_name' => (string) ($ev->customer_name ?: $ev->customer_phone ?: __('Unknown')),
                'staff_name' => $ev->user_id ? (string) ($names[$ev->user_id] ?? 'Staff') : __('Auto call'),
                'ago_minutes' => max(0, (int) floor($at->diffInSeconds($now, false) / 60)),
                'duration_seconds' => (int) $ev->duration_seconds,
            ];
        })->all();
    }

    /** Today's auto-call summary for the collapsible card on the Auto Call tab. */
    public function todayAutoCallSummary(int $businessId): array
    {
        [$dayStart, $dayEnd] = DhakaTime::dayBoundsUtc(DhakaTime::today());

        $autoRows = CallEvidence::where('business_id', $businessId)
            ->whereNull('user_id')
            ->where('direction', 'out')
            ->whereBetween('started_at', [$dayStart, $dayEnd])
            ->get();

        $total = $autoRows->count();
        $talked = $autoRows->where('status', 'answered')->count();
        $ids = $autoRows->pluck('id')->all();
        $confirmed = $ids !== []
            ? OrderCallState::where('business_id', $businessId)->whereIn('confirmed_evidence_id', $ids)->count()
            : 0;

        return [
            'total' => $total,
            'talked' => $talked,
            'confirmed' => $confirmed,
            'retry' => max(0, $total - $talked),
        ];
    }
}
