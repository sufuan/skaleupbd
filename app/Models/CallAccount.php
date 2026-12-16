<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One per seller: package, number choice, setup flags, late time, auto-call settings. */
class CallAccount extends Model
{
    protected $guarded = [];

    protected $casts = [
        'ever_had_minutes' => 'boolean', 'test_call_passed' => 'boolean', 'fee_overdue' => 'boolean',
        'auto_call_enabled' => 'boolean', 'late_minutes' => 'integer', 'package_renews_at' => 'datetime',
    ];

    public static function forBusiness(int $businessId): self
    {
        return static::firstOrCreate(['business_id' => $businessId]);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(CallPackage::class, 'call_package_id');
    }

    public function number(): BelongsTo
    {
        return $this->belongsTo(CallNumber::class, 'call_number_id');
    }
}