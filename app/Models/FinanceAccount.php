<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinanceAccount extends Model
{
    protected $guarded = [];
    protected $casts = ['opening_balance' => 'decimal:2', 'active' => 'boolean'];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(FinanceTransaction::class, 'account_id');
    }

    /**
     * Exact live balance as decimal string (2 dp):
     * opening_balance + SUM(in) - SUM(out) across ALL rows (originals + reversals cancel out cleanly).
     */
    public function balanceExact(): string
    {
        $in = $this->transactions()->where('direction', 'in')->sum('amount');
        $out = $this->transactions()->where('direction', 'out')->sum('amount');
        $afterIn = \App\Support\DecimalMoney::add($this->opening_balance, $in, 2);

        return \App\Support\DecimalMoney::sub($afterIn, $out, 2);
    }

    /** Live balance as float (matches FinanceService::accountBalance exactly). */
    public function balance(): float
    {
        return (float) $this->balanceExact();
    }
}
