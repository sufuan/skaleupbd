<?php

namespace App\Services\Ai;

use App\Models\AppNotification;
use App\Models\Business;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Phase 6 Task E — Deduplicated operational alerting for platform admins & sellers.
 *
 * Covers:
 *   - ai_llm_failure_rate   (elevated LLM failure ratio)
 *   - zernio_billing_blocked (Zernio 402 PAYMENT_REQUIRED)
 *   - ai_rate_limit_429     (burst of 429 rate-limit responses)
 *   - webhook_failure_rate  (elevated webhook processing failures)
 *   - queue_backlog_age     (oldest pending job exceeding SLA)
 *   - ai_budget_cap         (daily/monthly seller budget cap hit)
 *   - channel_disconnected  (account.disconnected / reconnect needed)
 *   - ai_silence_detected   (unanswered inbound message on ai_first shop)
 */
class AiAlertService
{
    public const DEFAULT_COOLDOWN_MINUTES = 60;

    public const ALLOWED_KINDS = [
        'ai_llm_failure_rate',
        'zernio_billing_blocked',
        'ai_rate_limit_429',
        'webhook_failure_rate',
        'queue_backlog_age',
        'ai_budget_cap',
        'channel_disconnected',
        'ai_silence_detected',
    ];

    /**
     * Fire a deduplicated AppNotification alert. Returns true when a new
     * notification row was created, false if suppressed by cooldown.
     */
    public function notify(
        string $kind,
        string $title,
        string $body,
        ?int $businessId = null,
        string $link = '/settings?group=ai',
        int $cooldownMinutes = self::DEFAULT_COOLDOWN_MINUTES,
    ): bool {
        if (! SchemaGuard::hasTable('app_notifications')) {
            return false;
        }

        $targetBiz = $businessId ?: $this->resolveAdminTargetBusinessId();
        if ($targetBiz === null) {
            return false;
        }

        $dedupeKey = "ai-alert:{$targetBiz}:{$kind}";
        if (Cache::has($dedupeKey)) {
            return false;
        }

        $recentExists = AppNotification::where('business_id', $targetBiz)
            ->where('kind', $kind)
            ->where('created_at', '>=', now()->subMinutes(max(1, $cooldownMinutes)))
            ->exists();

        if ($recentExists) {
            Cache::put($dedupeKey, 1, now()->addMinutes(max(1, $cooldownMinutes)));

            return false;
        }

        AppNotification::create([
            'business_id' => $targetBiz,
            'kind' => $kind,
            'title' => mb_substr($title, 0, 160, 'UTF-8'),
            'body' => mb_substr($body, 0, 1000, 'UTF-8'),
            'link' => $link,
        ]);

        Cache::put($dedupeKey, 1, now()->addMinutes(max(1, $cooldownMinutes)));

        AiLog::warning('alert_dispatched', [
            'business_id' => $targetBiz,
            'alert_kind' => $kind,
        ]);

        return true;
    }

    /**
     * Evaluate recent LLM failure rate, 429 burst, webhook failure rate, and
     * queue backlog age, firing deduplicated alerts whenever thresholds trip.
     *
     * @return array<string, mixed>
     */
    public function evaluateOperationalThresholds(int $windowMinutes = 60): array
    {
        $triggered = [];
        $since = now()->subMinutes(max(5, $windowMinutes));

        // 1. LLM failure rate & 429 bursts
        if (SchemaGuard::hasTable('ai_usage_logs')) {
            $total = (int) DB::table('ai_usage_logs')
                ->where('created_at', '>=', $since)
                ->where('task_type', '!=', 'pipeline_turn')
                ->count();
            $failed = (int) DB::table('ai_usage_logs')
                ->where('created_at', '>=', $since)
                ->where('task_type', '!=', 'pipeline_turn')
                ->where('status', 'failed')
                ->count();
            $rate429 = (int) DB::table('ai_usage_logs')
                ->where('created_at', '>=', $since)
                ->where('status', 'failed')
                ->where('error_reason', 'like', '%429%')
                ->count();

            if ($total >= 5 && ($failed / $total) >= 0.25) {
                $pct = round(($failed / $total) * 100, 1);
                if ($this->notify(
                    'ai_llm_failure_rate',
                    "AI LLM failure rate elevated ({$pct}%)",
                    "{$failed} of {$total} LLM calls failed in the last {$windowMinutes} minutes.",
                    null,
                    '/settings?group=ai'
                )) {
                    $triggered[] = 'ai_llm_failure_rate';
                }
            }

            if ($rate429 >= 5) {
                if ($this->notify(
                    'ai_rate_limit_429',
                    "AI 429 rate-limit burst detected ({$rate429} hits)",
                    "{$rate429} HTTP 429 rate-limit errors occurred in the last {$windowMinutes} minutes.",
                    null,
                    '/settings?group=ai'
                )) {
                    $triggered[] = 'ai_rate_limit_429';
                }
            }
        }

        // 2. Webhook failure rate
        if (SchemaGuard::hasTable('webhook_events')) {
            $whTotal = (int) DB::table('webhook_events')->where('created_at', '>=', $since)->count();
            $whFailed = (int) DB::table('webhook_events')
                ->where('created_at', '>=', $since)
                ->where('status', 'failed')
                ->count();
            if ($whTotal >= 5 && ($whFailed / $whTotal) >= 0.20) {
                $pct = round(($whFailed / $whTotal) * 100, 1);
                if ($this->notify(
                    'webhook_failure_rate',
                    "Webhook failure rate elevated ({$pct}%)",
                    "{$whFailed} of {$whTotal} webhook events failed in the last {$windowMinutes} minutes.",
                    null,
                    '/settings?group=api&tab=channels'
                )) {
                    $triggered[] = 'webhook_failure_rate';
                }
            }
        }

        // 3. Queue backlog age (> 120 seconds oldest pending job)
        if (SchemaGuard::hasTable('jobs')) {
            $oldestCreated = DB::table('jobs')->min('created_at');
            if ($oldestCreated !== null) {
                $ageSec = max(0, time() - (int) $oldestCreated);
                if ($ageSec >= 120) {
                    $count = (int) DB::table('jobs')->count();
                    if ($this->notify(
                        'queue_backlog_age',
                        "Queue backlog age {$ageSec}s ({$count} pending)",
                        "Oldest pending queue job has been waiting {$ageSec} seconds ({$count} queued). Check worker cron.",
                        null,
                        '/settings?group=ai'
                    )) {
                        $triggered[] = 'queue_backlog_age';
                    }
                }
            }
        }

        return ['triggered' => $triggered];
    }

    private function resolveAdminTargetBusinessId(): ?int
    {
        if (! SchemaGuard::hasTable('businesses')) {
            return null;
        }
        $adminShop = Business::where('public_id', 'scalenow-admin')->value('id');
        if ($adminShop) {
            return (int) $adminShop;
        }
        $first = Business::orderBy('id')->value('id');

        return $first ? (int) $first : null;
    }
}
