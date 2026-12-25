<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\InsightTask;
use App\Services\InsightService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * M12 Sales Growth (বিক্রি বাড়ান) — a Marketing subsection.
 * Page access rides the RouteRegistry 'marketing' key (PermissionGate);
 * mutating actions additionally pass through TokenGate (view-only
 * sellers cannot create drafts or log calls). Revenue estimates are
 * only ever sent to owner/admin roles.
 */
class GrowthController extends Controller
{
    public function __construct(private readonly InsightService $insights) {}

    private function biz(Request $request): int
    {
        return \App\Support\ShopContext::id($request);
    }

    private function canSeeRevenue(Request $request): bool
    {
        $u = $request->user();

        return $u->is_platform_admin || $u->role === 'admin';
    }

    private function ownTask(Request $request, InsightTask $task): InsightTask
    {
        abort_unless((int) $task->business_id === $this->biz($request), 403);

        return $task;
    }

    private function ownConversation(Request $request, Conversation $conversation): Conversation
    {
        abort_unless((int) $conversation->business_id === $this->biz($request), 403);

        return $conversation;
    }

    public function index(Request $request): InertiaResponse
    {
        $biz = $this->biz($request);
        $period = (string) $request->query('period', '30d');
        if (! isset(InsightService::PERIODS[$period])) {
            $period = '30d';
        }

        $summary = $this->insights->summary($biz, $period);
        $sms = app(\App\Services\SmsService::class);
        $audiences = $sms->audiences($biz);
        $countSendable = fn (string $key) => collect($audiences[$key]['phones'] ?? [])
            ->reject(fn ($p) => $sms->marketingSkipReason($biz, $p) !== null)
            ->count();

        $smsSuggestions = [
            [
                'key' => 'dormant_60d',
                'title' => 'ঘুমন্ত কাস্টমারদের অফার পাঠান',
                'desc' => 'যারা অনেক দিন নতুন অর্ডার করেননি। অটোমেটিক SMS যাবে না, আপনি চাইলে নিচের বাটনে চাপ দিয়ে পাঠাতে পারবেন।',
                'count' => $countSendable('dormant_60d'),
                'href' => '/marketing/sms?audience=dormant_60d',
                'cta' => 'SMS পাঠান',
                'tone' => 'violet',
            ],
            [
                'key' => 'returned_before',
                'title' => 'আগে রিটার্ন হয়েছে এমন কাস্টমার',
                'desc' => 'গত ৯০ দিনে যাদের অর্ডার রিটার্ন হয়েছে, তাদের নতুন কালেকশন বা অফার জানাতে পারেন।',
                'count' => $countSendable('returned_before'),
                'href' => '/marketing/sms?audience=returned_before',
                'cta' => 'SMS পাঠান',
                'tone' => 'amber',
            ],
            [
                'key' => 'unconfirmed_today',
                'title' => 'আজকের কনফার্ম হয়নি অর্ডার',
                'desc' => 'আজকে অর্ডার এসেছে কিন্তু এখনো কনফার্ম হয়নি। দ্রুত রিমাইন্ডার পাঠান।',
                'count' => $countSendable('unconfirmed_today'),
                'href' => '/marketing/sms?audience=unconfirmed_today',
                'cta' => 'রিমাইন্ডার পাঠান',
                'tone' => 'blue',
            ],
        ];

        $recentCampaignResults = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('sms_campaigns')) {
            $attrSvc = app(\App\Services\Sms\SmsAttributionService::class);
            $recentCamps = \App\Models\SmsCampaign::where('business_id', $biz)
                ->where('is_draft', false)
                ->where('status', '!=', 'not_sent')
                ->latest('id')
                ->limit(5)
                ->get();

            $attrReport = $recentCamps->isNotEmpty()
                ? collect($attrSvc->report($biz, $recentCamps->min('created_at'), now()->endOfDay()))
                    ->where('type', 'campaign')->keyBy('key')
                : collect();

            foreach ($recentCamps as $rc) {
                $ar = $attrReport->get((string) $rc->id);
                $sent = (int) ($rc->sent_count ?? $rc->recipients);
                $delivered = (int) ($ar['orders'] ?? 0);
                $pending = (int) ($ar['pending_orders'] ?? 0);
                $cancelRet = (int) ($ar['cancelled_returned_orders'] ?? 0);
                $notBought = max(0, $sent - $delivered - $pending - $cancelRet);
                $recentCampaignResults[] = [
                    'id' => $rc->id,
                    'name' => $rc->name,
                    'audience_label' => $rc->audience_label,
                    'sent' => $sent,
                    'delivered' => $delivered,
                    'pending' => $pending,
                    'cancel_return' => $cancelRet,
                    'not_bought' => $notBought,
                    'sales' => (float) ($ar['sales'] ?? 0),
                    'date' => \App\Support\DhakaTime::fmt($rc->created_at, 'd M'),
                ];
            }
        }

