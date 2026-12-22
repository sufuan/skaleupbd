<?php

namespace Database\Factories;

use App\Models\EvalCase;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EvalCase> */
class EvalCaseFactory extends Factory
{
    protected $model = EvalCase::class;

    public function definition(): array
    {
        return [
            'case_key' => 'case-' . uniqid(),
            'category' => 'price',
            'language' => 'banglish',
            'turns_json' => [['role' => 'customer', 'text' => 'dam koto?']],
            'summary_json' => null,
            'expected_json' => [
                'intent' => 'price',
                'action' => 'clarify',
                'language' => 'banglish',
                'must_not_hallucinate' => true,
            ],
            'is_golden' => true,
        ];
    }
}
