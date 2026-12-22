<?php

namespace Database\Factories;

use App\Models\Business;
use App\Models\SellerSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SellerSetting> */
class SellerSettingFactory extends Factory
{
    protected $model = SellerSetting::class;

    public function definition(): array
    {
        return [
            'business_id' => fn () => Business::create([
                'name' => fake()->company(),
                'public_id' => 'shop-' . uniqid(),
                'status' => 'approved',
            ])->id,
            'ai_pipeline_mode' => SellerSetting::PIPELINE_LEGACY,
            'ai_mode' => null,
            'tone' => 'friendly',
            'languages_json' => ['bn', 'banglish', 'en'],
            'business_hours_json' => null,
            'outside_hours_action' => 'draft',
            'handoff_sla_minutes' => 15,
            'notify_channels_json' => ['dashboard'],
            'webhook_retention_days' => 30,
            'snapshot_retention_days' => 90,
        ];
    }
}
