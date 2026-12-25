<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeamTask extends Model
{
    public const STATUSES = ['todo', 'in_progress', 'waiting', 'done'];
    public const PRIORITIES = ['urgent', 'high', 'normal', 'low'];
    public const CATEGORIES = ['order', 'delivery', 'customer', 'inventory', 'general'];

    protected $guarded = [];

    protected $casts = [
        'due_at' => 'datetime',
        'completed_at' => 'datetime',
        'sort_order' => 'integer',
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

    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereIn('status', ['todo', 'in_progress', 'waiting']);
    }

    public function isOverdue(): bool
    {
        return $this->status !== 'done' && $this->due_at !== null && $this->due_at->isPast();
    }
}
