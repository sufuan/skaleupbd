<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsAppAccount extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_CONNECTED = 'connected';

    public const STATUS_NEEDS_ATTENTION = 'needs_attention';

    public const STATUS_DISCONNECTED = 'disconnected';

    protected $table = 'whatsapp_accounts';

    protected $guarded = [];

    protected $hidden = [
        'access_token_enc',
        'app_secret_enc',
        'verify_token_enc',
    ];

    protected $casts = [
        'business_id' => 'integer',
        'channel_connection_id' => 'integer',
        'connected_by' => 'integer',
        'access_token_enc' => 'encrypted',
        'app_secret_enc' => 'encrypted',
        'verify_token_enc' => 'encrypted',
        'token_last_checked_at' => 'datetime',
        'app_subscribed_at' => 'datetime',
        'last_webhook_at' => 'datetime',
        'disconnected_at' => 'datetime',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function channelConnection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class);
    }

    public function templates(): HasMany
    {
        return $this->hasMany(WhatsAppTemplate::class, 'whatsapp_account_id');
    }

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', '!=', self::STATUS_DISCONNECTED);
    }

    public function isConnected(): bool
    {
        return $this->status === self::STATUS_CONNECTED;
    }

    public function maskedTokenTail(): ?string
    {
        $raw = trim((string) ($this->access_token_enc ?? ''));
        if ($raw === '') {
            return null;
        }

        $clean = mb_convert_encoding($raw, 'UTF-8', 'UTF-8');

        return mb_substr($clean, -4, null, 'UTF-8');
    }

    public function maskedSecretTail(): ?string
    {
        $raw = trim((string) ($this->app_secret_enc ?? ''));
        if ($raw === '') {
            return null;
        }

        $clean = mb_convert_encoding($raw, 'UTF-8', 'UTF-8');

        return mb_substr($clean, -4, null, 'UTF-8');
    }
}
