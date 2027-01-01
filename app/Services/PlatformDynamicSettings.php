<?php

namespace App\Services;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Platform-dynamic Settings (AI Studio Settings backend round,
 * 2026-12-19): the six platform-admin sections behind
 * POST /admin/settings/{branding,landing,sms-otp,courier-platform,
 * call-center-pricing,ai-limits}, stored one JSON row per section in
 * platform_settings.
 *
 * Defaults are the CURRENT site, so a missing row changes nothing:
 * branding/landing copy is the live landing's own Bangla text (the
 * landing's default locale; resources/js/Landing/data/scalenowData.ts
 * HERO_COPY + LEGAL_FOOTER), registration open, maintenance off.
 * features / how_it_works / faqs default to EMPTY arrays, which means
 * "the frontend keeps its built-in content" - the landing design is
 * not rewired by this round, it only receives the prop.
 *
 * What is ENFORCED today: maintenance_mode and registration_open
 * (PlatformDynamicGate middleware). Everything else is stored and
 * handed back in props only: the live courier, SMS, AI and call-center
 * engines keep reading their existing settings/tables (per-shop
 * couriers, settings marketing-SMS keys, ai.behavior caps, the real
 * CallPackage / CallMinutePack tables behind /admin/call-center).
 * call_center_pricing.packages is stored exactly as the form sent it
 * and never overwrites those tables.
 *
 * The SMS api key is encrypted at rest (Crypt, api_key_enc), a blank
 * key on save keeps the stored one, and no view ever returns it: the
 * admin view carries api_key '' plus api_key_set / api_key_last4 /
 * api_key_masked only.
 *
 * Reads never break the site: a missing table (pre-migration deploy),
 * a database error or a cache error all fall back to the defaults.
 */
class PlatformDynamicSettings
{
    public const SECTIONS = ['branding', 'landing', 'sms_otp', 'courier_platform', 'call_center_pricing', 'ai_limits', 'ai_integration'];

    private const CACHE_KEY = 'platform_dynamic_settings.v1';

    /** @return array<string, array<string, mixed>> */
    public static function defaults(): array
    {
        return [
            'branding' => [
                'site_name' => 'Scalenow Bd',
                // The live hero kicker (HERO_COPY.kicker.bn).
                'tagline' => 'বাংলাদেশের F-commerce seller-দের operational dashboard',
                // Empty = the built-in SVG logo / no custom favicon.
                'logo_url' => '',
                'favicon_url' => '',
                'announcement_enabled' => false,
                'announcement_text' => '',
                'announcement_link' => '',
                'registration_open' => true,
                'maintenance_mode' => false,
                'maintenance_message' => 'আমরা কিছুক্ষণের জন্য রক্ষণাবেক্ষণের কাজ করছি। অনুগ্রহ করে একটু পরে আবার চেষ্টা করুন।',
            ],
            'landing' => [
                // Live HERO_COPY (Bangla, the landing's default locale).
                // hero_title is headlineTop + headlineAccent in one line.
                'hero_badge' => 'বাংলাদেশের F-commerce seller-দের operational dashboard',
                'hero_title' => 'Order, call, courier আর হিসাব, পুরো ব্যবসা এক dashboard-এ',
                'hero_subtitle' => 'Facebook Page আর নিজের website-এর সব COD order সামলান, নিজের courier data দেখে fake order চিনুন, browser থেকেই call আর AI reply চালান।',
                'hero_cta' => 'দোকান খুলুন',
                'hero_secondary_cta' => 'Package দেখুন',
                // Empty = the frontend keeps its built-in sections.
                'features' => [],
                'how_it_works' => [],
                'faqs' => [],
                // The live footer has no about paragraph (legal text only).
                'footer_about' => '',
                'footer_copyright' => '© 2026 Scalenow Bd',
                'contact' => [
                    'phone' => '+8801410033782',
                    'whatsapp' => '',
                    'email' => '',
                    'address' => 'Ward No-07, Pekherchar, Barurbat, Post Office: Pekherchar, Narsingdi Sadar, Narsingdi 1600, Bangladesh',
                ],
                // Current behaviour: landing prices come from the real
                // point packs on every request.
                'sync_pricing_from_packages' => true,
            ],
            'sms_otp' => [
                'provider' => '',
                'sender_id' => '',
                'mode' => 'live',
                // The registration code today: 6 digits, 10 minutes
                // (RegistrationVerificationService). Stored only - that
                // service is not rewired in this round.
                'otp_length' => 6,
                'otp_expiry_minutes' => 10,
                'max_otp_per_hour' => 5,
                'admin_alert_phone' => '',
                // Scalenow SMS per-part price in integer paisa. 0 = not set: Scalenow SMS cannot be bought or used.
                'rate_paisa' => 0,
            ],
            'courier_platform' => [
                // The courier types the platform ships drivers for
                // (CourierMethod codes). Stored only: every shop keeps
                // its own courier accounts exactly as today.
                'enabled_couriers' => ['PATHAO', 'STEADFAST', 'REDX', 'CARRYBEE', 'PAPERFLY', 'ECOURIER'],
                'sandbox_mode' => false,
                'webhook_base_url' => '',
                'auto_sync_interval_minutes' => 30,
                // Central-First Fraud Checker (Priority 1 before authorized seller Steadfast fallback)
                'central_fraud_enabled' => true,
                'central_fraud_provider' => 'steadfast', // steadfast | custom_http
                'central_fraud_endpoint' => '',
            ],
            'call_center_pricing' => [
                // Stored only. The real packages/packs and rates stay in
                // the existing admin Call Center tables; 0 here means
                // "not set in this form", never a free rate.
                'rate_per_minute_bdt' => 0,
                'minimum_recharge_bdt' => 0,
                'free_trial_minutes' => 0,
                'included_agent_seats' => 1,
                'packages' => [],
            ],
            'ai_limits' => [
                // 0 = no cap / not set, the same convention as the
                // existing per-shop ai.behavior.daily_llm_cap.
                'default_daily_shop_cap' => 0,
                'max_shops_free_tier' => 0,
                'allow_custom_seller_prompts' => true,
            ],
            'ai_integration' => [
                'enabled' => true,
                'provider' => 'gemini', // gemini | claude
                'rotation_policy' => 'priority_failover', // priority_failover | round_robin
                'heavy_model' => 'gemini-3.5-flash-lite',
                'heavy_fallback' => 'gemini-2.5-flash',
                'light_model' => 'gemini-3.5-flash-lite',
                'light_fallback' => 'gemini-2.5-flash',
                'vision_model' => 'gemini-3.5-flash-lite',
                'vision_fallback' => 'gemini-2.5-flash',
                'training_model' => 'gemini-3.5-flash-lite',
                'training_fallback' => 'gemini-2.5-flash',
                'comment_model' => 'gemini-3.5-flash-lite',
                'comment_fallback' => '',
                'embedding_model' => 'gemini-embedding-001',
                'temperature' => 0.4,
                'max_output_tokens' => 300,
                'default_monthly_conversation_limit' => 0,
                'default_monthly_cost_limit_bdt' => 0,
                'default_over_limit_action' => 'template', // template | off
                'usd_to_bdt' => 122,
            ],
        ];
    }

