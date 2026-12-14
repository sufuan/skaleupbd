<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\KnowledgeEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiTrainingTest extends TestCase
{
    use RefreshDatabase;

    private function shop(): array
    {
        $biz = Business::create(['name' => 'Test Shop', 'public_id' => 'test-shop-' . uniqid(), 'status' => 'approved']);
        $user = User::create([
            'name' => 'Owner', 'email' => 'owner-' . uniqid() . '@example.com',
            'password' => bcrypt('password123'), 'role' => 'admin',
            'business_id' => $biz->id, 'is_owner' => true,
        ]);
        $pack = \App\Models\PointPack::where('is_active', true)->orderBy('price_bdt')->firstOrFail();
        app(\App\Services\TokenService::class)->purchase($biz->id, $pack->id, null, 'test', 'training test', $user->id);
        \App\Models\ApiKey::create([
            'business_id' => $biz->id,
            'key_hash' => hash('sha256', 'sk_' . str_repeat('c', 48)),
            'last4' => 'cccc', 'scopes' => [],
        ]);

        return [$biz, $user];
    }

    public function test_shop_rule_add_and_delete(): void
    {
        [$biz, $user] = $this->shop();
        $this->actingAs($user)->post('/settings/ai-training/rules', ['rule' => 'Free delivery on 2+ items'])->assertRedirect();
        $this->actingAs($user)->post('/settings/ai-training/rules', ['rule' => 'No bargaining on Friday'])->assertRedirect();
        $training = app(\App\Services\SettingsService::class)->bizGet($biz->id, "ai.{$biz->id}.training", 'ai.training', []);
        $this->assertSame(['Free delivery on 2+ items', 'No bargaining on Friday'], $training['shop_rules']);

        $this->actingAs($user)->delete('/settings/ai-training/rules/0')->assertRedirect();
        $training = app(\App\Services\SettingsService::class)->bizGet($biz->id, "ai.{$biz->id}.training", 'ai.training', []);
        $this->assertSame(['No bargaining on Friday'], $training['shop_rules']);
        $this->actingAs($user)->delete('/settings/ai-training/rules/9')->assertNotFound();
    }

    public function test_delivery_charges_save_to_brain_keys_and_knowledge(): void
    {
        [$biz, $user] = $this->shop();
        $this->actingAs($user)->post('/settings/ai-training/profile', [
            'delivery_inside' => 70, 'delivery_outside' => 130,
        ])->assertRedirect();
        $settings = app(\App\Services\SettingsService::class);
        $this->assertSame(70.0, (float) $settings->bizGet($biz->id, "business.{$biz->id}.default_delivery_cost", 'business.default_delivery_cost'));
        $this->assertSame(130.0, (float) $settings->bizGet($biz->id, "business.{$biz->id}.default_delivery_cost_outside", 'business.default_delivery_cost_outside'));
        $entry = KnowledgeEntry::where('business_id', $biz->id)->where('title', 'Delivery & COD')->first();
        $this->assertNotNull($entry);
        $this->assertStringContainsString('70', $entry->body);
        $this->assertStringContainsString('130', $entry->body);
    }

    public function test_learn_without_past_chats_is_honest(): void
    {
        [, $user] = $this->shop();
        $this->actingAs($user)->post('/settings/ai-training/learn')
            ->assertRedirect()->assertSessionHas('error');
    }

    public function test_approve_suggestion_adds_to_brain_and_reject_removes(): void
    {
        [$biz, $user] = $this->shop();
        app(\App\Services\SettingsService::class)->set("ai.{$biz->id}.training", [
            'shop_rules' => [],
            'suggestions' => [
                ['type' => 'rule', 'rule' => 'Free delivery on 2+ items'],
                ['type' => 'qa', 'question' => 'gift wrapping hobe ki', 'answer' => 'Ji, free.'],
                ['type' => 'rule', 'rule' => 'Wrong suggestion'],
            ],
        ], $user->id);

        $this->actingAs($user)->post('/settings/ai-training/suggestions/0/approve')->assertRedirect();
        $this->actingAs($user)->post('/settings/ai-training/suggestions/0/approve')->assertRedirect();
        $this->actingAs($user)->post('/settings/ai-training/suggestions/0/reject')->assertRedirect();

        $t = app(\App\Services\SettingsService::class)->bizGet($biz->id, "ai.{$biz->id}.training", 'ai.training', []);
        $this->assertSame(['Free delivery on 2+ items'], $t['shop_rules']);
        $this->assertSame([], $t['suggestions']);
        $this->assertDatabaseHas('knowledge_entries', ['business_id' => $biz->id, 'title' => 'gift wrapping hobe ki', 'body' => 'Ji, free.']);
    }

    public function test_teach_then_test_box_answers_from_saved_qa(): void
    {
        [$biz, $user] = $this->shop();
        // Before teaching, only the brain's generic rule answers.
        $this->actingAs($user)->postJson('/settings/ai-training/test', ['text' => 'gift wrapping hobe ki?'])
            ->assertOk()->assertJson(['matched' => true, 'source' => 'rule']);
        // A truly unknown question: honest no-match, nothing invented.
        $this->actingAs($user)->postJson('/settings/ai-training/test', ['text' => 'zxqw blorp fnord?'])
            ->assertOk()->assertJson(['matched' => false]);

        $this->actingAs($user)->post('/settings/ai-training/teach', [
            'question' => 'gift wrapping hobe ki', 'answer' => 'Ji, gift wrapping free te kore dei.',
        ])->assertRedirect();
        $this->assertDatabaseHas('knowledge_entries', ['business_id' => $biz->id, 'title' => 'gift wrapping hobe ki']);

        $this->actingAs($user)->postJson('/settings/ai-training/test', ['text' => 'gift wrapping hobe ki?'])
            ->assertOk()->assertJson(['matched' => true, 'source' => 'qa'])
            ->assertJsonPath('reply', 'Ji, gift wrapping free te kore dei.');
    }
}
