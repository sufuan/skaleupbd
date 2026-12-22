<?php

namespace App\Services\Ai\Contracts;

use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;

/**
 * Provider-agnostic LLM client contract for the AI-first messaging pipeline.
 * All model names and encrypted API keys are resolved dynamically from
 * Admin Settings (platform_settings.ai_integration) — never hardcoded.
 */
interface LLMClient
{
    public function generateText(LLMRequest $request): LLMResponse;

    public function generateJson(LLMRequest $request): LLMResponse;

    public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse;

    public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse;

    public function embedText(string $text, ?int $businessId = null): EmbeddingResponse;
}
