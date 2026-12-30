<?php

namespace App\Services\Ai;

use App\Models\SellerSetting;
use App\Models\User;
use App\Services\SettingsService;
use InvalidArgumentException;

/**
 * Per-seller AI pipeline feature flag and configuration resolver.
 * Every existing shop defaults strictly to `legacy` so legacy behavior
 * remains 100% unchanged until explicitly opted into `shadow` or `ai_first`.
 *
 * Also enforces the platform-wide emergency switch `ai.force_legacy_all`
 * immediately within a single request (no stale cache).
 */
class SellerAiSettingsService
{
    public const FORCE_LEGACY_KEY = 'ai.force_legacy_all';

    public function __construct(
        private readonly ?SettingsService $settings = null,
        private readonly ?AiAuditService $audit = null,
    ) {}

    public function forBusiness(int $businessId): SellerSetting
    {
        if (SchemaGuard::hasTable('seller_settings')) {
            $existing = SellerSetting::forBusiness($businessId)->first();
            if ($existing) {
                return $existing;
            }
        }

        return new SellerSetting([
            'business_id' => $businessId,
            'ai_pipeline_mode' => SellerSetting::PIPELINE_LEGACY,
            'ai_mode' => null,
            'tone' => 'friendly',
            'languages_json' => ['bn', 'banglish', 'en'],
            'outside_hours_action' => 'auto',
            'handoff_sla_minutes' => 15,
            'ai_disclosure_enabled' => false,
            'daily_llm_cap' => null,
            'notify_channels_json' => ['dashboard'],
            'webhook_retention_days' => 30,
            'snapshot_retention_days' => 90,
        ]);
    }

    /**
     * Global emergency switch ("Force legacy for all shops").
     * Read directly from DB so toggling takes effect within ONE request.
     */
    public function isForceLegacyAll(): bool
    {
        if (! SchemaGuard::hasTable('settings')) {
            return false;
        }

        $svc = $this->settings ?? app(SettingsService::class);

        return (bool) $svc->get(self::FORCE_LEGACY_KEY, false);
    }

    public function setForceLegacyAll(bool $enabled, ?User $actor = null): bool
    {
        $prev = $this->isForceLegacyAll();
        $svc = $this->settings ?? app(SettingsService::class);
        $svc->set(self::FORCE_LEGACY_KEY, $enabled, $actor?->id);

        ($this->audit ?? app(AiAuditService::class))->record(
            action: 'force_legacy_toggled',
            actor: $actor,
            businessId: null,
            targetType: 'platform',
            targetId: null,
            from: $prev ? 'on' : 'off',
            to: $enabled ? 'on' : 'off',
        );

        return $enabled;
    }

    /**
     * Stored per-shop pipeline mode ignoring the global emergency switch
     * (used for displaying the shop's configured value in Admin UI).
     */
    public function rawPipelineMode(int $businessId): string
    {
        return (string) ($this->forBusiness($businessId)->ai_pipeline_mode ?: SellerSetting::PIPELINE_LEGACY);
    }

    /**
     * Effective pipeline mode: immediately returns `legacy` when the global
     * emergency switch "Force legacy for all shops" is enabled.
     */
    public function pipelineMode(int $businessId): string
    {
        if ($this->isForceLegacyAll()) {
            return SellerSetting::PIPELINE_LEGACY;
        }

        return $this->rawPipelineMode($businessId);
    }

    public function isLegacy(int $businessId): bool
    {
        return $this->pipelineMode($businessId) === SellerSetting::PIPELINE_LEGACY;
    }

    public function isShadow(int $businessId): bool
    {
        return $this->pipelineMode($businessId) === SellerSetting::PIPELINE_SHADOW;
    }

    public function isAiFirst(int $businessId): bool
    {
        return $this->pipelineMode($businessId) === SellerSetting::PIPELINE_AI_FIRST;
    }

    /**
     * Per-seller feature flag for AI v2 Commerce (visual matching, product-aware
     * quantity engine, strict state machine, order update/cancel).
     */
    public function isV2CommerceEnabled(int $businessId): bool
    {
        if ($businessId <= 0 || ! SchemaGuard::hasTable('seller_settings') || ! SchemaGuard::hasColumn('seller_settings', 'ai_v2_commerce_enabled')) {
            return false;
        }

        return (bool) ($this->forBusiness($businessId)->ai_v2_commerce_enabled ?? false);
    }

    public function setV2CommerceEnabled(int $businessId, bool $enabled, ?User $actor = null): SellerSetting
    {
        $from = $this->isV2CommerceEnabled($businessId);

        $row = SellerSetting::updateOrCreate(
            ['business_id' => $businessId],
            ['ai_v2_commerce_enabled' => $enabled],
        );

        if ($actor !== null || $from !== $enabled) {
            ($this->audit ?? app(AiAuditService::class))->record(
                action: 'v2_commerce_toggled',
                actor: $actor,
                businessId: $businessId,
                targetType: 'business',
                targetId: $businessId,
                from: $from ? 'on' : 'off',
                to: $enabled ? 'on' : 'off',
            );
        }

        return $row;
    }

    public function setPipelineMode(int $businessId, string $mode, ?User $actor = null): SellerSetting
    {
        if (! in_array($mode, SellerSetting::PIPELINE_MODES, true)) {
            throw new InvalidArgumentException("Invalid AI pipeline mode: {$mode}");
        }

        $from = $this->rawPipelineMode($businessId);

        $row = SellerSetting::updateOrCreate(
            ['business_id' => $businessId],
            ['ai_pipeline_mode' => $mode],
        );

        if ($actor !== null || $from !== $mode) {
            ($this->audit ?? app(AiAuditService::class))->record(
                action: 'pipeline_mode_changed',
                actor: $actor,
                businessId: $businessId,
                targetType: 'business',
                targetId: $businessId,
                from: $from,
                to: $mode,
            );
        }

        return $row;
    }

    public function whatsappDirectEnabled(int $businessId): bool
    {
        if (! SchemaGuard::hasTable('seller_settings') || ! SchemaGuard::hasColumn('seller_settings', 'whatsapp_direct_enabled')) {
            return false;
        }

        return (bool) ($this->forBusiness($businessId)->whatsapp_direct_enabled ?? false);
    }

    public function whatsappOrderUpdatesEnabled(int $businessId): bool
    {
        if (! SchemaGuard::hasTable('seller_settings') || ! SchemaGuard::hasColumn('seller_settings', 'whatsapp_order_updates_enabled')) {
            return false;
        }

        return (bool) ($this->forBusiness($businessId)->whatsapp_order_updates_enabled ?? false);
    }

    public function setWhatsappDirectEnabled(int $businessId, bool $enabled, ?User $actor = null): SellerSetting
    {
        $from = $this->whatsappDirectEnabled($businessId);

        $row = SellerSetting::updateOrCreate(
            ['business_id' => $businessId],
            ['whatsapp_direct_enabled' => $enabled],
        );

        if ($actor !== null || $from !== $enabled) {
            ($this->audit ?? app(AiAuditService::class))->record(
                action: 'whatsapp_direct_enabled_changed',
                actor: $actor,
                businessId: $businessId,
                targetType: 'business',
                targetId: $businessId,
                from: $from ? 'enabled' : 'disabled',
                to: $enabled ? 'enabled' : 'disabled',
            );
        }

        return $row;
    }
}
