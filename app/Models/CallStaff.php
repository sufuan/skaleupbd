<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A HRM user the owner allowed to use the Call Center. Soft-deleted, history stays. */
class CallStaff extends Model
{
    use SoftDeletes;

    protected $table = 'call_staff';

    protected $guarded = [];

    protected $casts = ['is_active' => 'boolean'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}