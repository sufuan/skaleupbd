<?php

namespace App\Models;

use App\Models\Concerns\StampsCreatedAt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class CallLog extends Model
{
    use StampsCreatedAt;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'created_at'   => 'datetime',
        'started_at'   => 'datetime',
        'answered_at'  => 'datetime',
        'ended_at'     => 'datetime',
        'charge'       => 'decimal:2',
        'duration_sec' => 'integer',
    ];

    /** States of a call that is not finished yet. They count as "channel in use". */
    public const ACTIVE = ['dialing', 'ringing', 'in_call'];

    /**
     * Only finished calls count in statistics, callbacks and order call cells.
     * A ringing call must never look like a missed call.
     */
    public function scopeFinished(Builder $q): Builder
    {
        return $q->where('state', 'done');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->whereIn('state', self::ACTIVE);
    }
}
