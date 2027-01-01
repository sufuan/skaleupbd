<?php

namespace App\Services\Ai\Clients;

use App\Models\AiApiConfiguration;
use App\Services\Ai\AiConfigService;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\Ai\GeminiApiPoolRouter;
use Illuminate\Support\Facades\Http;

/**
 * Google Gemini client powered by the centralized Dynamic GeminiApiPoolRouter.
 *
 * - Automatically selects the highest-priority healthy Gemini API configuration
 *   and fails over seamlessly across the entire pool on 429 / quota / 5xx / timeout.
 * - Preserves the working Interactions API (v1beta/interactions) for text/JSON,
 *   generateContent for multimodal image/audio inputs, and embedContent for embeddings.
 * - Returns apiConfigurationId, errorType, and failoverAttempts on every response
 *   so UsageMeterService records exact per-API usage & cost.
 */
class GeminiClient
{
    private const DEFAULT_V1BETA_BASE = 'https://generativelanguage.googleapis.com/v1beta';

    public function __construct(
        private readonly AiConfigService $config,
        private readonly GeminiApiPoolRouter $pool,
    ) {}

    public function generate(LLMRequest $request, string $model, bool $fallbackUsed = false): LLMResponse
    {
        if ($model === '') {
            return LLMResponse::failure('gemini', $model, 'missing_model', 0, $fallbackUsed, null, 'invalid_model');
        }

        $input = $request->systemPrompt !== null && trim($request->systemPrompt) !== ''
            ? $request->systemPrompt."\n\n".$request->prompt
            : $request->prompt;

        $temperature = $request->temperature ?? $this->config->temperature();
        $maxTokens = $request->maxOutputTokens ?? $this->config->maxOutputTokens();
        $timeoutSec = in_array($request->taskType, ['heavy', 'vision', 'training'], true) ? 35 : 20;

        $poolOut = $this->pool->executeWithFailover(
            taskType: $request->taskType,
            model: $model,
            requiresVision: false,
            businessId: $request->businessId,
            conversationId: $request->conversationId,
            executor: function (AiApiConfiguration $cfg, string $key) use ($model, $input, $temperature, $maxTokens, $timeoutSec): array {
                $started = hrtime(true);
                $base = rtrim($cfg->endpoint_base ?: self::DEFAULT_V1BETA_BASE, '/');
                $protocol = $cfg->api_protocol ?: AiApiConfiguration::PROTOCOL_INTERACTIONS;

                try {
                    if ($protocol === AiApiConfiguration::PROTOCOL_GENERATE_CONTENT) {
                        $url = $base.'/models/'.rawurlencode($model).':generateContent';
                        $res = Http::timeout($timeoutSec)
                            ->connectTimeout(6)
                            ->withHeaders(['x-goog-api-key' => $key])
                            ->acceptJson()
                            ->post($url, [
                                'contents' => [['parts' => [['text' => $input]]]],
                                'generationConfig' => [
                                    'temperature' => $temperature,
                                    'maxOutputTokens' => $maxTokens,
                                ],
                            ]);
                    } else {
                        $url = $base.'/interactions';
                        $res = Http::timeout($timeoutSec)
                            ->connectTimeout(6)
                            ->withHeaders(['x-goog-api-key' => $key])
                            ->acceptJson()
                            ->post($url, [
                                'model' => $model,
                                'input' => $input,
                                'generation_config' => [
                                    'temperature' => $temperature,
                                    'max_output_tokens' => $maxTokens,
                                ],
                            ]);
                    }
                } catch (\Throwable $e) {
                    return [
                        'ok' => false,
                        'http_status' => 0,
                        'error_reason' => 'network_error',
                        'error_message' => mb_substr($e->getMessage(), 0, 200),
                        'latency_ms' => $this->elapsedMs($started),
                        'result' => null,
                    ];
                }

                $latency = $this->elapsedMs($started);
                $body = (array) $res->json();
                if (! $res->successful()) {
                    return [
                        'ok' => false,
                        'http_status' => $res->status(),
                        'error_reason' => 'http_'.$res->status(),
                        'error_message' => (string) ($body['error']['message'] ?? $body['message'] ?? ('HTTP '.$res->status())),
                        'latency_ms' => $latency,
                        'result' => null,
                    ];
                }

                $text = $this->extractInteractionsText($body);
                if ($text === '') {
                    return [
                        'ok' => false,
                        'http_status' => $res->status(),
                        'error_reason' => 'empty_response',
                        'error_message' => 'Empty text returned by Gemini',
                        'latency_ms' => $latency,
                        'result' => null,
                    ];
                }

                $inTok = (int) ($body['usage']['total_input_tokens'] ?? $body['usage']['input_tokens'] ?? $body['usageMetadata']['promptTokenCount'] ?? 0);
                $outTok = (int) ($body['usage']['total_output_tokens'] ?? $body['usage']['output_tokens'] ?? $body['usageMetadata']['candidatesTokenCount'] ?? 0);

                return [
                    'ok' => true,
                    'http_status' => $res->status(),
                    'error_reason' => null,
                    'error_message' => null,
                    'latency_ms' => $latency,
                    'result' => ['text' => $text, 'in_tok' => $inTok, 'out_tok' => $outTok, 'latency' => $latency],
                ];
            },
        );

        if (! $poolOut['ok'] || ! is_array($poolOut['result'])) {
            return LLMResponse::failure(
                provider: 'gemini',
                model: $model,
                reason: (string) ($poolOut['error_reason'] ?? 'request_failed'),
                latencyMs: 0,
                fallbackUsed: $fallbackUsed || $poolOut['failover_attempts'] > 0,
                apiConfigurationId: $poolOut['api_configuration_id'],
                errorType: $poolOut['error_type'],
                failoverAttempts: $poolOut['failover_attempts'],
            );
        }

        $r = $poolOut['result'];
        $cost = $this->config->estimateCost($model, (int) $r['in_tok'], (int) $r['out_tok']);

        return $this->finalize(
            request: $request,
            provider: 'gemini',
            model: $model,
            text: (string) $r['text'],
            fallbackUsed: $fallbackUsed || $poolOut['failover_attempts'] > 0,
            inTok: (int) $r['in_tok'],
            outTok: (int) $r['out_tok'],
            latency: (int) $r['latency'],
            cost: $cost,
            apiConfigurationId: $poolOut['api_configuration_id'],
            failoverAttempts: $poolOut['failover_attempts'],
        );
    }

