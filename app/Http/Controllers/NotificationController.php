<?php

namespace App\Http\Controllers;

use App\Models\AppNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function markRead(Request $request, AppNotification $notification): RedirectResponse
    {
        $viewAsBiz = \App\Support\ShopContext::viewingAs($request);
        // Only a notification the signed-in user is allowed to see can
        // be marked. Anything else is a silent no-op, so another shop's
        // rows are never mutated and their ids never confirmed.
        if (AppNotification::visibleTo($request->user(), $viewAsBiz)->whereKey($notification->id)->exists()) {
            $notification->forceFill(['read_at' => now()])->save();
        }

        return back();
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        $viewAsBiz = \App\Support\ShopContext::viewingAs($request);
        AppNotification::visibleTo($request->user(), $viewAsBiz)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return back();
    }
}
