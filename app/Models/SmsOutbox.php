<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsOutbox extends Model
{
    protected $table = 'sms_outbox';

    protected $fillable = [
        'business_id',
        'campaign_id',
        'flow_key',
        'source_type',
        'source_label',
        'ref',
        'customer_id',
        'phone',
        'final_text',
        'encoding',
        'units',
        'parts',
        'mode',
        'rate_paisa',
        'cost_paisa',
        'status',
        'skip_reason',
        'idempotency_key',
        'provider',
        'provider_message_id',
        'provider_parts',
        'delivery_status',
        'error_code',
        'sent_at',
        'delivered_at',
    ];

    protected $casts = [
        'units' => 'integer',
        'parts' => 'integer',
        'rate_paisa' => 'integer',
        'cost_paisa' => 'integer',
        'provider_parts' => 'integer',
        'sent_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(SmsCampaign::class, 'campaign_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
