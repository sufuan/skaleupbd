<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SellerSetting extends Model
{
    use HasFactory;

    public const PIPELINE_LEGACY = 'legacy';

    public const PIPELINE_SHADOW = 'shadow';

    public const PIPELINE_AI_FIRST = 'ai_first';

    public const PIPELINE_MODES = [
        self::PIPELINE_LEGACY,
        self::PIPELINE_SHADOW,
        self::PIPELINE_AI_FIRST,
    ];

    // Preserves existing codebase mode names untouched.
    public const AI_MODES = ['off', 'draft', 'auto', 'full_auto'];

    protected $table = 'seller_settings';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'zernio_connect_enabled' => 'boolean',
        'tiktok_enabled' => 'boolean',
        'tiktok_comment_auto_reply' => 'boolean',
        'tiktok_public_reply_allow_price' => 'boolean',
        'whatsapp_direct_enabled' => 'boolean',
        'whatsapp_order_updates_enabled' => 'boolean',
        'shadow_generate_replies' => 'boolean',
        'ai_disclosure_enabled' => 'boolean',
        'ai_v2_commerce_enabled' => 'boolean',
        'daily_llm_cap' => 'integer',
        'channel_modes_json' => 'array',
        'languages_json' => 'array',
        'business_hours_json' => 'array',
        'notify_channels_json' => 'array',
        'follow_up_settings_json' => 'array',
        'handoff_sla_minutes' => 'integer',
        'webhook_retention_days' => 'integer',
        'snapshot_retention_days' => 'integer',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }

    public function isLegacy(): bool
    {
        return $this->ai_pipeline_mode === self::PIPELINE_LEGACY;
    }

    public function isShadow(): bool
    {
        return $this->ai_pipeline_mode === self::PIPELINE_SHADOW;
    }

    public function isAiFirst(): bool
    {
        return $this->ai_pipeline_mode === self::PIPELINE_AI_FIRST;
    }
}
