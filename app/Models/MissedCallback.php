<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A customer who called and nobody answered, waiting for a call back. */
class MissedCallback extends Model
{
    protected $guarded = [];

    protected $casts = ['last_missed_at' => 'datetime', 'tries' => 'integer'];
}