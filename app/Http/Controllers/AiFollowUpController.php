<?php

namespace App\Http\Controllers;

use App\Models\AiFollowUp;
use App\Models\Conversation;
use App\Services\Ai\FollowUp\FollowUpSchedulerService;
use App\Services\Ai\FollowUp\FollowUpSettingsService;
use App\Services\Ai\SchemaGuard;
use App\Support\ShopContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Seller-scoped HTTP controls for Phase 7 Automatic AI Follow-ups.
 *
 * Strictly separate from manual CRM `follow_ups` (`TaskFollowUpController`).
 * Every query and mutation enforces ShopContext::id($request) ownership so
 * Seller A can NEVER inspect, configure, pause, or cancel Seller B's follow-ups.
 */
class AiFollowUpController extends Controller
{
    public function __construct(
        private readonly FollowUpSettingsService $settings,
        private readonly FollowUpSchedulerService $scheduler,
    ) {}

    private function shopId(Request $request): int
    {
        $biz = ShopContext::id($request);
        abort_if($biz <= 0, 403, 'Select a shop to manage AI follow-ups.');

        return $biz;
    }

    /** View seller's follow-up configuration, status summary, and recent AI follow-ups. */
    public function index(Request $request): JsonResponse
    {
        $biz = $this->shopId($request);
        $statusFilter = trim((string) $request->query('status', ''));
        $limit = max(1, min(100, (int) $request->query('limit', 25)));

        $items = [];
        $summary = [
            'pending' => 0,
            'sent' => 0,
            'delivered' => 0,
            'cancelled' => 0,
            'suppressed' => 0,
            'blocked' => 0,
            'failed' => 0,
        ];

        if (SchemaGuard::hasTable('ai_follow_ups')) {
            $counts = AiFollowUp::forBusiness($biz)
                ->selectRaw('status, COUNT(*) as cnt')
                ->groupBy('status')
                ->pluck('cnt', 'status')
                ->all();
            foreach ($summary as $k => $_) {
                $summary[$k] = (int) ($counts[$k] ?? 0);
            }

            $q = AiFollowUp::forBusiness($biz)
                ->orderByDesc('id')
                ->limit($limit);
            if ($statusFilter !== '' && in_array($statusFilter, AiFollowUp::ALL_STATUSES, true)) {
                $q->where('status', $statusFilter);
            }

            $items = $q->get([
                'id', 'conversation_id', 'customer_id', 'channel', 'product_id', 'order_id',
                'trigger_type', 'trigger_reason', 'step_number', 'scheduled_at', 'sent_at',
                'status', 'delivery_status', 'attempt_count', 'max_attempts',
                'suppression_reason', 'cancellation_reason', 'last_error', 'created_at',
            ])->map(fn (AiFollowUp $f) => [
                'id' => (int) $f->id,
                'conversation_id' => (int) $f->conversation_id,
                'customer_id' => $f->customer_id ? (int) $f->customer_id : null,
                'channel' => (string) $f->channel,
                'product_id' => $f->product_id ? (int) $f->product_id : null,
                'order_id' => $f->order_id ? (int) $f->order_id : null,
                'trigger_type' => (string) $f->trigger_type,
                'trigger_reason' => (string) ($f->trigger_reason ?? ''),
                'step_number' => (int) $f->step_number,
                'scheduled_at' => $f->scheduled_at?->toIso8601String(),
                'sent_at' => $f->sent_at?->toIso8601String(),
                'status' => (string) $f->status,
                'delivery_status' => $f->delivery_status,
                'attempt_count' => (int) $f->attempt_count,
                'max_attempts' => (int) $f->max_attempts,
                'suppression_reason' => $f->suppression_reason,
                'cancellation_reason' => $f->cancellation_reason,
                'last_error' => $f->last_error,
            ])->values()->all();
        }

        return response()->json([
            'ok' => true,
            'settings' => $this->settings->forBusiness($biz),
            'summary' => $summary,
            'follow_ups' => $items,
        ]);
    }

