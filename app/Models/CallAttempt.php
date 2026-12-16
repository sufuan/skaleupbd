<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Who really placed an engine call (the engine row only knows the shop's seat). */
class CallAttempt extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];
}