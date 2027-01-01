<?php

namespace App\Services\Ai\Clients;

use App\Services\Ai\AiConfigService;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;

/**
 * Routed LLMClient bound to the container. Resolves provider, task model,
 * and fallback model strictly from Admin Settings (AiConfigService), and
 * falls back automatically when a primary call fails.
 */
class RoutedLLMClient implements LLMClient
{
    public function __construct(
        private readonly AiConfigService $config,
        private readonly GeminiClient $gemini,
        private readonly AnthropicClient $anthropic,
    ) {}

    public function generateText(LLMRequest $request): LLMResponse
    {
        return $this->dispatch($request);
    }

    public function generateJson(LLMRequest $request): LLMResponse
    {
        $jsonRequest = new LLMRequest(
            taskType: $request->taskType,
            prompt: $request->prompt,
            systemPrompt: $request->systemPrompt,
            businessId: $request->businessId,
            conversationId: $request->conversationId,
            temperature: $request->temperature,
            maxOutputTokens: $request->maxOutputTokens,
            modelOverride: $request->modelOverride,
            expectJson: true,
            enablePromptCache: $request->enablePromptCache,
        );

        return $this->dispatch($jsonRequest);
    }

    public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
    {
        if (! $this->config->isEnabled()) {
            return LLMResponse::failure('gemini', '', 'ai_disabled');
        }

        $primary = $request->modelOverride ?: $this->config->modelFor('vision');
        $fallback = $this->config->fallbackFor('vision');

        $res = $this->gemini->multimodal($request, $primary, $mimeType, $base64Data, false);
        if ($res->ok || $fallback === '' || $fallback === $primary) {
            return $res;
        }

        return $this->gemini->multimodal($request, $fallback, $mimeType, $base64Data, true);
    }

    public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
    {
        if (! $this->config->isEnabled()) {
            return LLMResponse::failure('gemini', '', 'ai_disabled');
        }

        // Phase 4 A5: Audio transcription uses the `light` model slot first
        // (matching AiTalkerService::transcribe), falling back to `light_fallback`
        // and finally `vision` if configured differently.
        $candidates = array_values(array_unique(array_filter([
            $request->modelOverride ?: $this->config->modelFor('light'),
            $this->config->fallbackFor('light'),
            $this->config->modelFor('vision'),
            $this->config->fallbackFor('vision'),
        ])));

        if ($candidates === []) {
            return LLMResponse::failure('gemini', '', 'missing_audio_model');
        }

        $last = LLMResponse::failure('gemini', $candidates[0], 'missing_audio_model');
        foreach ($candidates as $idx => $model) {
            $last = $this->gemini->multimodal($request, $model, $mimeType, $base64Data, $idx > 0);
            if ($last->ok) {
                return $last;
            }
        }

        return $last;
    }

    public function embedText(string $text, ?int $businessId = null): EmbeddingResponse
    {
        $model = $this->config->embeddingModel();
        if (! $this->config->isEnabled()) {
            return EmbeddingResponse::failure($model, 'ai_disabled');
        }

        return $this->gemini->embed($text, $model, $businessId);
    }

    private function dispatch(LLMRequest $request): LLMResponse
    {
        $provider = $this->config->provider();
        if (! $this->config->isEnabled()) {
            return LLMResponse::failure($provider, '', 'ai_disabled');
        }

        $primary = $request->modelOverride ?: $this->config->modelFor($request->taskType);
        $fallback = $this->config->fallbackFor($request->taskType);

        $res = $this->callProvider($provider, $request, $primary, false);
        if ($res->ok || $fallback === '' || $fallback === $primary) {
            return $res;
        }

        return $this->callProvider($provider, $request, $fallback, true);
    }

    private function callProvider(string $provider, LLMRequest $request, string $model, bool $fallbackUsed): LLMResponse
    {
        return $provider === 'claude'
            ? $this->anthropic->generate($request, $model, $fallbackUsed)
            : $this->gemini->generate($request, $model, $fallbackUsed);
    }
}