    /** Update seller's own automatic follow-up settings (strictly tenant-scoped & audited). */
    public function updateSettings(Request $request): JsonResponse|RedirectResponse
    {
        $biz = $this->shopId($request);

        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'intervals_minutes' => ['sometimes', 'array', 'min:1', 'max:5'],
            'intervals_minutes.*' => ['integer', 'min:5', 'max:43200'],
            'max_per_conversation' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'max_per_customer_7d' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'daily_seller_limit' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'min_interval_minutes' => ['sometimes', 'integer', 'min:15', 'max:1440'],
            'max_attempts' => ['sometimes', 'integer', 'min:1', 'max:5'],
            'timezone' => ['sometimes', 'string', 'max:64'],
            'quiet_hours' => ['sometimes', 'array'],
            'quiet_hours.enabled' => ['sometimes', 'boolean'],
            'quiet_hours.start' => ['sometimes', 'regex:/^\d{2}:\d{2}$/'],
            'quiet_hours.end' => ['sometimes', 'regex:/^\d{2}:\d{2}$/'],
            'allowed_triggers' => ['sometimes', 'array'],
            'allowed_triggers.*' => ['string', 'in:'.implode(',', AiFollowUp::ALL_TRIGGERS)],
            'allowed_channels' => ['sometimes', 'array'],
            'allowed_channels.*' => ['string', 'in:facebook,whatsapp,tiktok,instagram'],
            'tone' => ['sometimes', 'string', 'in:friendly,professional,warm,concise'],
            'language' => ['sometimes', 'string', 'in:bn,en,banglish'],
            'pause_on_handoff' => ['sometimes', 'boolean'],
        ]);

        $updated = $this->settings->updateForBusiness($biz, $data, $request->user());

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'ok' => true,
                'settings' => $updated,
            ]);
        }

        return back()->with('success', __('Automatic AI follow-up settings saved.'));
    }

    /** Cancel a specific pending/retryable AI follow-up owned by the seller. */
    public function cancel(Request $request, int $followUp): JsonResponse|RedirectResponse
    {
        $biz = $this->shopId($request);

        if (! SchemaGuard::hasTable('ai_follow_ups')) {
            return response()->json(['ok' => false, 'error' => 'Follow-up table not migrated yet.'], 503);
        }

        $ownerBiz = AiFollowUp::whereKey($followUp)->value('business_id');
        if ($ownerBiz === null) {
            abort(404, 'Follow-up not found.');
        }
        if ((int) $ownerBiz !== $biz) {
            abort(403, 'You cannot cancel another shop\'s follow-up.');
        }

        $cancelled = $this->scheduler->cancelById($biz, $followUp, 'seller_cancelled');

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'ok' => $cancelled,
                'follow_up_id' => $followUp,
                'status' => $cancelled ? AiFollowUp::STATUS_CANCELLED : AiFollowUp::whereKey($followUp)->value('status'),
            ], $cancelled ? 200 : 422);
        }

        return back()->with($cancelled ? 'success' : 'error', $cancelled ? __('Follow-up cancelled.') : __('Follow-up could not be cancelled.'));
    }

    /** Cancel pending AI follow-ups for one conversation (and optionally mark opt-out). */
    public function pauseConversation(Request $request, int $conversation): JsonResponse|RedirectResponse
    {
        $biz = $this->shopId($request);

        $conv = Conversation::find($conversation);
        if (! $conv) {
            abort(404, 'Conversation not found.');
        }
        if ((int) $conv->business_id !== $biz) {
            abort(403, 'You cannot modify another shop\'s conversation.');
        }

        $data = $request->validate([
            'opt_out' => ['sometimes', 'boolean'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $optOut = (bool) ($data['opt_out'] ?? false);
        if ($optOut && SchemaGuard::hasColumn('conversations', 'ai_opted_out_at')) {
            $conv->ai_opted_out_at = now();
            $conv->save();
        }

        $reason = trim((string) ($data['reason'] ?? ($optOut ? 'seller_marked_opt_out' : 'seller_paused_followups')));
        $cancelledCount = $this->scheduler->cancelPendingForConversation($biz, (int) $conv->id, $reason);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'ok' => true,
                'conversation_id' => (int) $conv->id,
                'opted_out' => $optOut,
                'cancelled_count' => $cancelledCount,
            ]);
        }

        return back()->with('success', __('AI follow-ups paused for this conversation.'));
    }
}
