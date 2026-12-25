<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsPurchaseReason extends Model
{
    public const REASONS = [
        'price_high' => 'দাম বেশি মনে হয়েছে',
        'delivery_charge' => 'ডেলিভারি চার্জ বেশি',
        'stock_out' => 'পছন্দের পণ্য/সাইজ স্টকে ছিল না',
        'will_buy_later' => 'পরে কিনবেন বলেছেন',
        'not_needed' => 'এখন প্রয়োজন নেই',
        'bought_elsewhere' => 'অন্য জায়গা থেকে কিনেছেন',
        'unreachable' => 'ফোনে পাওয়া যায়নি / কল ধরেননি',
        'other' => 'অন্যান্য',
    ];

    protected $guarded = [];

    protected $casts = [
        'ai_suggested' => 'boolean',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(SmsCampaign::class);
    }
}
