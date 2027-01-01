<?php

namespace App\Services\Ai;

use App\Models\AiSellerLimit;
use App\Models\AiUsageLog;
use App\Models\UsageMeter;
use App\Services\SettingsService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tracks per-seller LLM / STT / vision / embedding spend in BOTH usage_meter
 * (fast daily aggregation) and ai_usage_logs (per-call audit telemetry), and
 * enforces monthly ai_seller_limits + daily seller caps before any LLM call.
 */
class UsageMeterService
{
    public function __construct(
        private readonly AiConfigService $config,
        private readonly SettingsService $settings,
    ) {}

    /**
     * Check whether this business is allowed to make another LLM call right now.
     *
     * @return array{allowed: bool, reason: ?string}
     */
    public function checkBudget(int $businessId, ?int $conversationId = null): array
    {
        if (! $this->config->isEnabled()) {
            return ['allowed' => false, 'reason' => 'platform_ai_disabled'];
        }

        // 1. Per-seller ai_seller_limits (monthly conversations & BDT cost cap).
        if (SchemaGuard::hasTable('ai_seller_limits')) {
            $limit = AiSellerLimit::where('business_id', $businessId)->first();
            if ($limit && ! $limit->ai_enabled) {
                return ['allowed' => false, 'reason' => 'seller_ai_disabled'];
            }

            $int = $this->config->integration();
            $maxConvs = $limit ? (int) $limit->monthly_conversation_limit : (int) ($int['default_monthly_conversation_limit'] ?? 0);
            $maxCostBdt = $limit ? (float) $limit->monthly_cost_limit_bdt : (float) ($int['default_monthly_cost_limit_bdt'] ?? 0);

            $monthStart = Carbon::now('Asia/Dhaka')->startOfMonth()->toDateString();
            if ($maxCostBdt > 0 && SchemaGuard::hasTable('usage_meter')) {
                $monthCost = (float) UsageMeter::forBusiness($businessId)
                    ->where('period_date', '>=', $monthStart)
                    ->sum('cost_bdt');
                if ($monthCost >= $maxCostBdt) {
                    return ['allowed' => false, 'reason' => 'monthly_cost_limit_exceeded'];
                }
            }

            if ($maxConvs > 0 && SchemaGuard::hasTable('ai_usage_logs')) {
                $monthStartUtc = Carbon::now('Asia/Dhaka')->startOfMonth()->utc();
                $usedConvs = (int) AiUsageLog::where('business_id', $businessId)
                    ->where('created_at', '>=', $monthStartUtc)
                    ->whereNotNull('conversation_id')
                    ->distinct('conversation_id')
                    ->count('conversation_id');
                $alreadyCounted = $conversationId !== null && AiUsageLog::where('business_id', $businessId)
                    ->where('conversation_id', $conversationId)
                    ->where('created_at', '>=', $monthStartUtc)
                    ->exists();
                if (! $alreadyCounted && $usedConvs >= $maxConvs) {
                    return ['allowed' => false, 'reason' => 'monthly_conversation_limit_exceeded'];
                }
            }
        }

        // 2. Per-seller daily cap via seller_settings.daily_llm_cap (authoritative when not null;
        //    0 means explicitly unlimited and must NOT fall back to stale ai.{biz}.behavior cache!)
        //    or legacy ai.{biz}.behavior['daily_llm_cap'] when seller_settings.daily_llm_cap is null.
        $dailyCap = 0;
        $capFromSeller = null;
        if (SchemaGuard::hasTable('seller_settings') && SchemaGuard::hasColumn('seller_settings', 'daily_llm_cap')) {
            $capFromSeller = \App\Models\SellerSetting::forBusiness($businessId)->value('daily_llm_cap');
            if ($capFromSeller !== null) {
                $dailyCap = max(0, (int) $capFromSeller);
            }
        }
        if ($capFromSeller === null) {
            $behavior = (array) $this->settings->bizGet($businessId, "ai.{$businessId}.behavior", 'ai.behavior', []);
            $dailyCap = max(0, (int) ($behavior['daily_llm_cap'] ?? 0));
        }
        if ($dailyCap > 0 && SchemaGuard::hasTable('usage_meter')) {
            $today = Carbon::now('Asia/Dhaka')->toDateString();
            $todayRuns = (int) (UsageMeter::forBusiness($businessId)
                ->whereDate('period_date', $today)
                ->value('ai_runs_count') ?? 0);
            if ($todayRuns >= $dailyCap) {
                return ['allowed' => false, 'reason' => 'daily_cap_exceeded', 'limit' => $dailyCap, 'used' => $todayRuns];
            }
        }

        return ['allowed' => true, 'reason' => null];
    }

