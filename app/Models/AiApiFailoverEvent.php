<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiApiFailoverEvent extends Model
{
    public $timestamps = false;

    protected $table = 'ai_api_failover_events';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'conversation_id' => 'integer',
        'from_api_configuration_id' => 'integer',
        'to_api_configuration_id' => 'integer',
        'http_status' => 'integer',
        'succeeded' => 'boolean',
        'is_test' => 'boolean',
        'latency_ms' => 'integer',
        'created_at' => 'datetime',
    ];
}
