<?php

namespace Database\Factories;

use App\Models\WhatsAppTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WhatsAppTemplate>
 */
class WhatsAppTemplateFactory extends Factory
{
    protected $model = WhatsAppTemplate::class;

    public function definition(): array
    {
        return [
            'business_id' => 1,
            'whatsapp_account_id' => 1,
            'meta_template_id' => (string) $this->faker->numerify('############'),
            'name' => 'order_update',
            'language' => 'bn',
            'category' => WhatsAppTemplate::CATEGORY_UTILITY,
            'status' => WhatsAppTemplate::STATUS_APPROVED,
            'components_json' => [
                ['type' => 'BODY', 'text' => 'প্রিয় {{1}}, আপনার অর্ডার {{2}} এখন {{3}} অবস্থায় আছে।'],
            ],
            'purpose' => 'order_update',
            'param_map_json' => ['customer_name', 'order_number', 'order_status'],
            'last_synced_at' => now(),
        ];
    }
}
