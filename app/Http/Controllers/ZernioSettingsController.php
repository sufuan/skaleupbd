<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\ChannelConnection;
use App\Services\MetaGraphService;
use App\Services\SettingsService;
use App\Services\ZernioService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Platform-admin only: the Zernio API key + webhook secret (encrypted,
 * blank keeps the saved value, only last-4 ever shown) and the
 * account-to-shop mapping. The key is the platform's, never a
 * seller's - sellers never see this surface.
 */
class ZernioSettingsController extends Controller
{
    public function __construct(private readonly SettingsService $settings) {}

    public function save(Request $request): RedirectResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate([
            'api_key' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'webhook_secret' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        foreach (['api_key' => 'zernio.api_key_enc', 'webhook_secret' => 'zernio.webhook_secret_enc'] as $field => $key) {
            $value = trim((string) ($data[$field] ?? ''));
            if ($value !== '') {
                $this->settings->set($key, MetaGraphService::encrypt($value), (int) $request->user()->id);
            }
        }

        return back()->with('success', __('Zernio settings saved'));
    }

    /** Link one Zernio account to one shop (re-saving the same account updates it). */
    public function mapping(Request $request): RedirectResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'account_id' => ['required', 'string', 'max:60'],
            'profile_id' => ['sometimes', 'nullable', 'string', 'max:60'],
            'page_id' => ['sometimes', 'nullable', 'string', 'max:60'],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:190'],
        ]);
        $accountId = trim($data['account_id']);
        $existing = ChannelConnection::where('channel', ZernioService::CHANNEL)
            ->where('external_id', $accountId)->first();
        if ($existing && (int) $existing->business_id !== (int) $data['business_id']) {
            return back()->with('error', __('This Zernio account is already linked to another shop: :shop', [
                'shop' => (string) Business::whereKey($existing->business_id)->value('name'),
            ]));
        }
        $meta = (array) ($existing?->meta ?? []);
        $meta['page_id'] = trim((string) ($data['page_id'] ?? ''));
        ChannelConnection::updateOrCreate(
            ['channel' => ZernioService::CHANNEL, 'external_id' => $accountId],
            [
                'business_id' => (int) $data['business_id'],
                'parent_external_id' => trim((string) ($data['profile_id'] ?? '')) ?: null,
                'display_name' => trim((string) ($data['display_name'] ?? '')) ?: null,
                'connect_method' => 'manual',
                'status' => 'connected',
                'connected_by' => (int) $request->user()->id,
                'meta' => $meta,
            ],
        );

        return back()->with('success', __('Zernio account linked to the shop'));
    }
}
