<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A counter return or exchange against a POS sale. */
class PosReturn extends Model
{
    protected $guarded = [];

    protected $casts = [
        'returned_value' => 'decimal:2',
        'refund_amount' => 'decimal:2',
        'credit_amount' => 'decimal:2',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function exchangeOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'exchange_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PosReturnItem::class);
    }
}
