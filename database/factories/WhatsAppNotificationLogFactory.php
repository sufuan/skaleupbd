<?php

namespace Database\Factories;

use App\Models\WhatsAppNotificationLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WhatsAppNotificationLog>
 */
class WhatsAppNotificationLogFactory extends Factory
{
    protected $model = WhatsAppNotificationLog::class;

    public function definition(): array
    {
        return [
            'business_id' => 1,
            'order_id' => $this->faker->unique()->numberBetween(1000, 999999),
            'status_event' => 'Shipped',
            'template_id' => null,
            'customer_id' => null,
            'wamid' => null,
            'state' => WhatsAppNotificationLog::STATE_QUEUED,
            'skip_or_error_reason' => null,
        ];
    }
}
