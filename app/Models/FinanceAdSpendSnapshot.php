<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinanceAdSpendSnapshot extends Model
{
    protected $guarded = [];

    protected $casts = [
        'spend_date' => 'date',
        'usd_amount' => 'decimal:4',
        'fx_rate_bdt' => 'decimal:4',
        'bdt_amount' => 'decimal:2',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
