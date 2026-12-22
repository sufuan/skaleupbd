<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiRun extends Model
{
    use HasFactory;

    protected $table = 'ai_runs';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'conversation_id' => 'integer',
        'inbound_message_id' => 'integer',
        'reply_message_id' => 'integer',
        'order_id' => 'integer',
        'prompt_version_id' => 'integer',
        'understanding_json' => 'array',
        'retrieved_ids_json' => 'array',
        'tool_calls_json' => 'array',
        'context_snapshot_enc' => 'encrypted:array',
        'validator_result_json' => 'array',
        'fallback_level' => 'integer',
        'latency_ms' => 'integer',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'cost_usd' => 'float',
        'cost_bdt' => 'float',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function promptVersion(): BelongsTo
    {
        return $this->belongsTo(PromptVersion::class);
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }
}
