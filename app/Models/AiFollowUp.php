<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 7 — Tenant-scoped persistent AI Automatic Follow-up record.
 *
 * Distinct from legacy manual staff CRM `follow_ups` table so existing manual
 * call/callback workflows remain 100% intact.
 */
class AiFollowUp extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_GENERATED = 'generated';

    public const STATUS_SENT = 'sent';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_SUPPRESSED = 'suppressed';

    public const STATUS_BLOCKED = 'blocked';

    public const ALL_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_GENERATED,
        self::STATUS_SENT,
        self::STATUS_DELIVERED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
        self::STATUS_SUPPRESSED,
        self::STATUS_BLOCKED,
    ];

    public const TRIGGER_INTEREST_NO_PURCHASE = 'interest_no_purchase';

    public const TRIGGER_ABANDONED_DRAFT = 'abandoned_order_draft';

    public const TRIGGER_CUSTOMER_REQUESTED_LATER = 'customer_requested_later';

    public const TRIGGER_UNRESOLVED_QUESTION = 'unresolved_question';

    public const TRIGGER_ALTERNATIVE_INTEREST = 'alternative_interest';

    public const TRIGGER_POST_PURCHASE = 'post_purchase_followup';

    public const TRIGGER_CALLBACK_REQUESTED = 'callback_requested';

    public const ALL_TRIGGERS = [
        self::TRIGGER_INTEREST_NO_PURCHASE,
        self::TRIGGER_ABANDONED_DRAFT,
        self::TRIGGER_CUSTOMER_REQUESTED_LATER,
        self::TRIGGER_UNRESOLVED_QUESTION,
        self::TRIGGER_ALTERNATIVE_INTEREST,
        self::TRIGGER_POST_PURCHASE,
        self::TRIGGER_CALLBACK_REQUESTED,
    ];

    public const DELIVERY_QUEUED = 'queued';

    public const DELIVERY_PROVIDER_ACCEPTED = 'provider_accepted';

    public const DELIVERY_SENT = 'sent';

    public const DELIVERY_DELIVERED = 'delivered';

    public const DELIVERY_READ = 'read';

    public const DELIVERY_DRAFT_ONLY = 'draft_only';

    public const DELIVERY_FAILED = 'failed';

    protected $table = 'ai_follow_ups';

    protected $guarded = [];

    protected $casts = [
        'business_id' => 'integer',
        'conversation_id' => 'integer',
        'customer_id' => 'integer',
        'product_id' => 'integer',
        'order_id' => 'integer',
        'step_number' => 'integer',
        'attempt_count' => 'integer',
        'max_attempts' => 'integer',
        'chat_message_id' => 'integer',
        'scheduled_at' => 'datetime',
        'processed_at' => 'datetime',
        'sent_at' => 'datetime',
        'next_retry_at' => 'datetime',
        'context_snapshot_json' => 'array',
    ];

    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where(function (Builder $sub) {
                $sub->where('status', self::STATUS_PENDING)
                    ->where('scheduled_at', '<=', now());
            })->orWhere(function (Builder $sub) {
                $sub->where('status', self::STATUS_FAILED)
                    ->whereNotNull('next_retry_at')
                    ->where('next_retry_at', '<=', now())
                    ->whereColumn('attempt_count', '<', 'max_attempts');
            });
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function chatMessage(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'chat_message_id');
    }

    /**
     * Synchronize genuine provider delivery receipt (`delivered`, `read`, `failed`)
     * onto any tenant-owned AiFollowUp linked to $chatMessageId.
     */
    public static function syncDeliveryReceipt(int $businessId, int $chatMessageId, string $deliveryStatus, ?string $error = null): void
    {
        if ($businessId <= 0 || $chatMessageId <= 0 || ! \App\Services\Ai\SchemaGuard::hasTable('ai_follow_ups')) {
            return;
        }

        $fu = self::forBusiness($businessId)->where('chat_message_id', $chatMessageId)->latest('id')->first();
        if (! $fu) {
            return;
        }

        $rank = [
            self::DELIVERY_QUEUED => 1,
            self::DELIVERY_PROVIDER_ACCEPTED => 2,
            self::DELIVERY_SENT => 2,
            self::DELIVERY_DELIVERED => 3,
            self::DELIVERY_READ => 4,
        ];
        $curRank = $rank[(string) $fu->delivery_status] ?? 0;
        $newRank = $rank[$deliveryStatus] ?? 0;

        if ($deliveryStatus === self::DELIVERY_FAILED) {
            $fu->delivery_status = self::DELIVERY_FAILED;
            $fu->status = self::STATUS_FAILED;
            if ($error !== null && $error !== '') {
                $fu->last_error = mb_substr($error, 0, 500, 'UTF-8');
            }
            $fu->save();

            return;
        }

        if ($newRank >= $curRank) {
            $fu->delivery_status = $deliveryStatus;
            if (in_array($deliveryStatus, [self::DELIVERY_DELIVERED, self::DELIVERY_READ], true)) {
                $fu->status = self::STATUS_DELIVERED;
            }
            $fu->save();
        }
    }
}
