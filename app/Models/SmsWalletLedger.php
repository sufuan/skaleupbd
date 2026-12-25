<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SmsWalletLedger extends Model
{
    protected $table = 'sms_wallet_ledger';

    public $timestamps = false;

    protected $fillable = [
        'business_id',
        'type',
        'amount_paisa',
        'balance_after_paisa',
        'reference_type',
        'reference_id',
        'idempotency_key',
        'note',
        'actor_user_id',
        'created_at',
    ];

    protected $casts = [
        'amount_paisa' => 'integer',
        'balance_after_paisa' => 'integer',
        'created_at' => 'datetime',
    ];
}
