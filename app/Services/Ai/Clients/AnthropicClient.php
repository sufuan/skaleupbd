<?php

namespace App\Services\Ai\Clients;

use App\Services\Ai\AiConfigService;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use Illuminate\Support\Facades\Http;

/**
 * Anthropic Claude Messages API client with optional ephemeral system
 * prompt caching. Key and model names are resolved from Admin Settings.
 */
class AnthropicClient
{
    private const MESSAGES_URL = 'https://api.anthropic.com/v1/messages';

    public function __construct(private readonly AiConfigService $config) {}

    public function generate(LLMRequest $request, string $model, bool $fallbackUsed = false): LLMResponse
    {
        $started = hrtime(true);
        $key = $this->config->apiKey('claude');
        if ($key === null) {
            return LLMResponse::failure('claude', $model, 'missing_api_key', 0, $fallbackUsed);
        }
        if ($model === '') {
            return LLMResponse::failure('claude', $model, 'missing_model', 0, $fallbackUsed);
        }

        $payload = [
            'model' => $model,
            'max_tokens' => $request->maxOutputTokens ?? $this->config->maxOutputTokens(),
            'temperature' => $request->temperature ?? $this->config->temperature(),
            'messages' => [
                ['role' => 'user', 'content' => $request->prompt],
            ],
        ];

        if ($request->systemPrompt !== null && trim($request->systemPrompt) !== '') {
            $block = ['type' => 'text', 'text' => $request->systemPrompt];
            if ($request->enablePromptCache) {
                $block['cache_control'] = ['type' => 'ephemeral'];
            }
            $payload['system'] = [$block];
        }

        try {
            $res = Http::timeout(25)
                ->withHeaders([
                    'x-api-key' => $key,
                    'anthropic-version' => '2023-06-01',
                ])
                ->acceptJson()
                ->post(self::MESSAGES_URL, $payload);
        } catch (\Throwable) {
            return LLMResponse::failure('claude', $model, 'network_error', $this->elapsedMs($started), $fallbackUsed);
        }

        $latency = $this->elapsedMs($started);
        if (! $res->successful()) {
            return LLMResponse::failure('claude', $model, 'http_' . $res->status(), $latency, $fallbackUsed);
        }

        $body = (array) $res->json();
        $text = '';
        foreach ((array) ($body['content'] ?? []) as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }
        $text = trim($text);
        if ($text === '') {
            return LLMResponse::failure('claude', $model, 'empty_response', $latency, $fallbackUsed);
        }

        $inTok = (int) ($body['usage']['input_tokens'] ?? 0);
        $outTok = (int) ($body['usage']['output_tokens'] ?? 0);
        $cost = $this->config->estimateCost($model, $inTok, $outTok);

        $parsed = null;
        if ($request->expectJson) {
            $parsed = GeminiClient::decodeJsonBlock($text);
            if ($parsed === null) {
                return LLMResponse::failure('claude', $model, 'invalid_json', $latency, $fallbackUsed);
            }
        }

        return new LLMResponse(
            ok: true,
            provider: 'claude',
            model: $model,
            text: $text,
            json: $parsed,
            fallbackUsed: $fallbackUsed,
            inputTokens: $inTok,
            outputTokens: $outTok,
            latencyMs: $latency,
            costUsd: $cost['usd'],
            costBdt: $cost['bdt'],
        );
    }

    private function elapsedMs(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
