<?php

namespace App\Services\Ai;

use App\Models\Conversation;

/**
 * Explicit Finite State Machine for AI Commerce Conversations (Section 1).
 *
 * States:
 *   BROWSING -> PRODUCT_CONFIRMED -> COLLECTING_INFO -> AWAITING_CONFIRMATION -> ORDERED -> SHIPPED / CANCELLED
 *
 * Code strictly enforces allowed transitions — the LLM can NEVER skip a gate
 * (e.g. jumping straight from BROWSING to COLLECTING_INFO or ORDERED without
 * product confirmation and explicit customer order confirmation).
 */
class ConversationStateMachine
{
    public const BROWSING = 'BROWSING';

    public const PRODUCT_CONFIRMED = 'PRODUCT_CONFIRMED';

    public const COLLECTING_INFO = 'COLLECTING_INFO';

    public const AWAITING_CONFIRMATION = 'AWAITING_CONFIRMATION';

    public const ORDERED = 'ORDERED';

    public const SHIPPED = 'SHIPPED';

    public const CANCELLED = 'CANCELLED';

    public const ALL_STATES = [
        self::BROWSING,
        self::PRODUCT_CONFIRMED,
        self::COLLECTING_INFO,
        self::AWAITING_CONFIRMATION,
        self::ORDERED,
        self::SHIPPED,
        self::CANCELLED,
    ];

    /** @var array<string, list<string>> Allowed state transitions */
    private const TRANSITIONS = [
        self::BROWSING => [self::BROWSING, self::PRODUCT_CONFIRMED, self::CANCELLED],
        self::PRODUCT_CONFIRMED => [self::BROWSING, self::PRODUCT_CONFIRMED, self::COLLECTING_INFO, self::AWAITING_CONFIRMATION, self::CANCELLED],
        self::COLLECTING_INFO => [self::BROWSING, self::PRODUCT_CONFIRMED, self::COLLECTING_INFO, self::AWAITING_CONFIRMATION, self::CANCELLED],
        self::AWAITING_CONFIRMATION => [self::BROWSING, self::PRODUCT_CONFIRMED, self::COLLECTING_INFO, self::AWAITING_CONFIRMATION, self::ORDERED, self::CANCELLED],
        self::ORDERED => [self::ORDERED, self::BROWSING, self::PRODUCT_CONFIRMED, self::SHIPPED, self::CANCELLED],
        self::SHIPPED => [self::SHIPPED, self::BROWSING],
        self::CANCELLED => [self::CANCELLED, self::BROWSING, self::PRODUCT_CONFIRMED],
    ];

    public function current(Conversation $conversation): string
    {
        if (SchemaGuard::hasColumn('conversations', 'commerce_state')) {
            $raw = strtoupper(trim((string) ($conversation->commerce_state ?? '')));
            if (in_array($raw, self::ALL_STATES, true)) {
                return $raw;
            }
        }
        $stateData = (array) ($conversation->state_data ?? []);
        $fromData = strtoupper(trim((string) ($stateData['commerce_state'] ?? '')));
        if (in_array($fromData, self::ALL_STATES, true)) {
            return $fromData;
        }

        return self::BROWSING;
    }

    public function canTransition(string $from, string $to): bool
    {
        $from = strtoupper($from);
        $to = strtoupper($to);
        if (! isset(self::TRANSITIONS[$from])) {
            return false;
        }

        return in_array($to, self::TRANSITIONS[$from], true);
    }

    /**
     * Enforce transition guard and persist state cleanly.
     */
    public function transition(Conversation $conversation, string $to, bool $save = true): bool
    {
        $from = $this->current($conversation);
        $to = strtoupper($to);
        if (! $this->canTransition($from, $to)) {
            return false;
        }

        if (SchemaGuard::hasColumn('conversations', 'commerce_state')) {
            $conversation->commerce_state = $to;
        }
        $data = (array) ($conversation->state_data ?? []);
        $data['commerce_state'] = $to;
        $conversation->state_data = $data;

        if ($save) {
            $conversation->save();
        }

        return true;
    }

    /** True only when the product has been confirmed and we are allowed to collect address/phone. */
    public function canCollectOrderInfo(Conversation $conversation): bool
    {
        $cur = $this->current($conversation);

        return in_array($cur, [self::PRODUCT_CONFIRMED, self::COLLECTING_INFO, self::AWAITING_CONFIRMATION], true);
    }
}
