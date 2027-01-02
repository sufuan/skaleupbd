<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Product;
use App\Services\Ai\Pipeline\PolicyEngine;
use App\Services\Ai\Tools\GetProductDetailsTool;
use App\Services\Ai\Tools\SearchProductsTool;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 2 baseline guard: fills two gaps not covered by the 12-area
 * UnifiedBrainRegressionSuiteTest, so later phases (sales agent, follow-ups)
 * cannot silently break them.
 *   1. Human takeover pause + explicit "Resume AI" + per-seller override.
 *   2. Tool-level cross-seller access by raw product id.
 */
class Phase2BaselineGuardTest extends TestCase
{
    use RefreshDatabase;

    private function biz(string $name): Business
    {
        return Business::create(['name' => $name, 'public_id' => 'p2-'.uniqid()]);
    }

    private function conv(Business $b): Conversation
    {
        return Conversation::create([
            'business_id' => $b->id,
            'channel' => 'facebook',
            'external_id' => 'p2-'.uniqid(),
            'customer_name' => 'Customer',
        ]);
    }

    private function staffReply(Conversation $c, array $meta = [], ?\DateTimeInterface $at = null): ChatMessage
    {
        $m = ChatMessage::create([
            'business_id' => $c->business_id,
            'conversation_id' => $c->id,
            'direction' => 'out',
            'sender' => 'staff',
            'body' => 'Ami dekhchi',
            'status' => 'sent',
            'meta' => $meta ?: null,
        ]);
        if ($at) {
            $m->forceFill(['created_at' => $at])->save();
        }

        return $m;
    }

    public function test_recent_staff_reply_pauses_ai_and_pause_expires_so_ai_resumes(): void
    {
        $c = $this->conv($this->biz('Pause Shop'));
        $engine = app(PolicyEngine::class);

        $this->assertNull($engine->recentHumanTakeoverUntil($c), 'no staff reply -> AI is free');

        $this->staffReply($c);
        $until = $engine->recentHumanTakeoverUntil($c);
        $this->assertNotNull($until, 'fresh staff reply must pause AI');
        $this->assertTrue($until->isFuture());

        // Same conversation, staff reply older than the pause window -> AI resumes on its own.
        $c2 = $this->conv($this->biz('Expired Pause Shop'));
        $this->staffReply($c2, [], now()->subMinutes(120));
        $this->assertNull($engine->recentHumanTakeoverUntil($c2), 'expired pause must let AI resume');
    }

    public function test_explicit_resume_ai_overrides_a_recent_staff_reply(): void
    {
        $c = $this->conv($this->biz('Resume Shop'));
        $this->staffReply($c, [], now()->subMinutes(2));
        $engine = app(PolicyEngine::class);
        $this->assertNotNull($engine->recentHumanTakeoverUntil($c));

        $c->state_data = ['ai_resumed_at' => now()->toDateTimeString()];
        $c->save();

        $this->assertNull($engine->recentHumanTakeoverUntil($c->fresh()), 'Resume AI must work immediately');
    }

    public function test_platform_api_echo_never_counts_as_a_human_takeover(): void
    {
        $c = $this->conv($this->biz('Echo Shop'));
        $this->staffReply($c, ['sent_via' => 'api']);
        $this->staffReply($c, ['source' => 'platform_api_echo']);

        $this->assertNull(app(PolicyEngine::class)->recentHumanTakeoverUntil($c));
    }

    public function test_takeover_pause_override_is_per_seller_and_zero_disables_it(): void
    {
        $a = $this->biz('Seller A');
        $b = $this->biz('Seller B');
        app(SettingsService::class)->set("ai.{$a->id}.behavior", ['human_takeover_pause_minutes' => 0]);

        $ca = $this->conv($a);
        $cb = $this->conv($b);
        $this->staffReply($ca);
        $this->staffReply($cb);

        $engine = app(PolicyEngine::class);
        $this->assertNull($engine->recentHumanTakeoverUntil($ca), 'seller A disabled the pause');
        $this->assertNotNull($engine->recentHumanTakeoverUntil($cb), "seller A's setting must not leak to seller B");
    }

    public function test_tools_never_return_another_sellers_product_even_by_raw_id(): void
    {
        $a = $this->biz('Tool Seller A');
        $b = $this->biz('Tool Seller B');
        $pa = Product::create(['business_id' => $a->id, 'name' => 'Cotton Panjabi', 'sku' => 'A-1', 'price' => 900, 'stock_qty' => 5, 'manage_stock' => true]);
        $pb = Product::create(['business_id' => $b->id, 'name' => 'Secret Watch', 'sku' => 'B-1', 'price' => 5000, 'stock_qty' => 5, 'manage_stock' => true]);

        $details = app(GetProductDetailsTool::class);
        $own = $details->execute($a->id, ['product_id' => $pa->id]);
        $this->assertTrue($own['found']);
        $this->assertFalse($details->execute($a->id, ['product_id' => $pb->id])['found'], 'A must not read B product by id');
        $this->assertFalse($details->execute($b->id, ['product_id' => $pa->id])['found'], 'B must not read A product by id');

        // The tool echoes the query text itself, so assert on the result set, not the raw JSON.
        $search = app(SearchProductsTool::class)->execute($a->id, ['query' => 'Secret Watch']);
        $this->assertSame(0, (int) $search['count'], "A's search must not surface B's product");
        $this->assertSame([], $search['products']);

        $ownSearch = app(SearchProductsTool::class)->execute($a->id, ['query' => 'Cotton Panjabi']);
        $this->assertSame(1, (int) $ownSearch['count']);
    }
}
