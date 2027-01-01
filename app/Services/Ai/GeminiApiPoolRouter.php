<?php

namespace App\Services\Ai;

use App\Models\AiApiConfiguration;
use App\Models\AiApiFailoverEvent;
use App\Models\AiUsageLog;
use App\Services\Ai\DTO\LLMRequest;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Centralized Dynamic Multi-Gemini API Pool Router & Automatic Failover Engine.
 *
 * - Supports unlimited DB-backed Gemini API configurations (NO hardcoded slot limits).
 * - Automatic priority-based failover (default) or optional round-robin across healthy configs.
 * - Project-level quota grouping: skips sibling keys in the same exhausted Google project first.
 * - Smart error classification:
 *     * 401/403 auth_failed -> mark auth_failed, skip until re-verified, failover to next config
 *     * 404 invalid_model -> report model error immediately (never misclassify as quota exhaustion)
 *     * 400 malformed_request -> do not blindly rotate or mark quota exhausted
 *     * 429 quota_exhausted / rate_limited -> set bounded cooldown, extract real reset hint if present, failover
 *     * 5xx / timeout / network -> mark degraded with short cooldown, failover
 * - Never exposes raw API keys in responses, logs, or exceptions.
 */
class GeminiApiPoolRouter
{
    public const POLICY_PRIORITY_FAILOVER = 'priority_failover';

    public const POLICY_ROUND_ROBIN = 'round_robin';

    private const MAX_FAILOVER_HOPS = 12;

    public function __construct(private readonly AiConfigService $config) {}

    public function rotationPolicy(): string
    {
        $raw = (string) ($this->config->integration()['rotation_policy'] ?? self::POLICY_PRIORITY_FAILOVER);

        return in_array($raw, [self::POLICY_PRIORITY_FAILOVER, self::POLICY_ROUND_ROBIN], true)
            ? $raw
            : self::POLICY_PRIORITY_FAILOVER;
    }

    /**
     * Idempotently ensure the existing platform Gemini key is represented in `ai_api_configurations`
     * if the table exists and has zero rows yet.
     */
    public function ensureBootstrapped(): void
    {
        if (! SchemaGuard::hasTable('ai_api_configurations')) {
            return;
        }
        if (AiApiConfiguration::withTrashed()->where('provider', 'gemini')->exists()) {
            return;
        }
        $existingKey = $this->config->rawStoredGeminiKey();
        if ($existingKey === null) {
            return;
        }

        $model = $this->config->modelFor('light') ?: $this->config->modelFor('heavy') ?: 'gemini-3.5-flash-lite';
        $cfg = new AiApiConfiguration([
            'provider' => 'gemini',
            'display_name' => 'Gemini API 01',
            'account_label' => 'Primary Platform Account (Migrated)',
            'project_identifier' => null,
            'api_protocol' => AiApiConfiguration::PROTOCOL_INTERACTIONS,
            'endpoint_base' => 'https://generativelanguage.googleapis.com/v1beta',
            'default_model' => $model,
            'priority' => 1,
            'enabled' => true,
            'supports_vision' => true,
            'health_status' => AiApiConfiguration::HEALTH_HEALTHY,
            'daily_platform_cap' => 0,
            'monthly_platform_cap' => 0,
        ]);
        $cfg->setPlainApiKey($existingKey);
        $cfg->save();
    }

