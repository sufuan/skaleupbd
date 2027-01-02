<?php

namespace App\Services\Ai\Tools;

use App\Models\Conversation;
use App\Services\Ai\Contracts\AiTool;
use App\Services\Ai\Pipeline\HandoffService;

/**
 * Phase 4 Part B5 — Whitelisted tool allowing ReplyGenerator to escalate a
 * conversation cleanly to a human via HandoffService.
 */
class EscalateToHumanTool implements AiTool
{
    public function __construct(private readonly HandoffService $handoffs) {}

    public function name(): string
    {
        return 'EscalateToHumanTool';
    }

    public function description(): string
    {
        return 'Open a tracked handoff to a human agent with reason_code, priority, and SLA notification.';
    }

    public function validateArgs(array $args): array
    {
        $errors = [];
        if (empty($args['conversation_id']) || ! is_numeric($args['conversation_id'])) {
            $errors[] = 'conversation_id is required';
        }
        if (empty($args['reason_code']) || ! is_string($args['reason_code'])) {
            $errors[] = 'reason_code is required';
        }

        return $errors;
    }

    public function execute(int $businessId, array $args): array
    {
        $conv = Conversation::where('business_id', $businessId)->find((int) $args['conversation_id']);
        if (! $conv || (int) $conv->business_id !== $businessId) {
            return ['ok' => false, 'error' => 'conversation_not_found'];
        }

        $reason = substr(trim((string) ($args['reason_code'] ?? $args['reason'] ?? 'ai_escalation')), 0, 50) ?: 'ai_escalation';
        $priority = (string) ($args['priority'] ?? 'normal');
        $note = isset($args['summary_note']) ? (string) $args['summary_note'] : null;

        $handoff = $this->handoffs->openOrTouch($conv, $reason, $priority, null, $note);

        return [
            'ok' => true,
            'handoff_id' => $handoff?->id,
            'reason_code' => $reason,
            'priority' => $handoff?->priority ?? $priority,
            'sla_due_at' => $handoff?->sla_due_at?->toIso8601String(),
        ];
    }
}
