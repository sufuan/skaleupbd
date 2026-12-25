<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsControlMember extends Model
{
    protected $guarded = [];

    protected $casts = [
        'hold_until' => 'datetime',
        'ordered_count' => 'integer',
        'delivered_count' => 'integer',
        'delivered_sales_paisa' => 'integer',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(SmsCampaign::class);
    }
}
