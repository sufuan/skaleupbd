<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppNotification extends Model
{
    protected $fillable = ['business_id', 'kind', 'title', 'body', 'link', 'read_at'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * The one tenancy rule for the notification stream, used by the
     * shared props, the sidebar counts and the mark-read endpoints:
     * a shop user sees only their own shop's rows; a platform admin
     * inside view-as-seller sees the viewed shop's rows; a platform admin
     * outside view-as sees only platform rows (business_id NULL);
     * anyone else (no shop, not a platform admin) sees nothing.
     */
    public function scopeVisibleTo(Builder $query, ?User $user, ?int $viewAsBusinessId = null): Builder
    {
        if ($user?->is_platform_admin) {
            if ($viewAsBusinessId !== null && $viewAsBusinessId > 0) {
                return $query->where('business_id', $viewAsBusinessId);
            }

            $adminShopId = \App\Support\ShopContext::adminShopId();
            if ($adminShopId !== null && $adminShopId > 0) {
                return $query->where(function (Builder $q) use ($adminShopId) {
                    $q->whereNull('business_id')->orWhere('business_id', $adminShopId);
                });
            }

            return $query->whereNull('business_id');
        }

        if ($user?->business_id) {
            return $query->where('business_id', $user->business_id);
        }

        return $query->whereRaw('1 = 0');
    }
}
