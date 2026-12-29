<?php

namespace App\Services\Ai\Clients;

use App\Services\Ai\AiConfigService;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use Illuminate\Support\Facades\Http;

/**
 * Google Gemini client using the Interactions API (v1beta/interactions)
 * for text/JSON generation (proven with gemini-4-hydrogen & flash-lite),
 * generateContent for multimodal image/audio inputs, and embedContent
 * for single-model knowledge embeddings.
 */
class GeminiClient
{
    private const INTERACTIONS_URL = 'https://generativelanguage.googleapis.com/v1beta/interactions';

    private const MODELS_BASE = 'https://generativelanguage.googleapis.com/v1beta/models';

    public function __construct(private readonly AiConfigService $config) {}

    public function generate(LLMRequest $request, string $model, bool $fallbackUsed = false): LLMResponse
    {
        $started = hrtime(true);
        $key = $this->config->apiKey('gemini');
        if ($key === null) {
            return LLMResponse::failure('gemini', $model, 'missing_api_key', 0, $fallbackUsed);
        }
        if ($model === '') {
            return LLMResponse::failure('gemini', $model, 'missing_model', 0, $fallbackUsed);
        }

        $input = $request->systemPrompt !== null && trim($request->systemPrompt) !== ''
            ? $request->systemPrompt."\n\n".$request->prompt
            : $request->prompt;

        $payload = [
            'model' => $model,
            'input' => $input,
            'generation_config' => [
                'temperature' => $request->temperature ?? $this->config->temperature(),
                'max_output_tokens' => $request->maxOutputTokens ?? $this->config->maxOutputTokens(),
            ],
        ];

        $timeoutSec = in_array($request->taskType, ['heavy', 'vision', 'training'], true) ? 35 : 20;

        try {
            $res = Http::timeout($timeoutSec)
                ->connectTimeout(6)
                ->withHeaders(['x-goog-api-key' => $key])
                ->acceptJson()
                ->post(self::INTERACTIONS_URL, $payload);
        } catch (\Throwable $e) {
            return LLMResponse::failure('gemini', $model, 'network_error: '.mb_substr($e->getMessage(), 0, 120), $this->elapsedMs($started), $fallbackUsed);
        }

        $latency = $this->elapsedMs($started);
        if (! $res->successful()) {
            return LLMResponse::failure('gemini', $model, 'http_'.$res->status(), $latency, $fallbackUsed);
        }

        $body = (array) $res->json();
        $text = $this->extractInteractionsText($body);
        if ($text === '') {
            return LLMResponse::failure('gemini', $model, 'empty_response', $latency, $fallbackUsed);
        }

        $inTok = (int) ($body['usage']['total_input_tokens'] ?? $body['usage']['input_tokens'] ?? $body['usageMetadata']['promptTokenCount'] ?? 0);
        $outTok = (int) ($body['usage']['total_output_tokens'] ?? $body['usage']['output_tokens'] ?? $body['usageMetadata']['candidatesTokenCount'] ?? 0);
        $cost = $this->config->estimateCost($model, $inTok, $outTok);

        return $this->finalize($request, 'gemini', $model, $text, $fallbackUsed, $inTok, $outTok, $latency, $cost);
    }

    public function multimodal(LLMRequest $request, string $model, string $mimeType, string $base64Data, bool $fallbackUsed = false): LLMResponse
    {
        $started = hrtime(true);
        $key = $this->config->apiKey('gemini');
        if ($key === null) {
            return LLMResponse::failure('gemini', $model, 'missing_api_key', 0, $fallbackUsed);
        }
        if ($model === '') {
            return LLMResponse::failure('gemini', $model, 'missing_model', 0, $fallbackUsed);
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

        $url = self::MODELS_BASE.'/'.rawurlencode($model).':generateContent';

        try {
            $res = Http::timeout(35)
                ->connectTimeout(6)
                ->withHeaders(['x-goog-api-key' => $key])
                ->acceptJson()
                ->post($url, $payload);
        } catch (\Throwable $e) {
            return LLMResponse::failure('gemini', $model, 'network_error: '.mb_substr($e->getMessage(), 0, 120), $this->elapsedMs($started), $fallbackUsed);
        }

        $latency = $this->elapsedMs($started);
        if (! $res->successful()) {
            return LLMResponse::failure('gemini', $model, 'http_'.$res->status(), $latency, $fallbackUsed);
        }

        $body = (array) $res->json();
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
            return LLMResponse::failure('gemini', $model, 'empty_response', $latency, $fallbackUsed);
        }

        $inTok = (int) ($body['usageMetadata']['promptTokenCount'] ?? 0);
        $outTok = (int) ($body['usageMetadata']['candidatesTokenCount'] ?? 0);
        $cost = $this->config->estimateCost($model, $inTok, $outTok);

        return $this->finalize($request, 'gemini', $model, $text, $fallbackUsed, $inTok, $outTok, $latency, $cost);
    }

    public function embed(string $text, string $model): EmbeddingResponse
    {
        $started = hrtime(true);
        $key = $this->config->apiKey('gemini');
        if ($key === null) {
            return EmbeddingResponse::failure($model, 'missing_api_key');
        }
        if ($model === '') {
            return EmbeddingResponse::failure($model, 'missing_embedding_model');
        }

        $url = self::MODELS_BASE.'/'.rawurlencode($model).':embedContent';

        try {
            $res = Http::timeout(15)
                ->withHeaders(['x-goog-api-key' => $key])
                ->acceptJson()
                ->post($url, [
                    'model' => 'models/'.$model,
                    'content' => ['parts' => [['text' => $text]]],
                ]);
        } catch (\Throwable) {
            return EmbeddingResponse::failure($model, 'network_error', $this->elapsedMs($started));
        }

        $latency = $this->elapsedMs($started);
        if (! $res->successful()) {
            return EmbeddingResponse::failure($model, 'http_'.$res->status(), $latency);
        }

        $values = $res->json('embedding.values');
        if (! is_array($values) || $values === []) {
            return EmbeddingResponse::failure($model, 'empty_embedding', $latency);
        }

        return new EmbeddingResponse(
            ok: true,
            model: $model,
            vector: array_map('floatval', $values),
            latencyMs: $latency,
        );
    }

    private function extractInteractionsText(array $body): string
    {
        // Real Interactions API shape (proven live via AiTalkerService):
        // steps[].type === 'model_output' -> content[].text. The Phase 3
        // client only read outputs[].text, so every live reply parsed as
        // empty_response while the settings connection test still passed.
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
    private function finalize(LLMRequest $request, string $provider, string $model, string $text, bool $fallbackUsed, int $inTok, int $outTok, int $latency, array $cost): LLMResponse
    {
        $parsed = null;
        if ($request->expectJson) {
            $parsed = self::decodeJsonBlock($text);
            if ($parsed === null) {
                return LLMResponse::failure($provider, $model, 'invalid_json', $latency, $fallbackUsed);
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
        );
    }

    public static function decodeJsonBlock(string $text): ?array
    {
        $trimmed = trim($text);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $trimmed, $m)) {
            $trimmed = $m[1];
        } elseif (preg_match('/(\{.*\})/s', $trimmed, $m)) {
            $trimmed = $m[1];
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function elapsedMs(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}

