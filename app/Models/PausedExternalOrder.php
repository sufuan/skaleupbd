<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One external-API order waiting because the shop was at zero
 * points when the seller's own website sent it. The order itself
 * does not exist yet (no point spent, no stock moved); release
 * creates it through OrderService and stamps order_id here.
 */
class PausedExternalOrder extends Model
{
    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
    ];
}
