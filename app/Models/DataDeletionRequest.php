<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DataDeletionRequest extends Model
{
    protected $table = 'data_deletion_requests';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'customer_id' => 'integer',
        'summary_json' => 'array',
        'requested_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