    /**
     * Select ordered eligible Gemini API configurations for a task.
     *
     * @return list<AiApiConfiguration>
     */
    public function selectEligibleConfigs(bool $requiresVision = false): array
    {
        if (! SchemaGuard::hasTable('ai_api_configurations')) {
            return [];
        }
        $this->ensureBootstrapped();

        /** @var Collection<int, AiApiConfiguration> $all */
        $all = AiApiConfiguration::where('provider', 'gemini')
            ->where('enabled', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        if ($all->isEmpty()) {
            return [];
        }

        $todayUsage = $this->usageCountsByApi('today');
        $monthUsage = $this->usageCountsByApi('month');

        // Identify Google projects currently in active quota_exhausted cooldown so failover prefers DIFFERENT projects first!
        $exhaustedProjects = [];
        foreach ($all as $c) {
            $proj = trim((string) ($c->project_identifier ?? ''));
            if ($proj !== '' && $c->health_status === AiApiConfiguration::HEALTH_QUOTA_EXHAUSTED && $c->isInActiveCooldown()) {
                $exhaustedProjects[strtolower($proj)] = true;
            }
        }

        $primaryPool = [];
        $secondaryPool = [];

        foreach ($all as $c) {
            if ($requiresVision && ! $c->supports_vision) {
                continue;
            }
            if ($c->decryptedApiKey() === null) {
                continue;
            }
            // Skip auth_failed until admin edits/re-tests the key
            if ($c->health_status === AiApiConfiguration::HEALTH_AUTH_FAILED) {
                continue;
            }
            // Enforce admin-configured platform safety caps (0 = unlimited)
            if ($c->daily_platform_cap > 0 && ($todayUsage[$c->id] ?? 0) >= $c->daily_platform_cap) {
                continue;
            }
            if ($c->monthly_platform_cap > 0 && ($monthUsage[$c->id] ?? 0) >= $c->monthly_platform_cap) {
                continue;
            }
            // Skip configs in active cooldown
            if ($c->isInActiveCooldown()) {
                continue;
            }

            $projKey = strtolower(trim((string) ($c->project_identifier ?? '')));
            if ($projKey !== '' && isset($exhaustedProjects[$projKey])) {
                // Same project as a recently quota-exhausted key: deprioritize behind healthy different projects
                $secondaryPool[] = $c;
            } else {
                $primaryPool[] = $c;
            }
        }

        // Optional Round-Robin rotation among healthy primary pool configs when configured by platform admin
        if ($this->rotationPolicy() === self::POLICY_ROUND_ROBIN && count($primaryPool) > 1) {
            $idx = ((int) Cache::increment('ai:gemini_pool:rr_cursor')) % count($primaryPool);
            $primaryPool = array_merge(array_slice($primaryPool, $idx), array_slice($primaryPool, 0, $idx));
        }

        return array_slice(array_merge($primaryPool, $secondaryPool), 0, self::MAX_FAILOVER_HOPS);
    }

    /**
     * Execute a Gemini provider operation across the dynamic API pool with automatic failover.
     *
     * The $executor callback receives (AiApiConfiguration $cfg, string $plainKey) and MUST return:
     *   [
     *     'ok' => bool,
     *     'http_status' => int,
     *     'error_reason' => ?string,
     *     'error_message' => ?string,
     *     'latency_ms' => int,
     *     'result' => mixed,
     *   ]
     *
     * @param  Closure(AiApiConfiguration, string): array<string, mixed>  $executor
     * @return array{ok: bool, result: mixed, api_configuration_id: ?int, error_reason: ?string, error_type: ?string, http_status: int, failover_attempts: int, trace: list<array<string, mixed>>}
     */
    public function executeWithFailover(
        string $taskType,
        string $model,
        bool $requiresVision,
        Closure $executor,
        ?int $businessId = null,
        ?int $conversationId = null,
        bool $isTest = false,
        ?array $overrideConfigs = null,
    ): array {
        $configs = $overrideConfigs ?? $this->selectEligibleConfigs($requiresVision);

        if ($configs === []) {
            // Emergency backward-compatible fallback ONLY when the pool table is not migrated yet
            // or has zero Gemini rows at all — NEVER bypass admin disable or active cooldowns!
            $hasConfiguredPoolRows = SchemaGuard::hasTable('ai_api_configurations')
                && AiApiConfiguration::where('provider', 'gemini')->exists();
            $fallbackKey = $hasConfiguredPoolRows ? null : $this->config->rawStoredGeminiKey();
            if ($fallbackKey !== null) {
                $virtual = new AiApiConfiguration([
                    'provider' => 'gemini',
                    'display_name' => 'Legacy Fallback Key',
                    'api_protocol' => AiApiConfiguration::PROTOCOL_INTERACTIONS,
                    'default_model' => $model,
                    'enabled' => true,
                ]);
                $res = $executor($virtual, $fallbackKey);

                return [
                    'ok' => (bool) ($res['ok'] ?? false),
                    'result' => $res['result'] ?? null,
                    'api_configuration_id' => null,
                    'error_reason' => $res['error_reason'] ?? null,
                    'error_type' => ! empty($res['ok']) ? null : $this->classifyError((int) ($res['http_status'] ?? 0), (string) ($res['error_reason'] ?? ''), (string) ($res['error_message'] ?? ''))['type'],
                    'http_status' => (int) ($res['http_status'] ?? 0),
                    'failover_attempts' => 0,
                    'trace' => [],
                ];
            }

            return [
                'ok' => false,
                'result' => null,
                'api_configuration_id' => null,
                'error_reason' => 'no_eligible_gemini_api',
                'error_type' => 'pool_exhausted',
                'http_status' => 0,
                'failover_attempts' => 0,
                'trace' => [],
            ];
        }

        $trace = [];
        $prevFailed = null;
        $failoverCount = 0;
        $lastErrorReason = 'request_failed';
        $lastErrorType = 'provider_error';
        $lastHttpStatus = 0;
        $lastResult = null;
        $lastApiId = null;
        $exhaustedProjectsInCall = [];

        foreach ($configs as $idx => $cfg) {
            $projNorm = strtolower(trim((string) ($cfg->project_identifier ?? '')));
            if ($projNorm !== '' && isset($exhaustedProjectsInCall[$projNorm])) {
                $trace[] = [
                    'api_id' => $cfg->id,
                    'display_name' => $cfg->display_name,
                    'priority' => $cfg->priority,
                    'status' => 'skipped_same_project_quota',
                    'project_identifier' => $cfg->project_identifier,
                ];
                continue;
            }

            $plainKey = $cfg->decryptedApiKey();
            if ($plainKey === null) {
                continue;
            }

            $out = $executor($cfg, $plainKey);
            $ok = (bool) ($out['ok'] ?? false);
            $httpStatus = (int) ($out['http_status'] ?? ($ok ? 200 : 0));
            $latencyMs = max(0, (int) ($out['latency_ms'] ?? 0));
            $errReason = isset($out['error_reason']) ? (string) $out['error_reason'] : null;
            $errMessage = isset($out['error_message']) ? (string) $out['error_message'] : '';

            $lastApiId = $cfg->id ? (int) $cfg->id : null;
            $lastResult = $out['result'] ?? null;
            $lastHttpStatus = $httpStatus;

            if ($ok) {
                if (! $isTest && $cfg->exists) {
                    $this->recordConfigSuccess($cfg, $latencyMs);
                }
                if ($prevFailed !== null) {
                    $failoverCount++;
                    $this->logFailoverEvent(
                        businessId: $businessId,
                        conversationId: $conversationId,
                        taskType: $taskType,
                        model: $model,
                        fromApiId: $prevFailed['api_id'],
                        toApiId: $cfg->id ? (int) $cfg->id : null,
                        triggerErrorType: $prevFailed['error_type'],
                        httpStatus: $prevFailed['http_status'],
                        errorSummary: $prevFailed['error_summary'],
                        succeeded: true,
                        latencyMs: $latencyMs,
                        isTest: $isTest,
                    );
                }
                $trace[] = [
                    'api_id' => $cfg->id,
                    'display_name' => $cfg->display_name,
                    'priority' => $cfg->priority,
                    'status' => 'ok',
                    'http_status' => $httpStatus,
                    'latency_ms' => $latencyMs,
                ];

                return [
                    'ok' => true,
                    'result' => $lastResult,
                    'api_configuration_id' => $lastApiId,
                    'error_reason' => null,
                    'error_type' => null,
                    'http_status' => $httpStatus,
                    'failover_attempts' => $failoverCount,
                    'trace' => $trace,
                ];
            }

            $classified = $this->classifyError($httpStatus, (string) $errReason, $errMessage);
            $lastErrorReason = $errReason ?: $classified['type'];
            $lastErrorType = $classified['type'];

            if (! $isTest && $cfg->exists) {
                $this->recordConfigFailure($cfg, $classified, $httpStatus, $errMessage ?: (string) $errReason, $latencyMs);
            }

            $trace[] = [
                'api_id' => $cfg->id,
                'display_name' => $cfg->display_name,
                'priority' => $cfg->priority,
                'status' => 'failed',
                'error_type' => $classified['type'],
                'http_status' => $httpStatus,
                'latency_ms' => $latencyMs,
                'should_failover' => $classified['failover'],
                'error_summary' => $this->safeErrorSnippet($errMessage ?: (string) $errReason),
            ];

            // If we already failed over from an earlier key and THIS hop also failed, record the failed hop
            if ($prevFailed !== null) {
                $failoverCount++;
                $this->logFailoverEvent(
                    businessId: $businessId,
                    conversationId: $conversationId,
                    taskType: $taskType,
                    model: $model,
                    fromApiId: $prevFailed['api_id'],
                    toApiId: $cfg->id ? (int) $cfg->id : null,
                    triggerErrorType: $prevFailed['error_type'],
                    httpStatus: $httpStatus,
                    errorSummary: $this->safeErrorSnippet($errMessage ?: (string) $errReason),
                    succeeded: false,
                    latencyMs: $latencyMs,
                    isTest: $isTest,
                );
            }

            // Do NOT rotate blindly on invalid_model or malformed_request!
            if (! $classified['failover']) {
                break;
            }

            if (in_array($classified['type'], ['quota_exhausted', 'rate_limited'], true)) {
                $failedProjNorm = strtolower(trim((string) ($cfg->project_identifier ?? '')));
                if ($failedProjNorm !== '') {
                    $exhaustedProjectsInCall[$failedProjNorm] = true;
                }
            }

            $prevFailed = [
                'api_id' => $cfg->id ? (int) $cfg->id : null,
                'error_type' => $classified['type'],
                'http_status' => $httpStatus,
                'error_summary' => $this->safeErrorSnippet($errMessage ?: (string) $errReason),
            ];
        }

        // If the last eligible config failed and no next config existed, record final exhausted failover event
        if ($prevFailed !== null && count($configs) === 1 && in_array($prevFailed['error_type'], ['quota_exhausted', 'rate_limited', 'temporary_failure', 'timeout', 'auth_failed'], true)) {
            $this->logFailoverEvent(
                businessId: $businessId,
                conversationId: $conversationId,
                taskType: $taskType,
                model: $model,
                fromApiId: $prevFailed['api_id'],
                toApiId: null,
                triggerErrorType: $prevFailed['error_type'],
                httpStatus: $prevFailed['http_status'],
                errorSummary: 'No remaining healthy Gemini API available: '.$prevFailed['error_summary'],
                succeeded: false,
                latencyMs: 0,
                isTest: $isTest,
            );
        }

        return [
            'ok' => false,
            'result' => $lastResult,
            'api_configuration_id' => $lastApiId,
            'error_reason' => $lastErrorReason,
            'error_type' => $lastErrorType,
            'http_status' => $lastHttpStatus,
            'failover_attempts' => $failoverCount,
            'trace' => $trace,
        ];
    }

    /**
     * Classify a Gemini provider error into exact health, cooldown, and failover policy.
     *
     * @return array{type: string, health: ?string, failover: bool, cooldown_seconds: int, reset_hint: ?string}
     */
    public function classifyError(int $httpStatus, string $errorReason, string $rawMessage = ''): array
    {
        $combined = strtolower($errorReason.' '.$rawMessage);

        // Extract real provider reset timing if present (e.g. "retry in 17h39m6s" or "retry in 42s")
        $resetHint = null;
        if (preg_match('/retry\s+in\s+([0-9]+(?:h|m|s)(?:[0-9]+(?:m|s))*)/i', $rawMessage, $rm)) {
            $resetHint = 'Retry in '.$rm[1];
        }

        // 1. Auth failures (401 / 403 / invalid key) -> skip until fixed, failover to next config!
        if (
            in_array($httpStatus, [401, 403], true)
            || str_contains($combined, 'api_key_invalid')
            || str_contains($combined, 'api key not valid')
            || str_contains($combined, 'permission_denied')
            || str_contains($combined, 'unauthenticated')
        ) {
            return [
                'type' => 'auth_failed',
                'health' => AiApiConfiguration::HEALTH_AUTH_FAILED,
                'failover' => true,
                'cooldown_seconds' => 0,
                'reset_hint' => null,
            ];
        }

        // 2. Invalid model (404 / model not found / unsupported) -> DO NOT treat as quota exhaustion or retry 10 keys blindly
        if (
            $httpStatus === 404
            || str_contains($combined, 'model not found')
            || str_contains($combined, 'is not found for api version')
            || str_contains($combined, 'not supported for')
            || str_contains($combined, 'invalid model')
        ) {
            return [
                'type' => 'invalid_model',
                'health' => null,
                'failover' => false,
                'cooldown_seconds' => 0,
                'reset_hint' => null,
            ];
        }

        // 3. Quota exhausted / 429 rate limits
        if ($httpStatus === 429 || str_contains($combined, 'resource_exhausted') || str_contains($combined, 'rate limit') || str_contains($combined, 'quota')) {
            $isDailyQuota = str_contains($combined, 'per day')
                || str_contains($combined, 'daily')
                || str_contains($combined, 'quota exceeded')
                || ($resetHint !== null && str_contains(strtolower($resetHint), 'h'));

            if ($isDailyQuota) {
                return [
                    'type' => 'quota_exhausted',
                    'health' => AiApiConfiguration::HEALTH_QUOTA_EXHAUSTED,
                    'failover' => true,
                    'cooldown_seconds' => 1800, // 30m safe recheck window (or until admin re-tests)
                    'reset_hint' => $resetHint,
                ];
            }

            return [
                'type' => 'rate_limited',
                'health' => AiApiConfiguration::HEALTH_RATE_LIMITED,
                'failover' => true,
                'cooldown_seconds' => 60, // 1m RPM cooldown
                'reset_hint' => $resetHint,
            ];
        }

        // 4. Malformed 400 request -> NOT quota exhaustion, do not rotate blindly
        if ($httpStatus === 400) {
            return [
                'type' => 'malformed_request',
                'health' => null,
                'failover' => false,
                'cooldown_seconds' => 0,
                'reset_hint' => null,
            ];
        }

        // 5. Temporary 5xx / timeout / network errors -> degraded + short cooldown + failover
        if ($httpStatus >= 500 || str_contains($combined, 'timeout') || str_contains($combined, 'timed out') || str_contains($combined, 'network_error') || $httpStatus === 0) {
            return [
                'type' => str_contains($combined, 'timeout') || str_contains($combined, 'timed out') ? 'timeout' : 'temporary_failure',
                'health' => AiApiConfiguration::HEALTH_DEGRADED,
                'failover' => true,
                'cooldown_seconds' => 45,
                'reset_hint' => null,
            ];
        }

        return [
            'type' => 'provider_error',
            'health' => AiApiConfiguration::HEALTH_DEGRADED,
            'failover' => true,
            'cooldown_seconds' => 30,
            'reset_hint' => null,
        ];
    }

    /**
     * Live single-API test (works both BEFORE saving via raw key AND on any saved AiApiConfiguration).
     * Never exposes the raw key.
     *
     * @return array<string, mixed>
     */
    public function testLiveCredentials(
        string $plainKey,
        string $model,
        string $protocol = AiApiConfiguration::PROTOCOL_INTERACTIONS,
        ?string $endpointBase = null,
        ?AiApiConfiguration $savedConfig = null,
    ): array {
        $key = trim($plainKey);
        $model = trim($model);
        if ($key === '') {
            return ['ok' => false, 'http_status' => 0, 'latency_ms' => 0, 'error_type' => 'auth_failed', 'detail' => 'API key is required.'];
        }
        if ($model === '') {
            return ['ok' => false, 'http_status' => 0, 'latency_ms' => 0, 'error_type' => 'invalid_model', 'detail' => 'Model identifier is required.'];
        }

        $base = rtrim($endpointBase ?: 'https://generativelanguage.googleapis.com/v1beta', '/');
        $started = hrtime(true);

        try {
            if ($protocol === AiApiConfiguration::PROTOCOL_GENERATE_CONTENT) {
                $url = $base.'/models/'.rawurlencode($model).':generateContent';
                $res = Http::timeout(15)->connectTimeout(6)
                    ->withHeaders(['x-goog-api-key' => $key])
                    ->acceptJson()
                    ->post($url, [
                        'contents' => [['parts' => [['text' => 'Reply with one word: OK']]]],
                        'generationConfig' => ['temperature' => 0, 'maxOutputTokens' => 16],
                    ]);
            } else {
                $url = $base.'/interactions';
                $res = Http::timeout(15)->connectTimeout(6)
                    ->withHeaders(['x-goog-api-key' => $key])
                    ->acceptJson()
                    ->post($url, [
                        'model' => $model,
                        'input' => 'Reply with one word: OK',
                        'generation_config' => ['temperature' => 0, 'max_output_tokens' => 16],
                    ]);
            }
        } catch (\Throwable $e) {
            $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);
            $safeErr = $this->safeErrorSnippet($e->getMessage());
            $this->updateTestOutcome($savedConfig, false, 0, $latencyMs, 'timeout', $safeErr);

            return [
                'ok' => false,
                'provider' => 'gemini',
                'model' => $model,
                'api_name' => $savedConfig?->display_name ?? 'Unsaved Configuration',
                'http_status' => 0,
                'latency_ms' => $latencyMs,
                'error_type' => 'network_error',
                'detail' => 'Connection error: '.$safeErr,
                'tested_at' => now()->toIso8601String(),
            ];
        }

        $latencyMs = (int) round((hrtime(true) - $started) / 1_000_000);
        $status = $res->status();
        $body = (array) $res->json();

        if ($res->successful()) {
            $inTok = (int) ($body['usage']['total_input_tokens'] ?? $body['usage']['input_tokens'] ?? $body['usageMetadata']['promptTokenCount'] ?? 0);
            $outTok = (int) ($body['usage']['total_output_tokens'] ?? $body['usage']['output_tokens'] ?? $body['usageMetadata']['candidatesTokenCount'] ?? 0);
            $this->updateTestOutcome($savedConfig, true, $status, $latencyMs, null, null);

            return [
                'ok' => true,
                'provider' => 'gemini',
                'model' => $model,
                'api_name' => $savedConfig?->display_name ?? 'Unsaved Configuration',
                'http_status' => $status,
                'latency_ms' => $latencyMs,
                'input_tokens' => $inTok,
                'output_tokens' => $outTok,
                'detail' => "Connected to {$model} (HTTP {$status}, {$latencyMs} ms)",
                'tested_at' => now()->toIso8601String(),
            ];
        }

        $errNode = is_array($body['error'] ?? null)
            ? $body['error']
            : (is_array($body[0]['error'] ?? null) ? $body[0]['error'] : []);
        $errReasonCode = (string) ($errNode['details'][0]['reason'] ?? $errNode['status'] ?? $errNode['code'] ?? '');
        $rawMsg = trim((string) ($errNode['message'] ?? $body['message'] ?? ''));
        if ($rawMsg === '') {
            $rawMsg = trim(substr((string) $res->body(), 0, 240)) ?: ('HTTP '.$status);
        }
        $classified = $this->classifyError($status, trim('http_'.$status.' '.$errReasonCode), $rawMsg);
        $safeErr = $this->safeErrorSnippet($rawMsg);
        $this->updateTestOutcome($savedConfig, false, $status, $latencyMs, $classified['type'], $safeErr, $classified);

        return [
            'ok' => false,
            'provider' => 'gemini',
            'model' => $model,
            'api_name' => $savedConfig?->display_name ?? 'Unsaved Configuration',
            'http_status' => $status,
            'latency_ms' => $latencyMs,
            'error_type' => $classified['type'],
            'reset_hint' => $classified['reset_hint'],
            'detail' => "HTTP {$status} ({$classified['type']}): {$safeErr}",
            'tested_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Controlled Full API Pool & Failover Test (Section 9B).
     * Never exhausts real provider quotas or messages any real customer!
     *
     * @return array<string, mixed>
     */
    public function runControlledPoolTest(bool $includeLiveProbe = true): array
    {
        $this->ensureBootstrapped();
        $enabledConfigs = AiApiConfiguration::where('provider', 'gemini')
            ->where('enabled', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->get()
            ->all();

        $steps = [];

        // Step 1: Verify eligible candidate ordering & project grouping
        $eligible = $this->selectEligibleConfigs(false);
        $steps[] = [
            'name' => 'Pool Discovery & Priority Order',
            'ok' => count($enabledConfigs) > 0,
            'detail' => count($enabledConfigs).' enabled API(s) configured; '.count($eligible).' currently eligible (not in cooldown/cap/auth_failed).',
            'ordered_apis' => array_map(fn (AiApiConfiguration $c) => [
                'id' => $c->id,
                'name' => $c->display_name,
                'priority' => $c->priority,
                'project' => $c->project_identifier,
                'health' => $c->effectiveHealthStatus(),
            ], $eligible),
        ];

        // Step 2: Controlled simulated failover test (429 on #1 -> 503 on #2 -> 200 on #3 or virtual)
        // Uses controlled synthetic responses ONLY for routing verification, never wasting real quota!
        $simConfigs = $eligible !== [] ? $eligible : $enabledConfigs;
        $simNote = 'Simulated controlled failover across active pool order';
        if (count($simConfigs) < 2) {
            // Create ephemeral in-memory configs ONLY for routing logic verification when <2 real APIs exist
            $simNote = 'Only '.count($simConfigs).' active API configured; verified router failover chain using ephemeral test slots.';
            $ephemeral = [];
            for ($i = 1; $i <= 3; $i++) {
                $v = new AiApiConfiguration([
                    'display_name' => "Sim Slot {$i}",
                    'priority' => $i,
                    'enabled' => true,
                    'default_model' => 'gemini-3.5-flash-lite',
                ]);
                $v->id = 0;
                $v->setPlainApiKey('sim-key-slot-'.$i);
                $ephemeral[] = $v;
            }
            $simConfigs = $ephemeral;
        }

        $hopIdx = 0;
        $simRun = $this->executeWithFailover(
            taskType: 'pool_test',
            model: $this->config->modelFor('light') ?: 'gemini-3.5-flash-lite',
            requiresVision: false,
            executor: function (AiApiConfiguration $cfg) use (&$hopIdx, $simConfigs): array {
                $hopIdx++;
                $total = count($simConfigs);
                if ($hopIdx === 1 && $total >= 2) {
                    return ['ok' => false, 'http_status' => 429, 'error_reason' => 'http_429', 'error_message' => 'Simulated 429 quota exceeded per day', 'latency_ms' => 12];
                }
                if ($hopIdx === 2 && $total >= 3) {
                    return ['ok' => false, 'http_status' => 503, 'error_reason' => 'http_503', 'error_message' => 'Simulated 503 temporary provider unavailable', 'latency_ms' => 15];
                }

                return ['ok' => true, 'http_status' => 200, 'latency_ms' => 18, 'result' => 'SIMULATED_OK'];
            },
            isTest: true,
            overrideConfigs: $simConfigs,
        );

        $steps[] = [
            'name' => 'Controlled Automatic Failover Simulation (429 → 503 → Recovery)',
            'ok' => $simRun['ok'] && $simRun['failover_attempts'] >= 1,
            'detail' => $simNote.' (failover hops: '.$simRun['failover_attempts'].')',
            'trace' => $simRun['trace'],
        ];

        // Step 3: Optional single safe live probe of the highest-priority eligible API
        $liveStep = null;
        if ($includeLiveProbe && $eligible !== []) {
            $first = $eligible[0];
            $plain = $first->decryptedApiKey();
            if ($plain !== null) {
                $probe = $this->testLiveCredentials(
                    $plain,
                    $first->default_model ?: ($this->config->modelFor('light') ?: 'gemini-3.5-flash-lite'),
                    $first->api_protocol ?: AiApiConfiguration::PROTOCOL_INTERACTIONS,
                    $first->endpoint_base,
                    $first,
                );
                $liveStep = [
                    'name' => 'Live Primary API Probe ('.$first->display_name.')',
                    'ok' => (bool) $probe['ok'],
                    'detail' => (string) ($probe['detail'] ?? ''),
                    'http_status' => $probe['http_status'] ?? 0,
                    'latency_ms' => $probe['latency_ms'] ?? 0,
                ];
                $steps[] = $liveStep;
            }
        }

        $allPassed = collect($steps)->every(fn ($s) => (bool) $s['ok']);

        return [
            'ok' => $allPassed,
            'rotation_policy' => $this->rotationPolicy(),
            'tested_at' => now()->toIso8601String(),
            'steps' => $steps,
        ];
    }

    /** @return array<int, int> api_configuration_id => request count */
    public function usageCountsByApi(string $window): array
    {
        if (! SchemaGuard::hasTable('ai_usage_logs') || ! SchemaGuard::hasColumn('ai_usage_logs', 'api_configuration_id')) {
            return [];
        }
        $since = $window === 'month'
            ? Carbon::now('Asia/Dhaka')->startOfMonth()->utc()
            : Carbon::now('Asia/Dhaka')->startOfDay()->utc();

        return AiUsageLog::whereNotNull('api_configuration_id')
            ->where('created_at', '>=', $since)
            ->select('api_configuration_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('api_configuration_id')
            ->pluck('cnt', 'api_configuration_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    private function recordConfigSuccess(AiApiConfiguration $cfg, int $latencyMs): void
    {
        $prevTotal = (int) $cfg->total_requests;
        $prevAvg = (int) $cfg->avg_latency_ms;
        $newTotal = $prevTotal + 1;
        $newAvg = $latencyMs > 0
            ? (int) round((($prevAvg * min($prevTotal, 50)) + $latencyMs) / (min($prevTotal, 50) + 1))
            : $prevAvg;

        $cfg->total_requests = $newTotal;
        $cfg->successful_requests = (int) $cfg->successful_requests + 1;
        $cfg->avg_latency_ms = $newAvg;
        $cfg->health_status = AiApiConfiguration::HEALTH_HEALTHY;
        $cfg->cooldown_until = null;
        $cfg->last_used_at = now();
        $cfg->last_success_at = now();
        $cfg->last_error_code = null;
        $cfg->last_error_message = null;
        $cfg->quota_reset_hint = null;
        $cfg->save();
    }

    /** @param array{type: string, health: ?string, failover: bool, cooldown_seconds: int, reset_hint: ?string} $classified */
    private function recordConfigFailure(AiApiConfiguration $cfg, array $classified, int $httpStatus, string $errMsg, int $latencyMs): void
    {
        $cfg->total_requests = (int) $cfg->total_requests + 1;
        $cfg->failed_requests = (int) $cfg->failed_requests + 1;
        if ($classified['type'] === 'rate_limited') {
            $cfg->rate_limit_failures = (int) $cfg->rate_limit_failures + 1;
            $cfg->last_quota_error_at = now();
        } elseif ($classified['type'] === 'quota_exhausted') {
            $cfg->rate_limit_failures = (int) $cfg->rate_limit_failures + 1;
            $cfg->quota_exhausted_events = (int) $cfg->quota_exhausted_events + 1;
            $cfg->last_quota_error_at = now();
        }

        if ($classified['health'] !== null) {
            $cfg->health_status = $classified['health'];
        }
        if ($classified['cooldown_seconds'] > 0) {
            $cfg->cooldown_until = now()->addSeconds($classified['cooldown_seconds']);
        }
        if ($classified['reset_hint'] !== null) {
            $cfg->quota_reset_hint = $classified['reset_hint'];
        }

        $cfg->last_used_at = now();
        $cfg->last_failure_at = now();
        $cfg->last_error_code = $classified['type'].($httpStatus > 0 ? ':'.$httpStatus : '');
        $cfg->last_error_message = $this->safeErrorSnippet($errMsg);
        $cfg->save();
    }

    /** @param array<string, mixed>|null $classified */
    private function updateTestOutcome(
        ?AiApiConfiguration $cfg,
        bool $ok,
        int $httpStatus,
        int $latencyMs,
        ?string $errorType,
        ?string $errorMsg,
        ?array $classified = null,
    ): void {
        if (! $cfg || ! $cfg->exists) {
            return;
        }
        $cfg->last_tested_at = now();
        $cfg->last_test_status = $ok ? 'ok' : ($errorType ?: 'failed');
        $cfg->last_test_http_status = $httpStatus ?: null;
        $cfg->last_test_latency_ms = $latencyMs;
        $cfg->last_test_error = $ok ? null : $this->safeErrorSnippet((string) $errorMsg);

        if ($ok) {
            $cfg->health_status = $cfg->enabled ? AiApiConfiguration::HEALTH_HEALTHY : AiApiConfiguration::HEALTH_DISABLED;
            $cfg->cooldown_until = null;
            $cfg->last_error_code = null;
            $cfg->last_error_message = null;
            $cfg->quota_reset_hint = null;
        } elseif ($classified !== null && ! empty($classified['health'])) {
            $cfg->health_status = (string) $classified['health'];
            if (! empty($classified['cooldown_seconds'])) {
                $cfg->cooldown_until = now()->addSeconds((int) $classified['cooldown_seconds']);
            }
            if (! empty($classified['reset_hint'])) {
                $cfg->quota_reset_hint = (string) $classified['reset_hint'];
            }
            $cfg->last_error_code = (string) $classified['type'];
            $cfg->last_error_message = $this->safeErrorSnippet((string) $errorMsg);
            if (in_array($classified['type'], ['quota_exhausted', 'rate_limited'], true)) {
                $cfg->last_quota_error_at = now();
            }
        }
        $cfg->save();
    }

    private function logFailoverEvent(
        ?int $businessId,
        ?int $conversationId,
        string $taskType,
        string $model,
        ?int $fromApiId,
        ?int $toApiId,
        string $triggerErrorType,
        ?int $httpStatus,
        string $errorSummary,
        bool $succeeded,
        int $latencyMs,
        bool $isTest,
    ): void {
        if (! SchemaGuard::hasTable('ai_api_failover_events')) {
            return;
        }
        try {
            AiApiFailoverEvent::create([
                'business_id' => $businessId,
                'conversation_id' => $conversationId,
                'task_type' => substr($taskType, 0, 32),
                'model_identifier' => substr($model, 0, 120),
                'from_api_configuration_id' => $fromApiId,
                'to_api_configuration_id' => $toApiId,
                'trigger_error_type' => substr($triggerErrorType, 0, 40),
                'http_status' => $httpStatus ?: null,
                'error_summary' => $this->safeErrorSnippet($errorSummary),
                'succeeded' => $succeeded,
                'is_test' => $isTest,
                'latency_ms' => max(0, $latencyMs),
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
        }
    }

    private function safeErrorSnippet(string $raw): string
    {
        // Strip any accidental API key pattern (AIza...) or bearer token before storing/displaying!
        $clean = preg_replace('/AIza[0-9A-Za-z\-_]{20,}/', '[REDACTED_KEY]', $raw) ?? $raw;
        $clean = preg_replace('/Bearer\s+[A-Za-z0-9\.\-_]+/i', 'Bearer [REDACTED]', $clean) ?? $clean;

        return mb_substr(trim($clean), 0, 280, 'UTF-8');
    }
}
