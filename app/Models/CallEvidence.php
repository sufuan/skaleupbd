<?php

namespace App\Models;

use LogicException;
use Illuminate\Database\Eloquent\Model;

/**
 * Append-only proof of a finished call. Rows can be created, never changed or
 * removed - the guards below fail loudly for any attempt.
 */
class CallEvidence extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'call_evidence';

    protected $guarded = [];

    protected $casts = [
        'started_at' => 'datetime', 'ended_at' => 'datetime', 'duration_seconds' => 'integer', 'minutes_charged' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Call evidence is append-only.'));
        static::deleting(fn () => throw new LogicException('Call evidence is append-only.'));
    }
}