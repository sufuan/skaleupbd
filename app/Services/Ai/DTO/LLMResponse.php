<?php

namespace App\Services\Ai\DTO;

/**
 * Structured outcome of an LLM call, including token usage, cost, latency,
 * and parsed JSON when structured output was requested.
 */
final readonly class LLMResponse
{
    public function __construct(
        public bool $ok,
        public string $provider,
        public string $model,
        public string $text = '',
        public ?array $json = null,
        public bool $fallbackUsed = false,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $latencyMs = 0,
        public float $costUsd = 0.0,
        public float $costBdt = 0.0,
        public ?string $errorReason = null,
    ) {}

    public static function failure(string $provider, string $model, string $reason, int $latencyMs = 0, bool $fallbackUsed = false): self
    {
        return new self(
            ok: false,
            provider: $provider,
            model: $model,
            fallbackUsed: $fallbackUsed,
            latencyMs: $latencyMs,
            errorReason: $reason,
        );
    }
}
