<?php

namespace App\Http\Controllers;

use App\Support\ShopContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Step 8: Seller setup instruction pages (Bangla & English) for connecting
 * WhatsApp Cloud API (Direct) and Facebook Page (Messenger).
 *
 * Strictly zero secrets, tokens, or internal transport names exposed.
 */
class ChannelSetupGuideController extends Controller
{
    public function whatsapp(Request $request): Response
    {
        return Inertia::render('Help/WhatsAppSetup', [
            'metaUrls' => (array) config('whatsapp.meta_urls', []),
            'graphVersion' => (string) config('whatsapp.graph_version', 'v27.0'),
            'hasShop' => ShopContext::id($request) > 0,
            'channelsUrl' => '/settings?group=api&tab=channels',
        ]);
    }

    public function facebook(Request $request): Response
    {
        $urls = (array) config('whatsapp.meta_urls', []);

        return Inertia::render('Help/FacebookSetup', [
            'metaUrls' => [
                'facebook_pages_settings' => (string) ($urls['facebook_pages_settings'] ?? 'https://www.facebook.com/pages/?category=your_pages'),
                'meta_developers_apps' => (string) ($urls['meta_developers_apps'] ?? 'https://developers.facebook.com/apps'),
                'graph_api_explorer' => (string) ($urls['graph_api_explorer'] ?? 'https://developers.facebook.com/tools/explorer/'),
                'business_portfolio' => (string) ($urls['business_portfolio'] ?? 'https://business.facebook.com/overview'),
            ],
            'hasShop' => ShopContext::id($request) > 0,
            'channelsUrl' => '/settings?group=api&tab=channels',
        ]);
    }

    public function tiktok(Request $request): Response
    {
        return Inertia::render('Help/TikTokSetup', [
            'officialUrls' => (array) config('tiktok.official_urls', []),
            'hasShop' => ShopContext::id($request) > 0,
            'channelsUrl' => '/settings?group=api&tab=channels',
        ]);
    }
}
