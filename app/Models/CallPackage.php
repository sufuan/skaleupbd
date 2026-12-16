<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An admin-configurable call package (never the website packages). */
class CallPackage extends Model
{
    protected $guarded = [];

    protected $casts = [
        'price_monthly' => 'float', 'staff_limit' => 'integer', 'features' => 'array',
        'is_contact_only' => 'boolean', 'is_popular' => 'boolean', 'is_active' => 'boolean',
    ];
}