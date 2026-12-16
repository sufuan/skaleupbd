<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only record of every Call Center admin action. */
class CallAdminAuditLog extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['meta' => 'array', 'created_at' => 'datetime'];

    public static function record(?int $adminUserId, string $action, string $text, array $meta = []): self
    {
        return static::create([
            'admin_user_id' => $adminUserId,
            'action' => $action,
            'text' => $text,
            'meta' => $meta ?: null,
            'created_at' => now(),
        ]);
    }
}
