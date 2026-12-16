<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** One own-number in the platform inventory. */
class CallNumber extends Model
{
    public const AVAILABLE = 'available';

    public const REQUESTED = 'requested';

    public const ASSIGNED = 'assigned';

    protected $guarded = [];

    protected $casts = [
        'fee' => 'float', 'cost' => 'float', 'requested_at' => 'datetime',
        'assigned_at' => 'datetime', 'acquired_at' => 'datetime',
        'sip_password' => 'encrypted',
    ];

    protected $hidden = ['sip_password'];

    public function scopeAvailable(Builder $q): Builder
    {
        return $q->where('status', self::AVAILABLE);
    }
}