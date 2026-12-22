<?php

namespace App\Console\Commands;

use App\Models\ChannelConnection;
use App\Models\SellerSetting;
use App\Services\Ai\SchemaGuard;
use App\Services\Ai\SellerAiSettingsService;
use App\Services\SettingsService;
use App\Services\ZernioService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Phase 6 Task E — One-screen operational health summary (`php artisan ai:health`).
 *
 * Never prints secrets or customer message bodies.
 */
class AiHealthCommand extends Command
{
    protected $signature = 'ai:health {--json : Output machine-readable JSON}';

    protected $description = 'One-screen operational health summary for the AI messaging pipeline';

    public function handle(SettingsService $settings, SellerAiSettingsService $sellerSettings, ZernioService $zernio): int
    {
        $since = now()->subHour();

        // 1. Queue backlog & failed jobs
        $pendingJobs = SchemaGuard::hasTable('jobs') ? (int) DB::table('jobs')->count() : 0;
        $oldestPendingAgeSec = null;
        if ($pendingJobs > 0 && SchemaGuard::hasTable('jobs')) {
            $minCreated = DB::table('jobs')->min('created_at');
            if ($minCreated !== null) {
                $oldestPendingAgeSec = max(0, time() - (int) $minCreated);
            }
        }
        $failedJobs = SchemaGuard::hasTable('failed_jobs') ? (int) DB::table('failed_jobs')->count() : 0;

        // 2. Last LLM success & 1h failure rate
        $lastLlmSuccess = null;
        $llmTotal1h = 0;
        $llmFailed1h = 0;
        if (SchemaGuard::hasTable('ai_usage_logs')) {
            $lastLlmSuccess = DB::table('ai_usage_logs')
                ->where('status', 'ok')
                ->where('task_type', '!=', 'pipeline_turn')
                ->max('created_at');
            $llmTotal1h = (int) DB::table('ai_usage_logs')
                ->where('created_at', '>=', $since)
                ->where('task_type', '!=', 'pipeline_turn')
                ->count();
            $llmFailed1h = (int) DB::table('ai_usage_logs')
                ->where('created_at', '>=', $since)
                ->where('task_type', '!=', 'pipeline_turn')
                ->where('status', 'failed')
                ->count();
        }
        $llmFailureRatePct = $llmTotal1h > 0 ? round(($llmFailed1h / $llmTotal1h) * 100, 2) : 0.0;

        // 3. Zernio billing_blocked & accounts needing reconnect
        $billingBlocked = false;
        if (SchemaGuard::hasTable('settings')) {
            $billingBlocked = (bool) $settings->get('zernio.billing_blocked', false);
        }
        $reconnectCount = 0;
        if (SchemaGuard::hasTable('channel_connections')) {
            $reconnectCount = (int) ChannelConnection::whereIn('channel', ['facebook', 'instagram', 'whatsapp', ZernioService::CHANNEL])
                ->where(function ($q) {
                    $q->whereIn('status', ['error', 'expired', 'needs_reconnect'])
                        ->orWhere(function ($q2) {
                            $q2->where('status', 'disconnected')->whereNotNull('last_error');
                        });
                })
                ->count();
        }

        // 4. Worker & Scheduler heartbeats
        $workerHeartbeat = Cache::get('ai:heartbeat:worker');
        $schedulerHeartbeat = Cache::get('ai:heartbeat:scheduler');
        if ($workerHeartbeat === null && SchemaGuard::hasTable('ai_runs')) {
            $workerHeartbeat = DB::table('ai_runs')->max('created_at');
        }

        // 5. Pipeline mode distribution & switches
        $modeCounts = ['legacy' => 0, 'shadow' => 0, 'ai_first' => 0];
        if (SchemaGuard::hasTable('seller_settings') && SchemaGuard::hasColumn('seller_settings', 'ai_pipeline_mode')) {
            $rows = SellerSetting::selectRaw('ai_pipeline_mode, COUNT(*) as cnt')->groupBy('ai_pipeline_mode')->pluck('cnt', 'ai_pipeline_mode')->all();
            foreach ($modeCounts as $k => $_) {
                $modeCounts[$k] = (int) ($rows[$k] ?? 0);
            }
        }
        $forceLegacyAll = $sellerSettings->isForceLegacyAll();
        $aiPanic = (bool) (((array) $settings->get('ai.autonomy', []))['panic'] ?? false);

        $healthy = ! $billingBlocked
            && ! $aiPanic
            && ($oldestPendingAgeSec === null || $oldestPendingAgeSec < 300)
            && ($llmTotal1h < 5 || $llmFailureRatePct < 25.0);

        $report = [
            'status' => $healthy ? 'healthy' : 'degraded',
            'environment' => app()->environment(),
            'queue' => [
                'pending_jobs' => $pendingJobs,
                'oldest_pending_age_sec' => $oldestPendingAgeSec,
                'failed_jobs' => $failedJobs,
            ],
            'llm' => [
                'last_success_at' => $lastLlmSuccess,
                'calls_last_1h' => $llmTotal1h,
                'failed_last_1h' => $llmFailed1h,
                'failure_rate_pct' => $llmFailureRatePct,
            ],
            'channels' => [
                'zernio_billing_blocked' => $billingBlocked,
                'accounts_needing_reconnect' => $reconnectCount,
            ],
            'heartbeats' => [
                'worker_last_seen' => $workerHeartbeat,
                'scheduler_last_seen' => $schedulerHeartbeat,
            ],
            'pipeline' => [
                'modes' => $modeCounts,
                'force_legacy_all' => $forceLegacyAll,
                'ai_panic' => $aiPanic,
            ],
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info('Scalenow Bd — AI Pipeline Health ('.strtoupper($report['status']).')');
        $this->table(
            ['Subsystem', 'Status / Value'],
            [
                ['Environment', $report['environment']],
                ['Queue backlog', "{$pendingJobs} pending (oldest: ".($oldestPendingAgeSec !== null ? "{$oldestPendingAgeSec}s" : 'none').", failed: {$failedJobs})"],
                ['Last LLM success', $lastLlmSuccess ?: 'none recorded'],
                ['LLM 1h failure rate', "{$llmFailureRatePct}% ({$llmFailed1h}/{$llmTotal1h})"],
                ['Zernio billing_blocked', $billingBlocked ? 'YES (BLOCKED)' : 'no'],
                ['Accounts needing reconnect', (string) $reconnectCount],
                ['Worker heartbeat', $workerHeartbeat ?: 'none recorded'],
                ['Scheduler heartbeat', $schedulerHeartbeat ?: 'none recorded'],
                ['Shop modes (legacy / shadow / ai_first)', "{$modeCounts['legacy']} / {$modeCounts['shadow']} / {$modeCounts['ai_first']}"],
                ['Global switches', 'force_legacy_all='.($forceLegacyAll ? 'ON' : 'off').' | ai_panic='.($aiPanic ? 'ON' : 'off')],
            ]
        );

        return self::SUCCESS;
    }
}