    /**
     * Every section with defaults filled in. The sms_otp section here
     * is the RAW stored shape (api_key_enc included) - controllers and
     * props must go through adminView() / publicView() instead.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $stored = $this->stored();
        $out = [];
        foreach (self::defaults() as $section => $defaults) {
            $out[$section] = $this->mergeSection($defaults, is_array($stored[$section] ?? null) ? $stored[$section] : []);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function section(string $section): array
    {
        return $this->all()[$section] ?? [];
    }

    /**
     * The platform admin's Settings prop: all six sections, snake_case
     * keys, the SMS key reduced to set/last4/masked (api_key itself is
     * always '' so a form can bind it and a blank save keeps the key).
     *
     * @return array<string, array<string, mixed>>
     */
    public function adminView(): array
    {
        $all = $this->all();
        $all['sms_otp'] = $this->smsView($all['sms_otp']);
        $all['courier_platform'] = $this->courierPlatformView($all['courier_platform']);
        $all['ai_integration'] = $this->aiIntegrationView($all['ai_integration']);

        return $all;
    }

    /**
     * The public landing prop: branding + landing only. SMS, courier,
     * call-center pricing and AI limits never leave the admin surface.
     *
     * @return array<string, array<string, mixed>>
     */
    public function publicView(): array
    {
        $all = $this->all();

        return ['branding' => $all['branding'], 'landing' => $all['landing']];
    }

    /**
     * Merge a (possibly partial) section save over what is stored and
     * persist it. Associative blocks (landing.contact) merge key by
     * key; lists (features, enabled_couriers, packages...) replace
     * whole, so removing an item in the form really removes it.
     *
     * @param  array<string, mixed>  $partial
     * @return array<string, mixed> the section as the admin should see it
     */
    public function save(string $section, array $partial, ?int $userId = null): array
    {
        abort_unless(in_array($section, self::SECTIONS, true), 404);

        $row = PlatformSetting::where('key', $section)->first();
        $existing = is_array($row?->value) ? $row->value : [];
        $merged = $this->mergeSection($existing, $partial);

        PlatformSetting::updateOrCreate(
            ['key' => $section],
            ['value' => $merged, 'updated_by' => $userId],
        );
        $this->forgetCache();

        $view = $this->section($section);

        if ($section === 'sms_otp') {
            return $this->smsView($view);
        }
        if ($section === 'courier_platform') {
            return $this->courierPlatformView($view);
        }
        if ($section === 'ai_integration') {
            return $this->aiIntegrationView($view);
        }

        return $view;
    }

