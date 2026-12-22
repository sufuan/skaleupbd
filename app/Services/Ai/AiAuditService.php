<?php

namespace App\Services\Ai;

use App\Models\AiAuditLog;
use App\Models\User;

/**
 * Defensive audit trail writer for AI pipeline governance events
 * (pipeline mode switches, global force-legacy toggle, summary edits,
 * budget cap updates, contact data deletion). Never throws if un-migrated.
 */
class AiAuditService
{
    /**
     * @param  array<string, mixed>|null  $meta
     */
    public function record(
        string $action,
        ?User $actor = null,
        ?int $businessId = null,
        ?string $targetType = null,
        ?int $targetId = null,
        mixed $from = null,
        mixed $to = null,
        ?array $meta = null,
    ): ?AiAuditLog {
        if (! SchemaGuard::hasTable('ai_audit_logs')) {
            return null;
        }

        return AiAuditLog::create([
            'business_id' => $businessId,
            'actor_user_id' => $actor?->id,
            'actor_name' => $actor?->name ?: 'system',
            'action' => substr($action, 0, 64),
            'target_type' => $targetType ? substr($targetType, 0, 60) : null,
            'target_id' => $targetId,
            'from_value' => $this->stringify($from),
            'to_value' => $this->stringify($to),
            'meta_json' => $meta,
            'created_at' => now(),
        ]);
    }

    private function stringify(mixed $val): ?string
    {
        if ($val === null) {
            return null;
        }
        if (is_bool($val)) {
            return $val ? 'true' : 'false';
        }
        if (is_array($val)) {
            return (string) json_encode($val, JSON_UNESCAPED_UNICODE);
        }

        return mb_substr((string) $val, 0, 2000, 'UTF-8');
    }
}
