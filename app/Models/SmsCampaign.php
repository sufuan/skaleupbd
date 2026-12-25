<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsCampaign extends Model
{
    protected $guarded = [];

    protected $casts = [
        'total_cost' => 'float',
        'parts' => 'integer',
        'recipients' => 'integer',
        'control_enabled' => 'boolean',
        'control_pct' => 'integer',
        'control_count' => 'integer',
        'control_hold_days' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
