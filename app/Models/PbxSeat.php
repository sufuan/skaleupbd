<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class PbxSeat extends Model
{
    protected $guarded = [];

    protected $casts = ['rotated_at' => 'datetime', 'synced_at' => 'datetime'];

    public function password(): string
    {
        return Crypt::decryptString($this->sip_password);
    }

    public function setPassword(string $plain): void
    {
        $this->sip_password = Crypt::encryptString($plain);
    }

    public static function endpointFor(int $businessId): string
    {
        return 'seat-'.$businessId;
    }

    /** seat-12 -> 12, anything else -> null */
    public static function businessFromEndpoint(string $endpoint): ?int
    {
        return preg_match('/^seat-(\d+)$/', $endpoint, $m) ? (int) $m[1] : null;
    }
}
