<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppNotificationLog extends Model
{
    use HasFactory;

    public const STATE_QUEUED = 'queued';

    public const STATE_SENT = 'sent';

    public const STATE_FAILED = 'failed';

    public const STATE_SKIPPED = 'skipped';

    protected $table = 'whatsapp_notification_log';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'order_id' => 'integer',
        'template_id' => 'integer',
        'customer_id' => 'integer',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(WhatsAppTemplate::class, 'template_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }
}