    /** Encrypt a freshly typed AI provider API key under a provider prefix (never plain). */
    public static function encryptNamedApiKey(string $prefix, string $key): array
    {
        return [
            $prefix.'_key_enc' => Crypt::encryptString($key),
            $prefix.'_key_last4' => substr($key, -4),
        ];
    }

    /** @param array<string, mixed> $ai */
    private function aiIntegrationView(array $ai): array
    {
        $gemSet = ! empty($ai['gemini_key_enc']);
        $gemCfg = trim((string) config('services.gemini.key', ''));
        $gemEnv = $gemCfg !== '';
        $gemLast4 = $gemSet ? (string) ($ai['gemini_key_last4'] ?? '') : ($gemEnv ? substr($gemCfg, -4) : '');

        $clSet = ! empty($ai['claude_key_enc']);
        $clLast4 = $clSet ? (string) ($ai['claude_key_last4'] ?? '') : '';

        unset($ai['gemini_key_enc'], $ai['claude_key_enc'], $ai['api_key_enc']);

        return array_merge($ai, [
            'gemini_api_key' => '',
            'gemini_key_set' => $gemSet || $gemEnv,
            'gemini_key_source' => $gemSet ? 'settings' : ($gemEnv ? 'env' : 'none'),
            'gemini_key_last4' => $gemLast4,
            'gemini_key_masked' => ($gemSet || $gemEnv) && $gemLast4 !== '' ? '••••'.$gemLast4 : '',
            'claude_api_key' => '',
            'claude_key_set' => $clSet,
            'claude_key_last4' => $clLast4,
            'claude_key_masked' => $clSet && $clLast4 !== '' ? '••••'.$clLast4 : '',
        ]);
    }

    /** Encrypt a freshly typed SMS api key for storage (never plain). */
    public static function encryptApiKey(string $key): array
    {
        return [
            'api_key_enc' => Crypt::encryptString($key),
            'api_key_last4' => substr($key, -4),
        ];
    }

