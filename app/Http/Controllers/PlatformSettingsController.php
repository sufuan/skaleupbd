<?php

namespace App\Http\Controllers;

use App\Services\PlatformDynamicSettings;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Platform-dynamic Settings writes (AI Studio Settings backend round,
 * 2026-12-19): six POST endpoints, one per admin Settings section.
 *
 * Platform admin only, twice over: the RouteRegistry declares them
 * platform-context, and every method checks is_platform_admin itself
 * (the PermissionGate steps aside for a pending shop's owner, so the
 * registry alone is not the whole guard). A platform admin inside
 * view-as-seller keeps full power here too (owner rule 2026-12-10) -
 * these are platform sections, never the viewed shop's data.
 *
 * Every form may submit its whole section or only the fields it
 * changed: all fields are `sometimes` and the save merges over what is
 * stored. Lists replace whole; landing.contact merges key by key.
 * Unknown fields are dropped by validation, never stored.
 *
 * Enforcement honesty (see PlatformDynamicSettings): maintenance_mode
 * and registration_open are enforced by middleware; SMS / courier /
 * call-center pricing / AI limits are stored and returned in props
 * only in this round - the live engines keep their existing settings
 * and tables, and call_center_pricing.packages never overwrites the
 * real CallPackage / CallMinutePack tables.
 */
class PlatformSettingsController extends Controller
{
    public function __construct(private readonly PlatformDynamicSettings $settings) {}

