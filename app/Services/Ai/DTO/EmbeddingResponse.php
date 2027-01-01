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
        public ?int $apiConfigurationId = null,
        public ?string $errorType = null,
    ) {}

    public static function failure(
        string $model,
        string $reason,
        int $latencyMs = 0,
        ?int $apiConfigurationId = null,
        ?string $errorType = null,
    ): self {
        return new self(
            ok: false,
            model: $model,
            latencyMs: $latencyMs,
            errorReason: $reason,
            apiConfigurationId: $apiConfigurationId,
            errorType: $errorType,
        );
    }
}
