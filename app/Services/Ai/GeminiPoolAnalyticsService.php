<?php

namespace App\Services\Ai;

use App\Models\AiApiConfiguration;
use App\Models\AiApiFailoverEvent;
use App\Models\AiUsageLog;
use App\Models\Business;
use App\Support\DhakaTime;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Real-data analytics, project-level quota grouping, and control-center telemetry
 * for the V2-only Platform AI Control Center.
 *
 * Guarantees:
 * - ZERO fabricated statistics or invented Google official quotas.
 * - Preserves historical usage records even when an API configuration is disabled or soft-deleted.
 * - Groups API keys sharing the same Google project_identifier so quota visibility never double-counts.
 * - Never exposes raw or decrypted API keys.
 */
class GeminiPoolAnalyticsService
{
    public function __construct(
        private readonly GeminiApiPoolRouter $router,
        private readonly AiConfigService $config,
    ) {}

    /**
     * Complete payload for `/settings?group=platform_ai` and filterable JSON refreshes.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function dashboardData(array $filters = []): array
    {
        $hasPoolTable = SchemaGuard::hasTable('ai_api_configurations');
        $hasFailoverTable = SchemaGuard::hasTable('ai_api_failover_events');
        $hasUsageTable = SchemaGuard::hasTable('ai_usage_logs');
        $hasApiIdCol = $hasUsageTable && SchemaGuard::hasColumn('ai_usage_logs', 'api_configuration_id');

        if ($hasPoolTable) {
            $this->router->ensureBootstrapped();
        }

        // Date window filter (default: last 7 days for analytics table/charts; overview always shows Today accurately)
        $range = (string) ($filters['range'] ?? '7d');
        [$startUtc, $endUtc, $rangeLabel] = $this->resolveDateRange($range, $filters['from'] ?? null, $filters['to'] ?? null);
        $filterApiId = ! empty($filters['api_id']) && is_numeric($filters['api_id']) ? (int) $filters['api_id'] : null;
        $filterModel = trim((string) ($filters['model'] ?? ''));
        $filterBizId = ! empty($filters['business_id']) && is_numeric($filters['business_id']) ? (int) $filters['business_id'] : null;
        $filterTask = trim((string) ($filters['task_type'] ?? ''));

        $todayStartUtc = Carbon::now('Asia/Dhaka')->startOfDay()->utc();
        $monthStartUtc = Carbon::now('Asia/Dhaka')->startOfMonth()->utc();

        // 1. Load active (non-deleted) API configurations + map of ALL (including soft-deleted) for historical analytics
        $configs = $hasPoolTable
            ? AiApiConfiguration::where('provider', 'gemini')->orderBy('priority')->orderBy('id')->get()
            : collect();
        $allConfigsWithTrashed = $hasPoolTable
            ? AiApiConfiguration::withTrashed()->where('provider', 'gemini')->get()->keyBy('id')
            : collect();

        // 2. Real today & monthly usage per API configuration from ai_usage_logs
        $todayPerApi = [];
        $monthPerApi = [];
        if ($hasApiIdCol) {
            $todayRows = AiUsageLog::whereNotNull('api_configuration_id')
                ->where('created_at', '>=', $todayStartUtc)
                ->select(
                    'api_configuration_id',
                    DB::raw('COUNT(*) as total'),
                    DB::raw("SUM(CASE WHEN status IN ('ok','fallback') THEN 1 ELSE 0 END) as ok_cnt"),
                    DB::raw("SUM(CASE WHEN status NOT IN ('ok','fallback') THEN 1 ELSE 0 END) as fail_cnt"),
                    DB::raw('SUM(input_tokens) as in_tok'),
                    DB::raw('SUM(output_tokens) as out_tok'),
                    DB::raw('SUM(cost_bdt) as cost_bdt'),
                    DB::raw('AVG(NULLIF(latency_ms, 0)) as avg_lat')
                )
                ->groupBy('api_configuration_id')
                ->get();
            foreach ($todayRows as $r) {
                $todayPerApi[(int) $r->api_configuration_id] = [
                    'total' => (int) $r->total,
                    'ok' => (int) $r->ok_cnt,
                    'failed' => (int) $r->fail_cnt,
                    'input_tokens' => (int) $r->in_tok,
                    'output_tokens' => (int) $r->out_tok,
                    'cost_bdt' => round((float) $r->cost_bdt, 4),
                    'avg_latency_ms' => (int) round((float) ($r->avg_lat ?? 0)),
                ];
            }

            $monthRows = AiUsageLog::whereNotNull('api_configuration_id')
                ->where('created_at', '>=', $monthStartUtc)
                ->select('api_configuration_id', DB::raw('COUNT(*) as total'), DB::raw('SUM(cost_bdt) as cost_bdt'))
                ->groupBy('api_configuration_id')
                ->get();
            foreach ($monthRows as $r) {
                $monthPerApi[(int) $r->api_configuration_id] = [
                    'total' => (int) $r->total,
                    'cost_bdt' => round((float) $r->cost_bdt, 4),
                ];
            }
        }

        // 3. Build API Pool list + Overview counts + Google Project Quota Grouping
        $apiList = [];
        $activeCount = 0;
        $disabledCount = 0;
        $healthyCount = 0;
        $exhaustedCount = 0;
        $degradedCount = 0;
        $projectGroupsMap = [];

        foreach ($configs as $c) {
            $effHealth = $c->effectiveHealthStatus();
            if ($c->enabled) {
                $activeCount++;
            } else {
                $disabledCount++;
            }
            if ($effHealth === AiApiConfiguration::HEALTH_HEALTHY || $effHealth === AiApiConfiguration::HEALTH_UNKNOWN) {
                if ($c->enabled) {
                    $healthyCount++;
                }
            } elseif (in_array($effHealth, [AiApiConfiguration::HEALTH_QUOTA_EXHAUSTED, AiApiConfiguration::HEALTH_RATE_LIMITED], true)) {
                $exhaustedCount++;
            } elseif (in_array($effHealth, [AiApiConfiguration::HEALTH_DEGRADED, AiApiConfiguration::HEALTH_AUTH_FAILED], true)) {
                $degradedCount++;
            }

            $tStats = $todayPerApi[$c->id] ?? ['total' => 0, 'ok' => 0, 'failed' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'cost_bdt' => 0.0, 'avg_latency_ms' => 0];
            $mStats = $monthPerApi[$c->id] ?? ['total' => 0, 'cost_bdt' => 0.0];

            $dailyCap = (int) $c->daily_platform_cap;
            $monthlyCap = (int) $c->monthly_platform_cap;
            $estDailyRemaining = $dailyCap > 0 ? max(0, $dailyCap - $tStats['total']) : null;
            $estMonthlyRemaining = $monthlyCap > 0 ? max(0, $monthlyCap - $mStats['total']) : null;

            $apiItem = [
                'id' => (int) $c->id,
                'provider' => (string) $c->provider,
                'display_name' => (string) $c->display_name,
                'account_label' => $c->account_label,
                'project_identifier' => $c->project_identifier,
                'masked_key' => $c->maskedKey(),
                'api_protocol' => (string) $c->api_protocol,
                'endpoint_base' => $c->endpoint_base,
                'default_model' => (string) $c->default_model,
                'priority' => (int) $c->priority,
                'enabled' => (bool) $c->enabled,
                'supports_vision' => (bool) $c->supports_vision,
                'health_status' => $effHealth,
                'raw_health_status' => (string) $c->health_status,
                'cooldown_until' => $c->isInActiveCooldown() ? DhakaTime::fmt($c->cooldown_until, 'd M, h:i A') : null,
                'daily_platform_cap' => $dailyCap,
                'monthly_platform_cap' => $monthlyCap,
                'today_calls' => $tStats['total'],
                'today_ok' => $tStats['ok'],
                'today_failed' => $tStats['failed'],
                'month_calls' => $mStats['total'],
                'month_cost_bdt' => $mStats['cost_bdt'],
                'total_requests' => (int) $c->total_requests,
                'successful_requests' => (int) $c->successful_requests,
                'failed_requests' => (int) $c->failed_requests,
                'rate_limit_failures' => (int) $c->rate_limit_failures,
                'quota_exhausted_events' => (int) $c->quota_exhausted_events,
                'avg_latency_ms' => (int) ($tStats['avg_latency_ms'] ?: $c->avg_latency_ms),
                'quota' => [
                    'official_quota' => 'Not available through API',
                    'platform_observed_today' => $tStats['total'],
                    'platform_observed_month' => $mStats['total'],
                    'daily_cap' => $dailyCap,
                    'monthly_cap' => $monthlyCap,
                    'estimated_daily_remaining' => $estDailyRemaining,
                    'estimated_monthly_remaining' => $estMonthlyRemaining,
                    'reset_hint' => $c->quota_reset_hint,
                    'last_quota_error_at' => $c->last_quota_error_at ? DhakaTime::fmt($c->last_quota_error_at, 'd M, h:i A') : null,
                ],
                'last_tested_at' => $c->last_tested_at ? DhakaTime::fmt($c->last_tested_at, 'd M, h:i A') : null,
                'last_test_status' => $c->last_test_status,
                'last_test_http_status' => $c->last_test_http_status,
                'last_test_latency_ms' => $c->last_test_latency_ms,
                'last_test_error' => $c->last_test_error,
                'last_used_at' => $c->last_used_at ? DhakaTime::fmt($c->last_used_at, 'd M, h:i A') : null,
                'last_used_ts' => $c->last_used_at?->timestamp ?? 0,
                'last_success_at' => $c->last_success_at ? DhakaTime::fmt($c->last_success_at, 'd M, h:i A') : null,
                'last_failure_at' => $c->last_failure_at ? DhakaTime::fmt($c->last_failure_at, 'd M, h:i A') : null,
                'last_error_code' => $c->last_error_code,
                'last_error_message' => $c->last_error_message,
            ];
            $apiList[] = $apiItem;

            // Project-level grouping (never treat two keys from the same Google project as two separate quotas!)
            $projName = trim((string) ($c->project_identifier ?? ''));
            $projKey = $projName !== '' ? strtolower($projName) : 'unassigned_'.$c->id;
            if (! isset($projectGroupsMap[$projKey])) {
                $projectGroupsMap[$projKey] = [
                    'project_identifier' => $projName !== '' ? $projName : 'Unassigned ('.$c->display_name.')',
                    'is_shared_project' => false,
                    'api_count' => 0,
                    'api_names' => [],
                    'today_calls' => 0,
                    'today_failed' => 0,
                    'month_calls' => 0,
                    'quota_exhausted_events' => 0,
                    'has_active_quota_block' => false,
                ];
            }
            $projectGroupsMap[$projKey]['api_count']++;
            $projectGroupsMap[$projKey]['api_names'][] = $c->display_name;
            $projectGroupsMap[$projKey]['is_shared_project'] = $projectGroupsMap[$projKey]['api_count'] > 1;
            $projectGroupsMap[$projKey]['today_calls'] += $tStats['total'];
            $projectGroupsMap[$projKey]['today_failed'] += $tStats['failed'];
            $projectGroupsMap[$projKey]['month_calls'] += $mStats['total'];
            $projectGroupsMap[$projKey]['quota_exhausted_events'] += (int) $c->quota_exhausted_events;
            if ($effHealth === AiApiConfiguration::HEALTH_QUOTA_EXHAUSTED || $effHealth === AiApiConfiguration::HEALTH_RATE_LIMITED) {
                $projectGroupsMap[$projKey]['has_active_quota_block'] = true;
            }
        }

        // 4. Overview real Today telemetry from ai_usage_logs & ai_api_failover_events
        $todayAll = $hasUsageTable
            ? AiUsageLog::where('created_at', '>=', $todayStartUtc)
                ->select(
                    DB::raw('COUNT(*) as total'),
                    DB::raw("SUM(CASE WHEN status IN ('ok','fallback') THEN 1 ELSE 0 END) as ok_cnt"),
                    DB::raw("SUM(CASE WHEN status NOT IN ('ok','fallback') THEN 1 ELSE 0 END) as fail_cnt"),
                    DB::raw('AVG(NULLIF(latency_ms, 0)) as avg_lat'),
                    DB::raw('SUM(cost_bdt) as cost_bdt'),
                    DB::raw('SUM(cost_usd) as cost_usd'),
                    DB::raw('SUM(total_tokens) as tokens')
                )
                ->first()
            : null;

        $todayFailovers = $hasFailoverTable
            ? (int) AiApiFailoverEvent::where('is_test', false)->where('created_at', '>=', $todayStartUtc)->count()
            : 0;

        $poolHealth = match (true) {
            ! $this->config->isEnabled() => 'paused',
            $activeCount === 0 => 'no_apis',
            $healthyCount === 0 && $exhaustedCount > 0 => 'exhausted',
            $healthyCount === 0 => 'degraded',
            $exhaustedCount > 0 || $degradedCount > 0 => 'partial',
            default => 'healthy',
        };

        $overview = [
            'v2_pipeline_active' => true,
            'platform_ai_enabled' => $this->config->isEnabled(),
            'rotation_policy' => $this->router->rotationPolicy(),
            'pool_health' => $poolHealth,
            'total_apis' => count($apiList),
            'active_apis' => $activeCount,
            'disabled_apis' => $disabledCount,
            'healthy_apis' => $healthyCount,
            'quota_exhausted_apis' => $exhaustedCount,
            'degraded_apis' => $degradedCount,
            'today_requests' => (int) ($todayAll->total ?? 0),
            'today_success' => (int) ($todayAll->ok_cnt ?? 0),
            'today_failed' => (int) ($todayAll->fail_cnt ?? 0),
            'today_failovers' => $todayFailovers,
            'today_avg_latency_ms' => (int) round((float) ($todayAll->avg_lat ?? 0)),
            'today_cost_bdt' => round((float) ($todayAll->cost_bdt ?? 0), 2),
            'today_cost_usd' => round((float) ($todayAll->cost_usd ?? 0), 4),
            'today_tokens' => (int) ($todayAll->tokens ?? 0),
        ];

        // 5. Filtered Analytics (Per-API table, Daily series chart, Recent Failovers & Errors)
        $byApiAnalytics = [];
        $dailySeries = [];
        $recentErrors = [];

        if ($hasUsageTable) {
            $baseQ = AiUsageLog::whereBetween('created_at', [$startUtc, $endUtc]);
            if ($filterApiId !== null && $hasApiIdCol) {
                $baseQ->where('api_configuration_id', $filterApiId);
            }
            if ($filterModel !== '') {
                $baseQ->where('model', $filterModel);
            }
            if ($filterBizId !== null) {
                $baseQ->where('business_id', $filterBizId);
            }
            if ($filterTask !== '') {
                $baseQ->where('task_type', $filterTask);
            }

            // Per-API breakdown (preserves historical disabled/deleted APIs + legacy unattributed calls cleanly)
            $failoversByToApi = [];
            if ($hasFailoverTable) {
                $fRows = AiApiFailoverEvent::where('is_test', false)
                    ->whereBetween('created_at', [$startUtc, $endUtc])
                    ->select('from_api_configuration_id', DB::raw('COUNT(*) as cnt'))
                    ->groupBy('from_api_configuration_id')
                    ->get();
                foreach ($fRows as $fr) {
                    $failoversByToApi[(int) ($fr->from_api_configuration_id ?? 0)] = (int) $fr->cnt;
                }
            }

            $groupCols = $hasApiIdCol ? ['api_configuration_id', 'provider', 'model'] : ['provider', 'model'];
            $apiAgg = (clone $baseQ)
                ->select(array_merge($groupCols, [
                    DB::raw('COUNT(*) as requests'),
                    DB::raw("SUM(CASE WHEN status IN ('ok','fallback') THEN 1 ELSE 0 END) as successes"),
                    DB::raw("SUM(CASE WHEN status NOT IN ('ok','fallback') THEN 1 ELSE 0 END) as failures"),
                    DB::raw('AVG(NULLIF(latency_ms, 0)) as avg_latency_ms'),
                    DB::raw('SUM(input_tokens) as input_tokens'),
                    DB::raw('SUM(output_tokens) as output_tokens'),
                    DB::raw('SUM(cost_bdt) as cost_bdt'),
                    DB::raw('SUM(cost_usd) as cost_usd'),
                    DB::raw('MAX(created_at) as last_used_at'),
                ]))
                ->groupBy($groupCols)
                ->orderByDesc('requests')
                ->limit(50)
                ->get();

            foreach ($apiAgg as $row) {
                $aid = $hasApiIdCol ? ($row->api_configuration_id ? (int) $row->api_configuration_id : null) : null;
                $cfgObj = $aid ? ($allConfigsWithTrashed[$aid] ?? null) : null;
                $byApiAnalytics[] = [
                    'api_configuration_id' => $aid,
                    'api_name' => $cfgObj
                        ? ($cfgObj->display_name.($cfgObj->trashed() ? ' (Deleted)' : (! $cfgObj->enabled ? ' (Disabled)' : '')))
                        : ($row->provider === 'pipeline' ? 'V2 Deterministic Pipeline' : 'Pre-Pool Historical ('.$row->provider.')'),
                    'project_identifier' => $cfgObj?->project_identifier ?: '—',
                    'provider' => (string) $row->provider,
                    'model' => (string) ($row->model ?: '—'),
                    'requests' => (int) $row->requests,
                    'successes' => (int) $row->successes,
                    'failures' => (int) $row->failures,
                    'failovers' => $aid ? ($failoversByToApi[$aid] ?? 0) : 0,
                    'avg_latency_ms' => (int) round((float) ($row->avg_latency_ms ?? 0)),
                    'input_tokens' => (int) $row->input_tokens,
                    'output_tokens' => (int) $row->output_tokens,
                    'cost_bdt' => round((float) $row->cost_bdt, 2),
                    'cost_usd' => round((float) $row->cost_usd, 4),
                    'last_used_at' => $row->last_used_at ? DhakaTime::fmt(Carbon::parse($row->last_used_at), 'd M, h:i A') : '—',
                ];
            }

            // Daily usage series for charts
            $dailyRows = (clone $baseQ)
                ->select(
                    DB::raw('DATE(created_at) as day'),
                    DB::raw('COUNT(*) as total'),
                    DB::raw("SUM(CASE WHEN status IN ('ok','fallback') THEN 1 ELSE 0 END) as ok_cnt"),
                    DB::raw("SUM(CASE WHEN status NOT IN ('ok','fallback') THEN 1 ELSE 0 END) as fail_cnt"),
                    DB::raw('AVG(NULLIF(latency_ms, 0)) as avg_lat'),
                    DB::raw('SUM(cost_bdt) as cost_bdt')
                )
                ->groupBy(DB::raw('DATE(created_at)'))
                ->orderBy('day')
                ->get();
            foreach ($dailyRows as $dr) {
                $dailySeries[] = [
                    'day' => (string) $dr->day,
                    'total' => (int) $dr->total,
                    'success' => (int) $dr->ok_cnt,
                    'failed' => (int) $dr->fail_cnt,
                    'avg_latency_ms' => (int) round((float) ($dr->avg_lat ?? 0)),
                    'cost_bdt' => round((float) $dr->cost_bdt, 2),
                ];
            }

            // Recent provider failure logs (safe — no customer PII, no secrets)
            $errRows = (clone $baseQ)
                ->whereNotIn('status', ['ok', 'fallback'])
                ->orderByDesc('id')
                ->limit(25)
                ->get(['id', 'business_id', 'task_type', 'provider', 'model', 'status', 'error_reason', 'latency_ms', 'created_at', ...($hasApiIdCol ? ['api_configuration_id', 'error_type'] : [])]);
            $bizNames = Business::pluck('name', 'id')->all();
            foreach ($errRows as $er) {
                $aid = $hasApiIdCol ? ($er->api_configuration_id ? (int) $er->api_configuration_id : null) : null;
                $cfgObj = $aid ? ($allConfigsWithTrashed[$aid] ?? null) : null;
                $recentErrors[] = [
                    'id' => (int) $er->id,
                    'api_name' => $cfgObj?->display_name ?? ($er->provider ?: 'gemini'),
                    'seller' => $bizNames[$er->business_id] ?? ('#'.$er->business_id),
                    'task_type' => (string) $er->task_type,
                    'model' => (string) $er->model,
                    'error_type' => $hasApiIdCol ? ($er->error_type ?: $er->status) : $er->status,
                    'error_reason' => (string) ($er->error_reason ?? ''),
                    'latency_ms' => (int) $er->latency_ms,
                    'at' => $er->created_at ? DhakaTime::fmt($er->created_at, 'd M, h:i A') : '',
                ];
            }
        }

        // 6. Recent failover events
        $recentFailovers = [];
        if ($hasFailoverTable) {
            $fEvents = AiApiFailoverEvent::orderByDesc('id')->limit(25)->get();
            foreach ($fEvents as $fe) {
                $fromObj = $fe->from_api_configuration_id ? ($allConfigsWithTrashed[$fe->from_api_configuration_id] ?? null) : null;
                $toObj = $fe->to_api_configuration_id ? ($allConfigsWithTrashed[$fe->to_api_configuration_id] ?? null) : null;
                $recentFailovers[] = [
                    'id' => (int) $fe->id,
                    'from_api' => $fromObj?->display_name ?? ($fe->from_api_configuration_id ? '#'.$fe->from_api_configuration_id : '—'),
                    'to_api' => $toObj?->display_name ?? ($fe->to_api_configuration_id ? '#'.$fe->to_api_configuration_id : 'None Available'),
                    'task_type' => (string) $fe->task_type,
                    'model' => (string) ($fe->model_identifier ?? ''),
                    'trigger_error_type' => (string) $fe->trigger_error_type,
                    'http_status' => $fe->http_status,
                    'error_summary' => (string) ($fe->error_summary ?? ''),
                    'succeeded' => (bool) $fe->succeeded,
                    'is_test' => (bool) $fe->is_test,
                    'latency_ms' => (int) $fe->latency_ms,
                    'at' => $fe->created_at ? DhakaTime::fmt($fe->created_at, 'd M, h:i A') : '',
                ];
            }
        }

        // Available filter options
        $modelsList = $hasUsageTable
            ? AiUsageLog::whereNotNull('model')->where('model', '!=', '')->distinct()->orderBy('model')->pluck('model')->values()->all()
            : [];
        $tasksList = $hasUsageTable
            ? AiUsageLog::whereNotNull('task_type')->where('task_type', '!=', '')->distinct()->orderBy('task_type')->pluck('task_type')->values()->all()
            : [];

        return [
            'overview' => $overview,
            'apis' => $apiList,
            'project_groups' => array_values($projectGroupsMap),
            'analytics' => [
                'range' => $range,
                'range_label' => $rangeLabel,
                'by_api' => $byApiAnalytics,
                'daily_series' => $dailySeries,
                'models' => $modelsList,
                'tasks' => $tasksList,
            ],
            'recent_failovers' => $recentFailovers,
            'recent_errors' => $recentErrors,
        ];
    }

    /**
     * Individual API usage history for the "View Usage" dialog.
     *
     * @return array<string, mixed>
     */
    public function usageHistoryForApi(AiApiConfiguration $cfg): array
    {
        $hasApiIdCol = SchemaGuard::hasTable('ai_usage_logs') && SchemaGuard::hasColumn('ai_usage_logs', 'api_configuration_id');
        $logs = [];
        $bizNames = Business::pluck('name', 'id')->all();

        if ($hasApiIdCol) {
            $rows = AiUsageLog::where('api_configuration_id', $cfg->id)
                ->orderByDesc('id')
                ->limit(40)
                ->get();
            foreach ($rows as $r) {
                $logs[] = [
                    'id' => (int) $r->id,
                    'seller' => $bizNames[$r->business_id] ?? ('#'.$r->business_id),
                    'task_type' => (string) $r->task_type,
                    'model' => (string) $r->model,
                    'status' => (string) $r->status,
                    'error_type' => $r->error_type,
                    'error_reason' => $r->error_reason,
                    'input_tokens' => (int) $r->input_tokens,
                    'output_tokens' => (int) $r->output_tokens,
                    'latency_ms' => (int) $r->latency_ms,
                    'cost_bdt' => round((float) $r->cost_bdt, 4),
                    'at' => $r->created_at ? DhakaTime::fmt($r->created_at, 'd M, h:i A') : '',
                ];
            }
        }

        return [
            'api' => [
                'id' => $cfg->id,
                'display_name' => $cfg->display_name,
                'account_label' => $cfg->account_label,
                'project_identifier' => $cfg->project_identifier,
                'masked_key' => $cfg->maskedKey(),
                'default_model' => $cfg->default_model,
                'health_status' => $cfg->effectiveHealthStatus(),
                'total_requests' => (int) $cfg->total_requests,
                'successful_requests' => (int) $cfg->successful_requests,
                'failed_requests' => (int) $cfg->failed_requests,
                'rate_limit_failures' => (int) $cfg->rate_limit_failures,
                'quota_exhausted_events' => (int) $cfg->quota_exhausted_events,
                'avg_latency_ms' => (int) $cfg->avg_latency_ms,
                'quota_reset_hint' => $cfg->quota_reset_hint,
                'last_error_code' => $cfg->last_error_code,
                'last_error_message' => $cfg->last_error_message,
            ],
            'logs' => $logs,
        ];
    }

    /** @return array{0: Carbon, 1: Carbon, 2: string} */
    private function resolveDateRange(string $range, ?string $from, ?string $to): array
    {
        $nowDhaka = Carbon::now('Asia/Dhaka');
        if ($range === 'today') {
            return [$nowDhaka->copy()->startOfDay()->utc(), $nowDhaka->copy()->endOfDay()->utc(), 'Today'];
        }
        if ($range === '30d') {
            return [$nowDhaka->copy()->subDays(29)->startOfDay()->utc(), $nowDhaka->copy()->endOfDay()->utc(), 'Last 30 Days'];
        }
        if ($range === 'custom' && $from && $to) {
            try {
                $s = Carbon::parse($from, 'Asia/Dhaka')->startOfDay()->utc();
                $e = Carbon::parse($to, 'Asia/Dhaka')->endOfDay()->utc();
                if ($s->lte($e)) {
                    return [$s, $e, "{$from} to {$to}"];
                }
            } catch (\Throwable) {
            }
        }

        return [$nowDhaka->copy()->subDays(6)->startOfDay()->utc(), $nowDhaka->copy()->endOfDay()->utc(), 'Last 7 Days'];
    }
}
