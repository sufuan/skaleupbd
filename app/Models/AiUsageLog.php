<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiUsageLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'ai_usage_logs';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'conversation_id' => 'integer',
        'fallback_used' => 'boolean',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'total_tokens' => 'integer',
        'latency_ms' => 'integer',
        'cost_usd' => 'float',
        'cost_bdt' => 'float',
        'created_at' => 'datetime',
    ];
}
