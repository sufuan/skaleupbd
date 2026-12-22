<?php

namespace Database\Factories;

use App\Models\Business;
use App\Models\KnowledgeChunk;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<KnowledgeChunk> */
class KnowledgeChunkFactory extends Factory
{
    protected $model = KnowledgeChunk::class;

    public function definition(): array
    {
        $content = 'Inside Dhaka delivery charge 60 taka, outside Dhaka 120 taka.';

        return [
            'business_id' => fn () => Business::create([
                'name' => fake()->company(),
                'public_id' => 'shop-' . uniqid(),
                'status' => 'approved',
            ])->id,
            'source_type' => 'faq',
            'source_id' => null,
            'chunk_index' => 0,
            'title' => 'Delivery FAQ',
            'content' => $content,
            'search_text' => strtolower($content),
            'embedding_model' => null,
            'embedding_json' => null,
            'token_count' => 14,
            'content_hash' => hash('sha256', $content),
        ];
    }
}
