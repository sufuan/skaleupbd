<?php

namespace Database\Factories;

use App\Models\WebhookEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<WebhookEvent> */
class WebhookEventFactory extends Factory
{
    protected $model = WebhookEvent::class;

    public function definition(): array
    {
        return [
            'provider' => 'zernio',
            'event_id' => 'evt-' . uniqid(),
            'event_type' => 'message.received',
            'business_id' => null,
            'payload_enc' => ['event' => 'message.received', 'message' => ['text' => 'dam koto?']],
            'status' => 'pending',
            'attempts' => 0,
            'received_at' => now(),
        ];
    }
}