    /**
     * Record one LLM / STT / vision / embedding call into usage_meter and ai_usage_logs.
     *
     * @param  array<string, mixed>  $metrics
     */
    public function recordCall(int $businessId, array $metrics): void
    {
        $inTok = max(0, (int) ($metrics['input_tokens'] ?? 0));
        $outTok = max(0, (int) ($metrics['output_tokens'] ?? 0));
        $sttSeconds = max(0, (int) ($metrics['stt_seconds'] ?? 0));
        $visionCalls = max(0, (int) ($metrics['vision_calls'] ?? 0));
        $embedCalls = max(0, (int) ($metrics['embed_calls'] ?? 0));
        $costUsd = max(0.0, (float) ($metrics['cost_usd'] ?? 0.0));
        $costBdt = max(0.0, (float) ($metrics['cost_bdt'] ?? 0.0));
        $countAsRun = (bool) ($metrics['count_as_run'] ?? false);

        if (SchemaGuard::hasTable('usage_meter')) {
            $today = Carbon::now('Asia/Dhaka')->toDateString();
            $meter = UsageMeter::forBusiness($businessId)
                ->whereDate('period_date', $today)
                ->first();

            if (! $meter) {
                try {
                    $meter = UsageMeter::create([
                        'business_id' => $businessId,
                        'period_date' => $today,
                        'conversations_count' => 0,
                        'ai_runs_count' => 0,
                        'input_tokens' => 0,
                        'output_tokens' => 0,
                        'stt_seconds' => 0,
                        'vision_calls' => 0,
                        'embed_calls' => 0,
                        'cost_usd' => 0,
                        'cost_bdt' => 0,
                    ]);
                } catch (\Throwable) {
                    $meter = UsageMeter::forBusiness($businessId)
                        ->whereDate('period_date', $today)
                        ->first();
                }
            }

            if ($meter) {
                UsageMeter::whereKey($meter->id)->update([
                    'ai_runs_count' => DB::raw('ai_runs_count + '.($countAsRun ? 1 : 0)),
                    'input_tokens' => DB::raw('input_tokens + '.$inTok),
                    'output_tokens' => DB::raw('output_tokens + '.$outTok),
                    'stt_seconds' => DB::raw('stt_seconds + '.$sttSeconds),
                    'vision_calls' => DB::raw('vision_calls + '.$visionCalls),
                    'embed_calls' => DB::raw('embed_calls + '.$embedCalls),
                    'cost_usd' => DB::raw('cost_usd + '.number_format($costUsd, 6, '.', '')),
                    'cost_bdt' => DB::raw('cost_bdt + '.number_format($costBdt, 4, '.', '')),
                    'updated_at' => now(),
                ]);
            }
        }

        if (SchemaGuard::hasTable('ai_usage_logs')) {
            $row = [
                'business_id' => $businessId,
                'conversation_id' => $metrics['conversation_id'] ?? null,
                'task_type' => substr((string) ($metrics['task_type'] ?? 'light'), 0, 30),
                'provider' => substr((string) ($metrics['provider'] ?? 'gemini'), 0, 30),
                'model' => substr((string) ($metrics['model'] ?? ''), 0, 100),
                'fallback_used' => (bool) ($metrics['fallback_used'] ?? false),
                'status' => substr((string) ($metrics['status'] ?? 'ok'), 0, 30),
                'error_reason' => isset($metrics['error_reason']) ? substr((string) $metrics['error_reason'], 0, 120) : null,
                'input_tokens' => $inTok,
                'output_tokens' => $outTok,
                'total_tokens' => $inTok + $outTok,
                'latency_ms' => max(0, (int) ($metrics['latency_ms'] ?? 0)),
                'cost_usd' => $costUsd,
                'cost_bdt' => $costBdt,
                'created_at' => now(),
            ];
            if (SchemaGuard::hasColumn('ai_usage_logs', 'api_configuration_id') && isset($metrics['api_configuration_id'])) {
                $row['api_configuration_id'] = (int) $metrics['api_configuration_id'] ?: null;
            }
            if (SchemaGuard::hasColumn('ai_usage_logs', 'error_type') && isset($metrics['error_type'])) {
                $row['error_type'] = substr((string) $metrics['error_type'], 0, 40) ?: null;
            }
            AiUsageLog::create($row);
        }
    }
}