    public function branding(Request $request): RedirectResponse|JsonResponse
    {
        $data = $this->validated($request, [
            'site_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'tagline' => ['sometimes', 'nullable', 'string', 'max:300'],
            // The design's Upload Logo reads the file in the browser
            // and sends a data URL in this same field, so an image
            // data URL is a real payload here, not an attack: it is
            // decoded, verified as an image and stored as a file
            // below. Plain links stay short in practice.
            'logo_url' => ['sometimes', 'nullable', 'string', 'max:6000000', $this->safeImage()],
            'favicon_url' => ['sometimes', 'nullable', 'string', 'max:6000000', $this->safeImage()],
            'announcement_enabled' => ['sometimes', 'boolean'],
            'announcement_text' => ['sometimes', 'nullable', 'string', 'max:500'],
            'announcement_link' => ['sometimes', 'nullable', 'string', 'max:2048', $this->safeUrl()],
            'registration_open' => ['sometimes', 'boolean'],
            'maintenance_mode' => ['sometimes', 'boolean'],
            'maintenance_message' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);
        foreach (['logo_url', 'favicon_url'] as $field) {
            if (str_starts_with((string) ($data[$field] ?? ''), 'data:image/')) {
                $data[$field] = $this->storeUploadedImage($field, (string) $data[$field]);
            }
        }

        return $this->respond($request, 'branding', $data, __('Branding settings saved'));
    }

    public function landing(Request $request): RedirectResponse|JsonResponse
    {
        $data = $this->validated($request, [
            'hero_badge' => ['sometimes', 'nullable', 'string', 'max:300'],
            'hero_title' => ['sometimes', 'nullable', 'string', 'max:300'],
            'hero_subtitle' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'hero_cta' => ['sometimes', 'nullable', 'string', 'max:120'],
            'hero_secondary_cta' => ['sometimes', 'nullable', 'string', 'max:120'],
            // Free-form content blocks exactly as the form builds them
            // (title/text/icon, question/answer, step...), bounded in
            // count, depth and string size. Empty = built-in content.
            'features' => ['sometimes', 'array', 'max:50', $this->contentList()],
            'how_it_works' => ['sometimes', 'array', 'max:50', $this->contentList()],
            'faqs' => ['sometimes', 'array', 'max:100', $this->contentList()],
            'footer_about' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'footer_copyright' => ['sometimes', 'nullable', 'string', 'max:300'],
            'contact' => ['sometimes', 'array'],
            'contact.phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'contact.whatsapp' => ['sometimes', 'nullable', 'string', 'max:40'],
            'contact.email' => ['sometimes', 'nullable', 'string', 'max:190'],
            'contact.address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'sync_pricing_from_packages' => ['sometimes', 'boolean'],
        ]);

        return $this->respond($request, 'landing', $data, __('Landing settings saved'));
    }

    public function smsOtp(Request $request): RedirectResponse|JsonResponse
    {
        $data = $this->validated($request, [
            'provider' => ['sometimes', 'nullable', 'string', 'in:nishchit,amarsms'],
            'sender_id' => ['sometimes', 'nullable', 'string', 'max:60'],
            'mode' => ['sometimes', 'nullable', 'string', 'in:demo,live'],
            'api_key' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'rate_bdt' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'otp_length' => ['sometimes', 'integer', 'min:4', 'max:10'],
            'otp_expiry_minutes' => ['sometimes', 'integer', 'min:1', 'max:120'],
            'max_otp_per_hour' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'admin_alert_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        // The key is stored only encrypted; a blank (or absent) key on
        // save keeps the stored one, so the masked form can be saved
        // again without wiping it.
        $key = trim((string) ($data['api_key'] ?? ''));
        unset($data['api_key']);
        if (array_key_exists('rate_bdt', $data)) {
            // Scalenow SMS per-part price: Admin only, stored as integer paisa (0 = Scalenow SMS disabled).
            $data['rate_paisa'] = (int) round(((float) ($data['rate_bdt'] ?? 0)) * 100);
            unset($data['rate_bdt']);
        }
        if ($key !== '') {
            $data = array_merge($data, PlatformDynamicSettings::encryptApiKey($key));
        }

        return $this->respond($request, 'sms_otp', $data, __('SMS and OTP settings saved'));
    }

    public function courierPlatform(Request $request): RedirectResponse|JsonResponse
    {
        $data = $this->validated($request, [
            'enabled_couriers' => ['sometimes', 'array', 'max:30'],
            'enabled_couriers.*' => ['string', 'max:40'],
            'sandbox_mode' => ['sometimes', 'boolean'],
            'webhook_base_url' => ['sometimes', 'nullable', 'string', 'max:2048', $this->safeUrl()],
            'auto_sync_interval_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
        ]);
        if (isset($data['enabled_couriers'])) {
            $data['enabled_couriers'] = array_values(array_unique(array_filter(
                array_map(fn ($c) => trim((string) $c), $data['enabled_couriers']),
            )));
        }

        return $this->respond($request, 'courier_platform', $data, __('Courier platform settings saved'));
    }

    public function callCenterPricing(Request $request): RedirectResponse|JsonResponse
    {
        $data = $this->validated($request, [
            'rate_per_minute_bdt' => ['sometimes', 'numeric', 'min:0', 'max:10000'],
            'minimum_recharge_bdt' => ['sometimes', 'numeric', 'min:0', 'max:10000000'],
            'free_trial_minutes' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'included_agent_seats' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            // Stored exactly as sent. The real CallPackage /
            // CallMinutePack tables behind /admin/call-center are NOT
            // touched by this form.
            'packages' => ['sometimes', 'array', 'max:50', $this->contentList()],
        ]);

        // Owner decision 2026-12-20: sync live Call Center per-minute
        // rate and minimum recharge from Settings into the live engine
        // without touching CallPackage / CallMinutePack tables.
        if (isset($data['rate_per_minute_bdt']) && (float) $data['rate_per_minute_bdt'] > 0) {
            app(\App\Services\SettingsService::class)->setLogged('autocall.rate', (float) $data['rate_per_minute_bdt'], $request->user());
        }
        if (isset($data['minimum_recharge_bdt']) && (float) $data['minimum_recharge_bdt'] > 0) {
            $rate = isset($data['rate_per_minute_bdt']) && (float) $data['rate_per_minute_bdt'] > 0
                ? (float) $data['rate_per_minute_bdt']
                : app(\App\Services\CallCenter\CallConfigService::class)->perMinuteRate();
            $minMins = max(1, (int) floor((float) $data['minimum_recharge_bdt'] / max(0.01, $rate)));
            app(\App\Services\SettingsService::class)->setLogged('callcenter.min_recharge', $minMins, $request->user());
        }

        return $this->respond($request, 'call_center_pricing', $data, __('Call Center pricing settings saved'));
    }

    public function aiLimits(Request $request): RedirectResponse|JsonResponse
    {
        $data = $this->validated($request, [
            'default_daily_shop_cap' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'max_shops_free_tier' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'allow_custom_seller_prompts' => ['sometimes', 'boolean'],
        ]);

        return $this->respond($request, 'ai_limits', $data, __('AI limit settings saved'));
    }

    /** Platform Admin AI Integration entry — strictly forbidden for sellers. */
    public function aiIntegrationPage(Request $request): RedirectResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);

        return redirect('/settings?group=platform_ai');
    }

    /** Save global AI provider, encrypted keys, task models, fallbacks, limits & parameters. */
    public function aiIntegration(Request $request): RedirectResponse|JsonResponse
    {
        $data = $this->validated($request, [
            'enabled' => ['sometimes', 'boolean'],
            'provider' => ['sometimes', 'string', 'in:gemini,claude'],
            'gemini_api_key' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'claude_api_key' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'heavy_model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'heavy_fallback' => ['sometimes', 'nullable', 'string', 'max:120'],
            'light_model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'light_fallback' => ['sometimes', 'nullable', 'string', 'max:120'],
            'vision_model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'vision_fallback' => ['sometimes', 'nullable', 'string', 'max:120'],
            'training_model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'training_fallback' => ['sometimes', 'nullable', 'string', 'max:120'],
            'comment_model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'comment_fallback' => ['sometimes', 'nullable', 'string', 'max:120'],
            'embedding_model' => ['sometimes', 'nullable', 'string', 'max:120'],
            'temperature' => ['sometimes', 'numeric', 'min:0', 'max:1.5'],
            'max_output_tokens' => ['sometimes', 'integer', 'min:50', 'max:2000'],
            'default_monthly_conversation_limit' => ['sometimes', 'integer', 'min:0', 'max:1000000'],
            'default_monthly_cost_limit_bdt' => ['sometimes', 'numeric', 'min:0', 'max:10000000'],
            'default_over_limit_action' => ['sometimes', 'string', 'in:template,off'],
            'usd_to_bdt' => ['sometimes', 'numeric', 'min:1', 'max:500'],
        ]);

        // Encrypt keys; blank leaves existing encrypted key intact.
        $gemKey = trim((string) ($data['gemini_api_key'] ?? ''));
        $clKey = trim((string) ($data['claude_api_key'] ?? ''));
        unset($data['gemini_api_key'], $data['claude_api_key']);
        if ($gemKey !== '') {
            $data = array_merge($data, PlatformDynamicSettings::encryptNamedApiKey('gemini', $gemKey));
        }
        if ($clKey !== '') {
            $data = array_merge($data, PlatformDynamicSettings::encryptNamedApiKey('claude', $clKey));
        }

        return $this->respond($request, 'ai_integration', $data, __('AI Integration settings saved'));
    }

    /** One-click live API key & model test (Platform Admin only). */
    public function aiIntegrationTest(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate([
            'provider' => ['nullable', 'string', 'in:gemini,claude'],
            'api_key' => ['nullable', 'string', 'max:1000'],
            'model' => ['nullable', 'string', 'max:120'],
        ]);
        $provider = (string) ($data['provider'] ?? $this->settings->section('ai_integration')['provider'] ?? 'gemini');
        $res = app(\App\Services\AiTalkerService::class)->testConnection(
            $provider,
            $data['api_key'] ?? null,
            $data['model'] ?? null,
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($res, $res['ok'] ? 200 : 422);
        }

        return back()->with($res['ok'] ? 'success' : 'error', $res['detail']);
    }

    /** Per-seller AI toggle & monthly limits (Platform Admin only). */
    public function aiIntegrationSeller(Request $request, \App\Models\Business $business): RedirectResponse|JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate([
            'ai_enabled' => ['required', 'boolean'],
            'monthly_conversation_limit' => ['required', 'integer', 'min:0', 'max:1000000'],
            'monthly_cost_limit_bdt' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'over_limit_action' => ['required', 'string', 'in:template,off'],
        ]);

        $row = \App\Models\AiSellerLimit::updateOrCreate(
            ['business_id' => $business->id],
            [
                'ai_enabled' => (bool) $data['ai_enabled'],
                'monthly_conversation_limit' => (int) $data['monthly_conversation_limit'],
                'monthly_cost_limit_bdt' => (float) $data['monthly_cost_limit_bdt'],
                'over_limit_action' => (string) $data['over_limit_action'],
                'updated_by' => $request->user()->id,
            ],
        );

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => true, 'limit' => $row]);
        }

        return back()->with('success', __('Seller AI limit updated for :shop', ['shop' => $business->name]));
    }

    /** Per-seller AI pipeline mode switch (legacy|shadow|ai_first) with mandatory confirmation & audit log. */
    public function aiPipelineMode(Request $request, \App\Models\Business $business): RedirectResponse|JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate([
            'mode' => ['required', 'string', 'in:legacy,shadow,ai_first'],
            'confirmed' => ['required', 'accepted'],
        ]);

        $svc = app(\App\Services\Ai\SellerAiSettingsService::class);
        $row = $svc->setPipelineMode((int) $business->id, (string) $data['mode'], $request->user());

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => true, 'business_id' => $business->id, 'pipeline_mode' => $row->ai_pipeline_mode]);
        }

        return back()->with('success', __('Pipeline mode updated to :mode for :shop', ['mode' => $data['mode'], 'shop' => $business->name]));
    }

    /** Per-seller daily LLM budget cap & shadow-generation toggle (Platform Admin only). */
    public function aiSellerControls(Request $request, \App\Models\Business $business): RedirectResponse|JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate([
            'daily_llm_cap' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'shadow_generate_replies' => ['sometimes', 'boolean'],
        ]);

        if (\App\Services\Ai\SchemaGuard::hasTable('seller_settings')) {
            $existing = \App\Models\SellerSetting::forBusiness((int) $business->id)->first();
            $attrs = [];
            if (array_key_exists('daily_llm_cap', $data) && \App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'daily_llm_cap')) {
                $oldCap = (int) ($existing?->daily_llm_cap ?? 0);
                $newCap = max(0, (int) ($data['daily_llm_cap'] ?? 0));
                $attrs['daily_llm_cap'] = $newCap;
                $settingsSvc = app(\App\Services\SettingsService::class);
                $beh = (array) $settingsSvc->bizGet((int) $business->id, "ai.{$business->id}.behavior", 'ai.behavior', []);
                $beh['daily_llm_cap'] = $newCap;
                $settingsSvc->set("ai.{$business->id}.behavior", $beh, $request->user()?->id);
                if ($oldCap !== $newCap) {
                    app(\App\Services\Ai\AiAuditService::class)->record(
                        action: 'daily_cap_changed',
                        actor: $request->user(),
                        businessId: (int) $business->id,
                        targetType: 'business',
                        targetId: (int) $business->id,
                        from: $oldCap,
                        to: $newCap,
                    );
                }
            }
            if (array_key_exists('shadow_generate_replies', $data) && \App\Services\Ai\SchemaGuard::hasColumn('seller_settings', 'shadow_generate_replies')) {
                $oldSh = (bool) ($existing?->shadow_generate_replies ?? true);
                $newSh = (bool) $data['shadow_generate_replies'];
                $attrs['shadow_generate_replies'] = $newSh;
                if ($oldSh !== $newSh) {
                    app(\App\Services\Ai\AiAuditService::class)->record(
                        action: 'shadow_gen_toggled',
                        actor: $request->user(),
                        businessId: (int) $business->id,
                        targetType: 'business',
                        targetId: (int) $business->id,
                        from: $oldSh ? 'on' : 'off',
                        to: $newSh ? 'on' : 'off',
                    );
                }
            }
            if ($attrs !== []) {
                \App\Models\SellerSetting::updateOrCreate(['business_id' => $business->id], $attrs);
            }
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => true]);
        }

        return back()->with('success', __('Seller AI controls updated for :shop', ['shop' => $business->name]));
    }

    /** Global emergency switch: "Force legacy for all shops" — takes effect within ONE request + audit log. */
    public function aiForceLegacy(Request $request): RedirectResponse|JsonResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'confirmed' => ['required', 'accepted'],
        ]);

        $svc = app(\App\Services\Ai\SellerAiSettingsService::class);
        $enabled = $svc->setForceLegacyAll((bool) $data['enabled'], $request->user());

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => true, 'force_legacy_all' => $enabled]);
        }

        return back()->with('success', $enabled
            ? __('Emergency override ON: all shops forced to legacy pipeline immediately.')
            : __('Emergency override OFF: shops resumed their configured pipeline mode.'));
    }

    /** Admin dry-run test message against any seller's live shop rules & AI engine (never dispatches to Meta). */
    public function aiIntegrationTestMessage(Request $request): JsonResponse|RedirectResponse
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);
        $data = $request->validate([
            'business_id' => ['required', 'integer', 'exists:businesses,id'],
            'message' => ['required', 'string', 'max:1500'],
        ]);

        $bizId = (int) $data['business_id'];
        $t0 = microtime(true);
        $result = null;

        // Run the sandbox inside a rolled-back transaction so dry-run test
        // messages NEVER pollute the seller's live Inbox or AI Activity tables.
        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            $conv = \App\Models\Conversation::firstOrCreate(
                ['business_id' => $bizId, 'channel' => 'facebook', 'external_id' => 'admin-ai-sandbox'],
                ['customer_name' => 'Admin AI Test', 'ai_paused' => false, 'needs_human' => false],
            );
            $conv->forceFill(['ai_paused' => false, 'needs_human' => false])->save();

            $talker = app(\App\Services\AiTalkerService::class);
            $brain = app(\App\Services\RuleBrainService::class);
            $reply = $brain->handleIncoming($conv, trim($data['message']));
            $latencyMs = (int) round((microtime(true) - $t0) * 1000);
            $tel = $talker->lastTelemetry();

            $result = [
                'ok' => true,
                'reply' => $reply?->body,
                'status' => $reply?->status ?? 'no_reply',
                'needs_human' => (bool) $conv->fresh()->needs_human,
                'rule' => $reply?->ai_rule_id ? \App\Models\AiRule::find($reply->ai_rule_id)?->name : null,
                'model' => $tel['model'] ?? ($reply ? 'Rule Brain Template' : null),
                'fallback_used' => (bool) ($tel['fallback_used'] ?? false),
                'tokens' => (int) ($tel['tokens'] ?? 0),
                'cost_bdt' => (float) ($tel['cost_bdt'] ?? 0),
                'latency_ms' => $tel['latency_ms'] ?? $latencyMs,
            ];
        } finally {
            \Illuminate\Support\Facades\DB::rollBack();
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json($result);
        }

        return back()->with('success', $result['reply'] ? __('AI replied: ').mb_substr($result['reply'], 0, 160) : __('Handed to human (no auto reply)'));
    }

    /**
     * Platform-admin guard + validation + type normalisation: cleared
     * text fields store as '' (never null, so props keep one shape),
     * numeric strings from forms store as real numbers, booleans as
     * booleans.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        abort_unless((bool) $request->user()?->is_platform_admin, 403);

        $data = $request->validate($rules);

        foreach ($rules as $field => $rule) {
            if (str_contains($field, '.')) {
                continue;
            }
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $rule = (array) $rule;
            if (in_array('boolean', $rule, true)) {
                $data[$field] = (bool) $data[$field];
            } elseif (in_array('integer', $rule, true)) {
                $data[$field] = (int) $data[$field];
            } elseif (in_array('numeric', $rule, true)) {
                $n = $data[$field] + 0;
                $data[$field] = is_float($n) && floor($n) === $n ? (int) $n : $n;
            } elseif (in_array('string', $rule, true)) {
                $data[$field] = trim((string) ($data[$field] ?? ''));
            }
        }
        if (isset($data['contact']) && is_array($data['contact'])) {
            $data['contact'] = array_map(fn ($v) => trim((string) ($v ?? '')), $data['contact']);
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function respond(Request $request, string $section, array $data, string $message): RedirectResponse|JsonResponse
    {
        $saved = $this->settings->save($section, $data, (int) $request->user()->id);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['ok' => true, 'section' => $section, 'settings' => $saved]);
        }

        return back()->with('success', $message);
    }

    /** A safe link, or the design's uploaded image as a data URL. */
    private function safeImage(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $v = trim((string) ($value ?? ''));
            if ($v === '' || preg_match('~^(https?://|/|#)~i', $v)
                || preg_match('#^data:image/(png|jpe?g|webp|gif);base64,[A-Za-z0-9+/=\s]+$#', $v)) {
                if (! str_starts_with($v, 'data:') && mb_strlen($v) > 2048) {
                    $fail(__('The :attribute must be a web address or a page path.', ['attribute' => $attribute]));
                }

                return;
            }
            $fail(__('The :attribute must be a web address, a page path or an uploaded image.', ['attribute' => $attribute]));
        };
    }

    /**
     * Store an uploaded branding image like every other upload in the
     * app (public disk) and hand back its path. The bytes must really
     * be the image type they claim, at most 4 MB - a renamed script
     * or a giant file is refused with a field error, never stored.
     */
    private function storeUploadedImage(string $field, string $dataUrl): string
    {
        preg_match('#^data:image/(png|jpe?g|webp|gif);base64,(.+)$#s', $dataUrl, $m);
        $bytes = base64_decode(preg_replace('/\s+/', '', $m[2] ?? ''), true);
        $info = $bytes !== false && $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'][$info['mime'] ?? ''] ?? null;
        if ($bytes === false || strlen($bytes) > 4 * 1024 * 1024 || $ext === null) {
            throw ValidationException::withMessages([
                $field => __('Upload a PNG, JPG, WebP or GIF image of at most 4 MB.'),
            ]);
        }
        $path = 'platform/'.Str::random(40).'.'.$ext;
        Storage::disk('public')->put($path, $bytes);

        return '/storage/'.$path;
    }

    /**
     * A link the public page may render: http(s), a site path, an
     * anchor, or empty - never javascript:/data: and friends.
     */
    private function safeUrl(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $v = trim((string) ($value ?? ''));
            if ($v === '' || preg_match('~^(https?://|/|#)~i', $v)) {
                return;
            }
            $fail(__('The :attribute must be a web address or a page path.', ['attribute' => $attribute]));
        };
    }

    /**
     * Content blocks stay plain data: arrays, strings, numbers,
     * booleans and null, at most 4 levels deep, no string over 5000
     * characters - a form payload, never a dump.
     */
    private function contentList(): Closure
    {
        $check = function (mixed $value, int $depth) use (&$check): bool {
            if (is_array($value)) {
                if ($depth > 4 || count($value) > 200) {
                    return false;
                }
                foreach ($value as $k => $v) {
                    if ((! is_string($k) && ! is_int($k)) || (is_string($v) && mb_strlen($v) > 5000) || ! $check($v, $depth + 1)) {
                        return false;
                    }
                }

                return true;
            }

            return $value === null || is_scalar($value);
        };

        return function (string $attribute, mixed $value, Closure $fail) use ($check): void {
            if (! $check($value, 1)) {
                $fail(__('The :attribute list is too large or not plain content.', ['attribute' => $attribute]));
            }
        };
    }
}
