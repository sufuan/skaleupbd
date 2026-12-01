<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Claim-first idempotency: the first delivery of (asterisk_id, type) wins. */
class PbxEvent extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    /** @return bool true if THIS call claimed the event, false if it was already claimed */
    public static function claim(string $asteriskId, string $type, ?int $callLogId = null): bool
    {
        return DB::table('pbx_events')->insertOrIgnore([
            'asterisk_id' => $asteriskId,
            'type' => $type,
            'call_log_id' => $callLogId,
            'created_at' => now(),
        ]) === 1;
    }

    public static function remember(string $asteriskId, string $type, array $response): void
    {
        DB::table('pbx_events')->where('asterisk_id', $asteriskId)->where('type', $type)
            ->update(['response' => json_encode($response)]);
    }

    public static function recall(string $asteriskId, string $type): ?array
    {
        $raw = DB::table('pbx_events')->where('asterisk_id', $asteriskId)->where('type', $type)->value('response');

        return $raw ? json_decode($raw, true) : null;
    }
}
