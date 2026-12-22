<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversationSummary extends Model
{
    use HasFactory;

    protected $table = 'conversation_summaries';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'conversation_id' => 'integer',
        'version' => 'integer',
        'summary_json_enc' => 'encrypted:array',
        'covers_up_to_message_id' => 'integer',
        'turn_count' => 'integer',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }
}
