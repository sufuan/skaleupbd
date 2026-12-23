<?php

namespace Database\Factories;

use App\Models\WhatsAppAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WhatsAppAccount>
 */
class WhatsAppAccountFactory extends Factory
{
    protected $model = WhatsAppAccount::class;

    public function definition(): array
    {
        return [
            'business_id' => 1,
            'waba_id' => (string) $this->faker->numerify('##############'),
            'phone_number_id' => (string) $this->faker->unique()->numerify('##############'),
            'display_phone_number' => '+8801581523795',
            'verified_name' => 'Demo Shop',
            'access_token_enc' => 'fake_wa_token_'.Str::random(24),
            'app_secret_enc' => 'fake_wa_secret_'.Str::random(24),
            'verify_token_enc' => 'fake_wa_verify_'.Str::random(24),
            'webhook_key' => Str::random(48),
            'status' => WhatsAppAccount::STATUS_PENDING,
        ];
    }
}
