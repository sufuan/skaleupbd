<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A "buy minutes" pack. Minutes = amount / platform per-minute rate. */
class CallMinutePack extends Model
{
    protected $guarded = [];

    protected $casts = ['amount' => 'float', 'is_featured' => 'boolean', 'is_active' => 'boolean'];
}