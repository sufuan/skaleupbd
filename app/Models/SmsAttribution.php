<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsAttribution extends Model
{
    protected $guarded = [];

    protected $casts = [
        'order_total_paisa' => 'integer',
        'delivered_sales_paisa' => 'integer',
        'profit_paisa' => 'integer',
        'has_complete_cost' => 'boolean',
        'window_days' => 'integer',
        'attributed_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(SmsCampaign::class);
    }
}
