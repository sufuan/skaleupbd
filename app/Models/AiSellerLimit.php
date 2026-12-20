<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiSellerLimit extends Model
{
    protected $table = 'ai_seller_limits';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'ai_enabled' => 'boolean',
        'monthly_conversation_limit' => 'integer',
        'monthly_cost_limit_bdt' => 'float',
        'updated_by' => 'integer',
    ];
}