    public function multimodal(LLMRequest $request, string $model, string $mimeType, string $base64Data, bool $fallbackUsed = false): LLMResponse
    {
        if ($model === '') {
            return LLMResponse::failure('gemini', $model, 'missing_model', 0, $fallbackUsed, null, 'invalid_model');
        }

        $promptText = $request->systemPrompt !== null && trim($request->systemPrompt) !== ''
            ? $request->systemPrompt."\n\n".$request->prompt
            : $request->prompt;

        $payload = [
            'contents' => [[
                'parts' => [
                    ['text' => $promptText],
                    ['inline_data' => ['mime_type' => $mimeType, 'data' => $base64Data]],
                ],
            ]],
            'generationConfig' => [
                'temperature' => $request->temperature ?? $this->config->temperature(),
                'maxOutputTokens' => $request->maxOutputTokens ?? $this->config->maxOutputTokens(),
            ],
        ];
        $requiresVision = str_starts_with(strtolower($mimeType), 'image/');

        $poolOut = $this->pool->executeWithFailover(
            taskType: $requiresVision ? 'vision' : 'voice',
            model: $model,
            requiresVision: $requiresVision,
            businessId: $request->businessId,
            conversationId: $request->conversationId,
            executor: function (AiApiConfiguration $cfg, string $key) use ($model, $payload): array {
                $started = hrtime(true);
                $base = rtrim($cfg->endpoint_base ?: self::DEFAULT_V1BETA_BASE, '/');
                $url = $base.'/models/'.rawurlencode($model).':generateContent';

                try {
                    $res = Http::timeout(35)
                        ->connectTimeout(6)
                        ->withHeaders(['x-goog-api-key' => $key])
                        ->acceptJson()
                        ->post($url, $payload);
                } catch (\Throwable $e) {
                    return [
                        'ok' => false,
                        'http_status' => 0,
                        'error_reason' => 'network_error',
                        'error_message' => mb_substr($e->getMessage(), 0, 200),
                        'latency_ms' => $this->elapsedMs($started),
                        'result' => null,
                    ];
                }

                $latency = $this->elapsedMs($started);
                $body = (array) $res->json();
                if (! $res->successful()) {
                    return [
                        'ok' => false,
                        'http_status' => $res->status(),
                        'error_reason' => 'http_'.$res->status(),
                        'error_message' => (string) ($body['error']['message'] ?? $body['message'] ?? ('HTTP '.$res->status())),
                        'latency_ms' => $latency,
                        'result' => null,
                    ];
                }

                $parts = (array) ($body['candidates'][0]['content']['parts'] ?? []);
                $nonThought = array_values(array_filter(array_map(
                    fn ($p) => (is_array($p) && empty($p['thought'])) ? (string) ($p['text'] ?? '') : '',
                    $parts
                )));
                $allText = array_values(array_filter(array_map(
                    fn ($p) => is_array($p) ? (string) ($p['text'] ?? '') : '',
                    $parts
                )));
                $text = trim(implode("\n", $nonThought !== [] ? $nonThought : $allText));
                if ($text === '') {
                    return [
                        'ok' => false,
                        'http_status' => $res->status(),
                        'error_reason' => 'empty_response',
                        'error_message' => 'Empty multimodal response',
                        'latency_ms' => $latency,
                        'result' => null,
                    ];
                }

                $inTok = (int) ($body['usageMetadata']['promptTokenCount'] ?? 0);
                $outTok = (int) ($body['usageMetadata']['candidatesTokenCount'] ?? 0);

                return [
                    'ok' => true,
                    'http_status' => $res->status(),
                    'error_reason' => null,
                    'error_message' => null,
                    'latency_ms' => $latency,
                    'result' => ['text' => $text, 'in_tok' => $inTok, 'out_tok' => $outTok, 'latency' => $latency],
                ];
            },
        );

        if (! $poolOut['ok'] || ! is_array($poolOut['result'])) {
            return LLMResponse::failure(
                provider: 'gemini',
                model: $model,
                reason: (string) ($poolOut['error_reason'] ?? 'request_failed'),
                latencyMs: 0,
                fallbackUsed: $fallbackUsed || $poolOut['failover_attempts'] > 0,
                apiConfigurationId: $poolOut['api_configuration_id'],
                errorType: $poolOut['error_type'],
                failoverAttempts: $poolOut['failover_attempts'],
            );
        }

        $r = $poolOut['result'];
        $cost = $this->config->estimateCost($model, (int) $r['in_tok'], (int) $r['out_tok']);

        return $this->finalize(
            request: $request,
            provider: 'gemini',
            model: $model,
            text: (string) $r['text'],
            fallbackUsed: $fallbackUsed || $poolOut['failover_attempts'] > 0,
            inTok: (int) $r['in_tok'],
            outTok: (int) $r['out_tok'],
            latency: (int) $r['latency'],
            cost: $cost,
            apiConfigurationId: $poolOut['api_configuration_id'],
            failoverAttempts: $poolOut['failover_attempts'],
        );
    }

