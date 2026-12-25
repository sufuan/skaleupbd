<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderFinanceSnapshot extends Model
{
    protected $guarded = [];

    protected $casts = [
        'committed_courier_charge' => 'decimal:2',
        'committed_return_charge' => 'decimal:2',
        'cod_fee' => 'decimal:2',
        'snapshot_at' => 'datetime',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
