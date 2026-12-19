<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One platform-dynamic Settings section (see
 * App\Services\PlatformDynamicSettings, which owns the section names,
 * defaults, caching and the secret-safe views). `value` is the whole
 * section as JSON; the SMS api key inside it is stored only encrypted
 * (api_key_enc), never in plain text.
 */
class PlatformSetting extends Model
{
    protected $guarded = [];

    protected $casts = [
        'value' => 'array',
    ];
}