    public function embed(string $text, string $model, ?int $businessId = null): EmbeddingResponse
    {
        if ($model === '') {
            return EmbeddingResponse::failure($model, 'missing_embedding_model', 0, null, 'invalid_model');
        }

        $poolOut = $this->pool->executeWithFailover(
            taskType: 'embedding',
            model: $model,
            requiresVision: false,
            businessId: $businessId,
            executor: function (AiApiConfiguration $cfg, string $key) use ($text, $model): array {
                $started = hrtime(true);
                $base = rtrim($cfg->endpoint_base ?: self::DEFAULT_V1BETA_BASE, '/');
                $url = $base.'/models/'.rawurlencode($model).':embedContent';

                try {
                    $res = Http::timeout(15)
                        ->withHeaders(['x-goog-api-key' => $key])
                        ->acceptJson()
                        ->post($url, [
                            'model' => 'models/'.$model,
                            'content' => ['parts' => [['text' => $text]]],
                        ]);
                } catch (\Throwable $e) {
                    return [
                        'ok' => false,
                        'http_status' => 0,
                        'error_reason' => 'network_error',
                        'error_message' => mb_substr($e->getMessage(), 0, 200),
                        'latency_ms' => $this->elapsedMs($started),
                        'result' => null,
                    ];
                }

                $latency = $this->elapsedMs($started);
                if (! $res->successful()) {
                    $body = (array) $res->json();

                    return [
                        'ok' => false,
                        'http_status' => $res->status(),
                        'error_reason' => 'http_'.$res->status(),
                        'error_message' => (string) ($body['error']['message'] ?? ('HTTP '.$res->status())),
                        'latency_ms' => $latency,
                        'result' => null,
                    ];
                }

                $values = $res->json('embedding.values');
                if (! is_array($values) || $values === []) {
                    return [
                        'ok' => false,
                        'http_status' => $res->status(),
                        'error_reason' => 'empty_embedding',
                        'error_message' => 'Empty embedding vector',
                        'latency_ms' => $latency,
                        'result' => null,
                    ];
                }

                return [
                    'ok' => true,
                    'http_status' => $res->status(),
                    'error_reason' => null,
                    'error_message' => null,
                    'latency_ms' => $latency,
                    'result' => ['vector' => array_map('floatval', $values), 'latency' => $latency],
                ];
            },
        );

        if (! $poolOut['ok'] || ! is_array($poolOut['result'])) {
            return EmbeddingResponse::failure(
                model: $model,
                reason: (string) ($poolOut['error_reason'] ?? 'embedding_failed'),
                latencyMs: 0,
                apiConfigurationId: $poolOut['api_configuration_id'],
                errorType: $poolOut['error_type'],
            );
        }

        return new EmbeddingResponse(
            ok: true,
            model: $model,
            vector: $poolOut['result']['vector'],
            latencyMs: (int) $poolOut['result']['latency'],
            apiConfigurationId: $poolOut['api_configuration_id'],
        );
    }

