<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TikTokSendLog extends Model
{
    protected $table = 'tiktok_send_log';

    protected $guarded = [];

    protected $casts = [
        'sent_at' => 'datetime',
        'anchor_inbound_at' => 'datetime',
    ];
}
