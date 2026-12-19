<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PosReturnItem extends Model
{
    protected $guarded = [];

    protected $casts = ['unit_price' => 'decimal:2'];

    public function posReturn(): BelongsTo
    {
        return $this->belongsTo(PosReturn::class);
    }
}