    /** @param array<string, mixed> $cp */
    private function courierPlatformView(array $cp): array
    {
        $keySet = ! empty($cp['central_fraud_api_key_enc']) || trim((string) env('CENTRAL_FRAUD_API_KEY', '')) !== '';
        $keyLast4 = ! empty($cp['central_fraud_api_key_enc'])
            ? (string) ($cp['central_fraud_api_key_last4'] ?? '')
            : (trim((string) env('CENTRAL_FRAUD_API_KEY', '')) !== '' ? substr(trim((string) env('CENTRAL_FRAUD_API_KEY', '')), -4) : '');

        $secSet = ! empty($cp['central_fraud_api_secret_enc']) || trim((string) env('CENTRAL_FRAUD_API_SECRET', '')) !== '';
        $secLast4 = ! empty($cp['central_fraud_api_secret_enc'])
            ? (string) ($cp['central_fraud_api_secret_last4'] ?? '')
            : (trim((string) env('CENTRAL_FRAUD_API_SECRET', '')) !== '' ? substr(trim((string) env('CENTRAL_FRAUD_API_SECRET', '')), -4) : '');

        unset($cp['central_fraud_api_key_enc'], $cp['central_fraud_api_secret_enc']);

        // Mask per-courier Central Fraud Checker credentials (NEVER expose encrypted blobs or secrets)
        $rawCentral = is_array($cp['central_couriers'] ?? null) ? $cp['central_couriers'] : [];
        $maskedCentral = [];
        foreach (['STEADFAST', 'PATHAO', 'PAPERFLY', 'ECOURIER', 'CUSTOM_AGGREGATOR'] as $ctype) {
            $e = is_array($rawCentral[$ctype] ?? null) ? $rawCentral[$ctype] : [];
            $akSet = ! empty($e['api_key_enc']) || ($ctype === 'STEADFAST' && $keySet);
            $akLast4 = (string) ($e['api_key_last4'] ?? ($ctype === 'STEADFAST' ? $keyLast4 : ''));
            $asSet = ! empty($e['api_secret_enc']) || ($ctype === 'STEADFAST' && $secSet);
            $asLast4 = (string) ($e['api_secret_last4'] ?? ($ctype === 'STEADFAST' ? $secLast4 : ''));
            $pwSet = ! empty($e['password_enc']);
            $pwLast4 = (string) ($e['password_last4'] ?? '');

            $configured = match ($ctype) {
                'STEADFAST' => $akSet && $asSet,
                'PATHAO' => ! empty($e['client_email']) && $pwSet,
                'PAPERFLY' => ! empty($e['username']) && $pwSet,
                'ECOURIER' => $akSet && $asSet && ! empty($e['user_id']),
                'CUSTOM_AGGREGATOR' => ! empty($e['endpoint']) && $akSet,
                default => false,
            };

            $maskedCentral[$ctype] = [
                'enabled' => array_key_exists('enabled', $e) ? (bool) $e['enabled'] : true,
                'configured' => $configured,
                'client_email' => (string) ($e['client_email'] ?? ''),
                'username' => (string) ($e['username'] ?? ''),
                'user_id' => (string) ($e['user_id'] ?? ''),
                'endpoint' => (string) ($e['endpoint'] ?? ''),
                'api_key' => '',
                'api_key_set' => $akSet,
                'api_key_masked' => $akSet && $akLast4 !== '' ? '••••' . $akLast4 : ($akSet ? '••••' : ''),
                'api_secret' => '',
                'api_secret_set' => $asSet,
                'api_secret_masked' => $asSet && $asLast4 !== '' ? '••••' . $asLast4 : ($asSet ? '••••' : ''),
                'password' => '',
                'password_set' => $pwSet,
                'password_masked' => $pwSet && $pwLast4 !== '' ? '••••' . $pwLast4 : ($pwSet ? '••••' : ''),
            ];
        }

        // Per-courier opted-in seller fallback pool counts
        $poolCounts = ['STEADFAST' => 0, 'PATHAO' => 0, 'PAPERFLY' => 0, 'ECOURIER' => 0];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('courier_methods')
                && \Illuminate\Support\Facades\Schema::hasColumn('courier_methods', 'shared_fraud_checker_enabled')) {
                $rows = \App\Models\CourierMethod::where('is_active', true)
                    ->where('shared_fraud_checker_enabled', true)
                    ->whereIn('courier_type', array_keys($poolCounts))
                    ->selectRaw('courier_type, COUNT(*) as cnt')
                    ->groupBy('courier_type')
                    ->get();
                foreach ($rows as $r) {
                    $poolCounts[(string) $r->courier_type] = (int) $r->cnt;
                }
            }
        } catch (\Throwable) {
        }

        return array_merge($cp, [
            'central_couriers' => $maskedCentral,
            'central_fraud_api_key' => '',
            'central_fraud_api_key_set' => $keySet,
            'central_fraud_api_key_masked' => $keySet && $keyLast4 !== '' ? '••••' . $keyLast4 : '',
            'central_fraud_api_secret' => '',
            'central_fraud_api_secret_set' => $secSet,
            'central_fraud_api_secret_masked' => $secSet && $secLast4 !== '' ? '••••' . $secLast4 : '',
            'shared_fallback_pool_count' => array_sum($poolCounts),
            'shared_fallback_pool_by_courier' => $poolCounts,
        ]);
    }

    /** @param array<string, mixed> $sms */
    private function smsView(array $sms): array
    {
        $set = ! empty($sms['api_key_enc']);
        $last4 = $set ? (string) ($sms['api_key_last4'] ?? '') : '';
        unset($sms['api_key_enc']);

        return array_merge($sms, [
            'api_key' => '',
            'api_key_set' => $set,
            'api_key_last4' => $last4,
            'api_key_masked' => $set ? '••••'.$last4 : '',
        ]);
    }

    /**
     * Stored rows keyed by section, cached briefly and invalidated on
     * every save. Any failure (table not migrated yet, database or
     * cache down) returns [] so callers serve the defaults - the site
     * must never break because a settings table is missing.
     *
     * @return array<string, mixed>
     */
    private function stored(): array
    {
        try {
            $rows = Cache::remember(self::CACHE_KEY, 300, function () {
                try {
                    return PlatformSetting::whereIn('key', self::SECTIONS)
                        ->get()
                        ->mapWithKeys(fn (PlatformSetting $r) => [$r->key => is_array($r->value) ? $r->value : []])
                        ->all();
                } catch (Throwable) {
                    // Null is not cached by remember(), so the next
                    // request retries instead of pinning the failure.
                    return null;
                }
            });
        } catch (Throwable) {
            return [];
        }

        return is_array($rows) ? $rows : [];
    }

    private function forgetCache(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (Throwable) {
            // The 5-minute TTL still bounds staleness.
        }
    }

    /**
     * $over wins key by key; two associative arrays merge one level
     * (contact), a list always replaces whole.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    private function mergeSection(array $base, array $over): array
    {
        foreach ($over as $key => $value) {
            if (is_array($value) && is_array($base[$key] ?? null)
                && $value !== [] && ! array_is_list($value) && ! array_is_list($base[$key])) {
                $base[$key] = array_merge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }
}
