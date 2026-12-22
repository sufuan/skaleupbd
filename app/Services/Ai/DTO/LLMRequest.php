<?php

namespace App\Services\Ai\DTO;

/**
 * Immutable input payload for a provider-agnostic LLM invocation.
 * Task types map to Admin Settings slots (heavy | light | vision | training | comment).
 */
final readonly class LLMRequest
{
    public function __construct(
        public string $taskType,
        public string $prompt,
        public ?string $systemPrompt = null,
        public ?int $businessId = null,
        public ?int $conversationId = null,
        public ?float $temperature = null,
        public ?int $maxOutputTokens = null,
        public ?string $modelOverride = null,
        public bool $expectJson = false,
        public bool $enablePromptCache = true,
    ) {}
}
