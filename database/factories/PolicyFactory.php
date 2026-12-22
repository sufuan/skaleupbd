<?php

namespace Database\Factories;

use App\Models\Business;
use App\Models\Policy;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Policy> */
class PolicyFactory extends Factory
{
    protected $model = Policy::class;

    public function definition(): array
    {
        return [
            'business_id' => fn () => Business::create([
                'name' => fake()->company(),
                'public_id' => 'shop-' . uniqid(),
                'status' => 'approved',
            ])->id,
            'type' => 'delivery',
            'title' => 'Delivery Charge & Time',
            'content' => 'Inside Dhaka 60 BDT (24-48h), Outside Dhaka 120 BDT (2-4 days).',
            'structured_json' => ['inside_dhaka' => 60, 'outside_dhaka' => 120],
            'is_active' => true,
        ];
    }
}
