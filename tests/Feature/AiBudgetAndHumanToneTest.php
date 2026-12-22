<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Product;
use App\Services\Ai\Pipeline\ReplyValidator;
use App\Services\Ai\PromptLoader;
use App\Services\Ai\Tools\SearchProductsTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiBudgetAndHumanToneTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_products_tool_filters_by_max_price(): void
    {
        $biz = Business::create(['name' => 'Budget Test Shop', 'public_id' => 'budget-test-'.uniqid()]);
        Product::create([
            'business_id' => $biz->id,
            'name' => 'Leather Wallet',
            'sku' => 'LW-001',
            'price' => 650,
            'stock_qty' => 10,
        ]);
        Product::create([
            'business_id' => $biz->id,
            'name' => 'Cotton Panjabi',
            'sku' => 'CP-001',
            'price' => 1250,
            'stock_qty' => 5,
        ]);
        Product::create([
            'business_id' => $biz->id,
            'name' => 'Silk Saree',
            'sku' => 'SS-001',
            'price' => 3400,
            'stock_qty' => 4,
        ]);

        $tool = app(SearchProductsTool::class);
        $res = $tool->execute($biz->id, ['query' => '', 'max_price' => 2000, 'limit' => 5]);

        $this->assertSame(2000.0, $res['max_price']);
        $this->assertSame(2, $res['count']);
        $names = array_column($res['products'], 'name');
        $this->assertContains('Leather Wallet', $names);
        $this->assertContains('Cotton Panjabi', $names);
        $this->assertNotContains('Silk Saree', $names);
    }

    public function test_reply_validator_allows_customer_budget_from_search_tool_and_blocks_hallucinated_price(): void
    {
        $biz = Business::create(['name' => 'Budget Test Shop', 'public_id' => 'budget-test-'.uniqid()]);
        $validator = app(ReplyValidator::class);

        $toolTraces = [
            [
                'tool' => 'SearchProductsTool',
                'result' => [
                    'query' => '',
                    'max_price' => 2000.0,
                    'count' => 2,
                    'products' => [
                        ['id' => 1, 'name' => 'Cotton Panjabi', 'price' => 1250.0, 'effective_price' => 1250.0],
                        ['id' => 2, 'name' => 'Leather Wallet', 'price' => 650.0, 'effective_price' => 650.0],
                    ],
                ],
            ],
            [
                'tool' => 'GetDeliveryInfoTool',
                'result' => [
                    'inside_dhaka_charge' => 60.0,
                    'outside_dhaka_charge' => 120.0,
                ],
            ],
        ];

        $understanding = [
            'language' => 'banglish',
            'intents' => ['gift', 'delivery'],
            'entities' => ['budget' => 2000],
        ];

        $ok = $validator->validate(
            $biz->id,
            '2000 takar moddhe gift er jonno Cotton Panjabi (1250 taka) ba Leather Wallet (650 taka) dekhte paren. Dhaka r vitor delivery charge 60 taka ar baire 120 taka.',
            $understanding,
            $toolTraces,
            ['amar cousin er jonno gift, 2000 takar moddhe ki ache, delivery kalke pabo?'],
        );

        $this->assertTrue($ok['passed'], 'Expected budget reply to pass validation, got: '.implode(', ', $ok['violations']));

        $bad = $validator->validate(
            $biz->id,
            '2000 takar moddhe amader kache 999 takar ekta watch ache.',
            $understanding,
            $toolTraces,
            ['amar cousin er jonno gift, 2000 takar moddhe ki ache'],
        );

        $this->assertFalse($bad['passed']);
        $this->assertContains('ungrounded_money_figure:999', $bad['violations']);
    }

    public function test_reply_generator_v3_prompt_loads_with_hash(): void
    {
        $pv = app(PromptLoader::class)->load('reply_generator', 'v3');
        $this->assertSame('reply_generator', $pv->name);
        $this->assertSame('v3', $pv->version);
        $this->assertNotEmpty($pv->sha256);
        $this->assertStringContainsString('Human Bangladeshi Chat Style', $pv->body);
    }
}
