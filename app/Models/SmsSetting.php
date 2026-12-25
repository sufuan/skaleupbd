<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsSetting extends Model
{
    protected $fillable = [
        'business_id',
        'mode',
        'provider',
        'run_mode',
        'sender_id',
        'api_key_enc',
        'webhook_secret_enc',
        'status',
        'last_checked_at',
    ];

    protected $casts = [
        'last_checked_at' => 'datetime',
    ];
}
