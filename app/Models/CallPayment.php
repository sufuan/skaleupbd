<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A manual (bKash/Nagad) payment awaiting / after admin review. */
class CallPayment extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const KINDS = ['package', 'number', 'minutes', 'renewal'];

    protected $guarded = [];

    protected $casts = [
        'amount' => 'float', 'meta' => 'array', 'reviewed_at' => 'datetime', 'applied_at' => 'datetime',
    ];
}