<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Handoff extends Model
{
    use HasFactory;

    protected $table = 'handoffs';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'conversation_id' => 'integer',
        'ai_run_id' => 'integer',
        'sla_due_at' => 'datetime',
        'notified_at' => 'datetime',
        'last_holding_sent_at' => 'datetime',
        'level5_sent_at' => 'datetime',
        'claimed_by' => 'integer',
        'claimed_at' => 'datetime',
        'resolved_by' => 'integer',
        'resolved_at' => 'datetime',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function aiRun(): BelongsTo
    {
        return $this->belongsTo(AiRun::class);
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }
}
