<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CallBalanceHold extends Model
{
    protected $guarded = [];

    protected $casts = [
        'amount'     => 'decimal:2',
        'charge'     => 'decimal:2',
        'seconds'    => 'integer',
        'held_at'    => 'datetime',
        'settled_at' => 'datetime',
    ];
}
