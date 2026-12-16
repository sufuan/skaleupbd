<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A manager's tags / note on a talked call. */
class CallReview extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = ['tags' => 'array'];
}