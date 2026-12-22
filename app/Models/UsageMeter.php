<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UsageMeter extends Model
{
    use HasFactory;

    protected $table = 'usage_meter';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'period_date' => 'date',
        'conversations_count' => 'integer',
        'ai_runs_count' => 'integer',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'stt_seconds' => 'integer',
        'vision_calls' => 'integer',
        'embed_calls' => 'integer',
        'cost_usd' => 'float',
        'cost_bdt' => 'float',
    ];

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }
}
