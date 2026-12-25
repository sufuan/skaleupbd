<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GrowthChatAudit extends Model
{
    protected $guarded = [];

    protected $casts = [
        'expected_stage' => 'integer',
        'actual_stage' => 'integer',
        'is_correct' => 'boolean',
    ];
}