    private function extractInteractionsText(array $body): string
    {
        $parts = [];
        foreach ((array) ($body['steps'] ?? []) as $step) {
            if (! is_array($step) || ($step['type'] ?? '') !== 'model_output') {
                continue;
            }
            foreach ((array) ($step['content'] ?? []) as $content) {
                if (is_array($content) && isset($content['text']) && trim((string) $content['text']) !== '') {
                    $parts[] = (string) $content['text'];
                }
            }
        }
        if ($parts !== []) {
            return trim(implode("\n", $parts));
        }
        foreach ((array) ($body['outputs'] ?? []) as $output) {
            if (! is_array($output)) {
                continue;
            }
            if (($output['type'] ?? '') === 'text' && isset($output['text'])) {
                return trim((string) $output['text']);
            }
            if (isset($output['content']) && is_string($output['content'])) {
                return trim($output['content']);
            }
        }
        if (isset($body['output_text']) && is_string($body['output_text'])) {
            return trim($body['output_text']);
        }
        if (isset($body['text']) && is_string($body['text'])) {
            return trim($body['text']);
        }
        $legacy = $body['candidates'][0]['content']['parts'][0]['text'] ?? null;

        return is_string($legacy) ? trim($legacy) : '';
    }

    /** @param array{usd: float, bdt: float} $cost */
    private function finalize(
        LLMRequest $request,
        string $provider,
        string $model,
        string $text,
        bool $fallbackUsed,
        int $inTok,
        int $outTok,
        int $latency,
        array $cost,
        ?int $apiConfigurationId = null,
        int $failoverAttempts = 0,
    ): LLMResponse {
        $parsed = null;
        if ($request->expectJson) {
            $parsed = self::decodeJsonBlock($text);
            if ($parsed === null) {
                return LLMResponse::failure($provider, $model, 'invalid_json', $latency, $fallbackUsed, $apiConfigurationId, 'invalid_json', $failoverAttempts);
            }
        }

        return new LLMResponse(
            ok: true,
            provider: $provider,
            model: $model,
            text: $text,
            json: $parsed,
            fallbackUsed: $fallbackUsed,
            inputTokens: $inTok,
            outputTokens: $outTok,
            latencyMs: $latency,
            costUsd: $cost['usd'],
            costBdt: $cost['bdt'],
            apiConfigurationId: $apiConfigurationId,
            failoverAttempts: $failoverAttempts,
        );
    }

    /** Strip optional markdown fences and decode JSON strictly. */
    public static function decodeJsonBlock(string $raw): ?array
    {
        $clean = trim($raw);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $clean, $m)) {
            $clean = $m[1];
        }
        $decoded = json_decode($clean, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $start = strpos($clean, '{');
        $end = strrpos($clean, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($clean, $start, $end - $start + 1), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    private function elapsedMs(int $startedNs): int
    {
        return max(1, (int) round((hrtime(true) - $startedNs) / 1_000_000));
    }
}
