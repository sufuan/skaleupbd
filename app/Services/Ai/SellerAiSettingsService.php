<?php

namespace App\Services\Ai;

use App\Models\SellerSetting;
use InvalidArgumentException;

/**
 * Per-seller AI pipeline feature flag and configuration resolver.
 * Every existing shop defaults strictly to `legacy` so legacy behavior
 * remains 100% unchanged until explicitly opted into `shadow` or `ai_first`.
 */
class SellerAiSettingsService
{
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
            'outside_hours_action' => 'draft',
            'handoff_sla_minutes' => 15,
            'notify_channels_json' => ['dashboard'],
            'webhook_retention_days' => 30,
            'snapshot_retention_days' => 90,
        ]);
    }

    public function pipelineMode(int $businessId): string
    {
        return (string) ($this->forBusiness($businessId)->ai_pipeline_mode ?: SellerSetting::PIPELINE_LEGACY);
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

    public function setPipelineMode(int $businessId, string $mode): SellerSetting
    {
        if (! in_array($mode, SellerSetting::PIPELINE_MODES, true)) {
            throw new InvalidArgumentException("Invalid AI pipeline mode: {$mode}");
        }

        return SellerSetting::updateOrCreate(
            ['business_id' => $businessId],
            ['ai_pipeline_mode' => $mode],
        );
    }
}
