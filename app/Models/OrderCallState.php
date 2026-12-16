<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Call-side state of one order: holder, tries, escalation, first-call delay. */
class OrderCallState extends Model
{
    protected $table = 'order_call_state';

    protected $guarded = [];

    protected $casts = [
        'first_call_at' => 'datetime', 'escalated_to_owner_at' => 'datetime', 'confirmed_at' => 'datetime',
        'tries' => 'integer', 'first_call_delay_minutes' => 'integer',
    ];
}