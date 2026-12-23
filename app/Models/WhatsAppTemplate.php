<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppTemplate extends Model
{
    use HasFactory;

    public const STATUS_APPROVED = 'APPROVED';

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_REJECTED = 'REJECTED';

    public const CATEGORY_UTILITY = 'UTILITY';

    public const CATEGORY_MARKETING = 'MARKETING';

    public const CATEGORY_AUTHENTICATION = 'AUTHENTICATION';

    protected $table = 'whatsapp_templates';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'whatsapp_account_id' => 'integer',
        'components_json' => 'array',
        'param_map_json' => 'array',
        'last_synced_at' => 'datetime',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(WhatsAppAccount::class, 'whatsapp_account_id');
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }

    public function isApproved(): bool
    {
        return strtoupper((string) $this->status) === self::STATUS_APPROVED;
    }

    public function isMarketing(): bool
    {
        return strtoupper((string) $this->category) === self::CATEGORY_MARKETING;
    }

    public function isUsableForAi(): bool
    {
        return $this->isApproved() && ! $this->isMarketing();
    }
}
