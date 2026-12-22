<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class AiAuditLog extends Model
{
    public $timestamps = false;

    protected $table = 'ai_audit_logs';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'actor_user_id' => 'integer',
        'target_id' => 'integer',
        'meta_json' => 'array',
        'created_at' => 'datetime',
    ];

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }
}