        return Inertia::render('Marketing/Growth', [
            'summary' => $summary,
            'phase2' => $this->insights->phase2($biz, $period, $summary),
            'sms_suggestions' => $smsSuggestions,
            'recent_campaign_results' => $recentCampaignResults,
            'tasks' => $this->insights->tasksFor($biz, $this->canSeeRevenue($request)),
            'can_revenue' => $this->canSeeRevenue($request),
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $period = (string) $request->query('period', '30d');
        if (! isset(InsightService::PERIODS[$period])) {
            $period = '30d';
        }

        return response()->json($this->insights->summary($this->biz($request), $period));
    }

    public function tasks(Request $request): JsonResponse
    {
        return response()->json(['tasks' => $this->insights->tasksFor($this->biz($request), $this->canSeeRevenue($request))]);
    }

    public function taskStatus(Request $request, InsightTask $task): JsonResponse
    {
        $this->ownTask($request, $task);
        $data = $request->validate(['status' => ['required', 'in:open,done,snoozed']]);
        $task->status = $data['status'];
        $task->save();

        return response()->json(['ok' => true, 'status' => $task->status]);
    }

    public function taskCustomers(Request $request, InsightTask $task): JsonResponse
    {
        $this->ownTask($request, $task);

        return response()->json(['customers' => $this->insights->taskCustomers($task)]);
    }

    public function taskDrafts(Request $request, InsightTask $task): JsonResponse
    {
        $this->ownTask($request, $task);
        $data = $request->validate(['conversation_id' => ['nullable', 'integer']]);
        if (! empty($data['conversation_id'])) {
            $conv = $this->ownConversation($request, Conversation::findOrFail($data['conversation_id']));
            $msg = $this->insights->createDraft($task, $conv, (int) $request->user()->id);

            return response()->json(['created' => $msg ? 1 : 0, 'skipped' => $msg ? 0 : 1]);
        }

        return response()->json($this->insights->createDraftsForTask($task, (int) $request->user()->id));
    }

    public function taskCalls(Request $request, InsightTask $task): JsonResponse
    {
        $this->ownTask($request, $task);
        $data = $request->validate([
            'conversation_id' => ['required', 'integer'],
            'outcome' => ['nullable', 'string', 'max:120'],
        ]);
        $conv = $this->ownConversation($request, Conversation::findOrFail($data['conversation_id']));
        $this->insights->logCall($task, $conv, (int) $request->user()->id, $data['outcome'] ?? null);

        return response()->json(['ok' => true]);
    }

    public function why(Request $request, Conversation $conversation): JsonResponse
    {
        $this->ownConversation($request, $conversation);

        return response()->json($this->insights->why($conversation));
    }

    public function storeAudit(Request $request): JsonResponse
    {
        $biz = $this->biz($request);
        $data = $request->validate([
            'conversation_id' => ['required', 'integer'],
            'expected_stage' => ['required', 'integer', 'min:0', 'max:4'],
            'note' => ['nullable', 'string', 'max:250'],
        ]);
        $conv = $this->ownConversation($request, Conversation::findOrFail($data['conversation_id']));
        $actual = (int) (\App\Models\ConversationStage::where('conversation_id', $conv->id)->value('stage_current') ?? 0);

        \App\Models\GrowthChatAudit::updateOrCreate(
            ['business_id' => $biz, 'conversation_id' => $conv->id],
            [
                'expected_stage' => (int) $data['expected_stage'],
                'actual_stage' => $actual,
                'is_correct' => (int) $data['expected_stage'] === $actual,
                'note' => $data['note'] ?? null,
                'audited_by' => $request->user()?->id,
            ],
        );

        return response()->json([
            'ok' => true,
            'audit' => $this->insights->auditSummary($biz),
        ]);
    }
}
