<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FollowUp extends Model
{
    public const TYPES = ['callback', 'order_confirm', 'payment_due', 'delivery_check', 'reorder', 'general'];
    public const CHANNELS = ['phone', 'whatsapp', 'messenger', 'sms'];
    public const PRIORITIES = ['urgent', 'high', 'normal'];
    public const STATUSES = ['scheduled', 'completed', 'missed', 'cancelled'];
    public const OUTCOMES = [
        'answered',
        'no_answer',
        'busy',
        'callback_requested',
        'confirmed',
        'cancelled',
        'converted',
    ];

    protected $guarded = [];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function scopePending(Builder $q): Builder
    {
        return $q->where('status', 'scheduled');
    }

    public function isOverdue(): bool
    {
        return $this->status === 'scheduled' && $this->scheduled_at !== null && $this->scheduled_at->isPast();
    }
}
