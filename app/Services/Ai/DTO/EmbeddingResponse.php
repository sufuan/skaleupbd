<?php

namespace App\Services\Ai\DTO;

final readonly class EmbeddingResponse
{
    /** @param list<float> $vector */
    public function __construct(
        public bool $ok,
        public string $model,
        public array $vector = [],
        public int $latencyMs = 0,
        public ?string $errorReason = null,
    ) {}

    public static function failure(string $model, string $reason, int $latencyMs = 0): self
    {
        return new self(
            ok: false,
            model: $model,
            latencyMs: $latencyMs,
            errorReason: $reason,
        );
    }
}
