<?php

namespace App\Services\Zernio;

use Carbon\CarbonInterface;

/**
 * Immutable eligibility decision returned by WindowGuard before any
 * outbound Messenger reply is dispatched.
 */
final readonly class WindowDecision
{
    public function __construct(
        public bool $allowed,
        public string $action, // allow | block
        public string $reason,
        public ?string $messageTag = null,
        public ?CarbonInterface $expiresAt = null,
    ) {}

    public static function allow(string $reason = 'within_24h_window', ?string $messageTag = null, ?CarbonInterface $expiresAt = null): self
    {
        return new self(
            allowed: true,
            action: 'allow',
            reason: $reason,
            messageTag: $messageTag,
            expiresAt: $expiresAt,
        );
    }

    public static function block(string $reason, ?CarbonInterface $expiresAt = null): self
    {
        return new self(
            allowed: false,
            action: 'block',
            reason: $reason,
            messageTag: null,
            expiresAt: $expiresAt,
        );
    }
}
