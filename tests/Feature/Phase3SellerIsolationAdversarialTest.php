<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ChatMessage;
use App\Models\ContextSource;
use App\Models\Conversation;
use App\Models\ConversationSummary;
use App\Models\Customer;
use App\Models\Handoff;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeEntry;
use App\Models\Order;
use App\Models\Policy;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Services\Ai\Pipeline\ContextBuilder;
use App\Services\Ai\Pipeline\HybridRetriever;
use App\Services\Ai\Pipeline\KnowledgeIndexer;
use App\Services\Ai\Tools\CheckStockTool;
use App\Services\Ai\Tools\CreateOrderDraftTool;
use App\Services\Ai\Tools\EscalateToHumanTool;
use App\Services\Ai\Tools\GetDeliveryInfoTool;
use App\Services\Ai\Tools\GetShopPolicyTool;
use App\Services\Ai\Tools\LookupOrderStatusTool;
use App\Services\Ai\Tools\QuoteNegotiationTool;
use App\Services\Ai\Tools\ToolRegistry;
use App\Services\Ai\Tools\UpdateOrderDetailsTool;
use App\Services\SettingsService;
use App\Services\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Phase 3 - adversarial seller-isolation tests.
 *
 * Every test plants a "B_SECRET" marker in Seller B's data and then tries to
 * reach it from Seller A's trusted context using the SAME phone / product id /
 * order id / invoice number / conversation reference. Any appearance of a
 * marker in Seller A's output is a tenant leak.
 */
class Phase3SellerIsolationAdversarialTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '01755512345';

    private Business $a;

    private Business $b;

    private Product $pa;

    private Product $pb;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->a = Business::create(['name' => 'Seller A Shop', 'public_id' => 'p3-a-'.uniqid()]);
        $this->b = Business::create(['name' => 'Seller B Shop', 'public_id' => 'p3-b-'.uniqid()]);

        foreach ([$this->a, $this->b] as $biz) {
            app(TokenService::class)->manualCredit($biz->id, 20, 'p3 seed', null);
            SellerSetting::create([
                'business_id' => $biz->id,
                'ai_pipeline_mode' => SellerSetting::PIPELINE_AI_FIRST,
                'ai_mode' => 'full_auto',
            ]);
        }

        $this->pa = Product::create(['business_id' => $this->a->id, 'name' => 'A Cotton Panjabi', 'sku' => 'P3-A', 'price' => 900, 'stock_qty' => 9, 'manage_stock' => true]);
        $this->pb = Product::create(['business_id' => $this->b->id, 'name' => 'B_SECRET Gold Watch', 'sku' => 'P3-B-SECRET', 'price' => 7777, 'stock_qty' => 9, 'manage_stock' => true]);
    }

    private function conv(Business $biz, array $extra = []): Conversation
    {
        return Conversation::create(array_merge([
            'business_id' => $biz->id,
            'channel' => 'facebook',
            'external_id' => 'p3-'.uniqid(),
            'customer_name' => 'Shared Customer',
            'customer_phone' => self::PHONE,
            'status' => 'open',
        ], $extra));
    }

    private function order(Business $biz, string $invoice, string $phone = self::PHONE, string $status = 'Pending'): Order
    {
        $customer = Customer::firstOrCreate(
            ['business_id' => $biz->id, 'phone' => $phone],
            ['name' => $biz->id === $this->b->id ? 'B_SECRET_NAME' : 'A Buyer', 'address' => $biz->id === $this->b->id ? 'B_SECRET_ADDRESS, Dhaka' : 'A Address']
        );

        return Order::create([
            'business_id' => $biz->id,
            'customer_id' => $customer->id,
            'invoice_no' => $invoice,
            'customer_name' => $customer->name,
            'customer_phone' => $phone,
            'customer_address' => $customer->address,
            'subtotal' => 1000,
            'delivery_charge' => 80,
            'discount' => 0,
            'grand_total' => 1080,
            'status' => $status,
        ]);
    }

    private function dump(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';
    }

    // ------------------------------------------------------------------ context layer

    public function test_context_never_pulls_other_sellers_customer_summary_or_orders_for_the_same_phone(): void
    {
        $convB = $this->conv($this->b, ['customer_address' => 'B_SECRET_CONV_ADDRESS']);
        ConversationSummary::create([
            'business_id' => $this->b->id,
            'conversation_id' => $convB->id,
            'version' => 1,
            'summary_json_enc' => ['last_topic' => 'B_SECRET_TOPIC', 'products_discussed' => [['id' => $this->pb->id, 'name' => 'B_SECRET Gold Watch']]],
            'turn_count' => 2,
        ]);
        ChatMessage::create(['business_id' => $this->b->id, 'conversation_id' => $convB->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'B_SECRET_MESSAGE', 'status' => 'sent']);
        $this->order($this->b, 'B-INV-1');
        Policy::create(['business_id' => $this->b->id, 'type' => 'return', 'title' => 'B_SECRET_POLICY', 'content' => 'B_SECRET_POLICY_BODY', 'is_active' => true]);

        // Seller A talks to the *same phone number*.
        $convA = $this->conv($this->a);
        ChatMessage::create(['business_id' => $this->a->id, 'conversation_id' => $convA->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'dam koto?', 'status' => 'sent']);

        $built = app(ContextBuilder::class)->build($convA);
        $this->assertStringNotContainsString('B_SECRET', $built['prompt_text']);
        $this->assertStringNotContainsString('B-INV-1', $built['prompt_text']);
    }

    public function test_conversation_pointing_at_a_foreign_customer_or_order_never_leaks_into_context(): void
    {
        $orderB = $this->order($this->b, 'B-INV-2');
        $custB = Customer::where('business_id', $this->b->id)->first();

        // Forged / corrupted references into Seller B's rows.
        $convA = $this->conv($this->a, [
            'customer_phone' => null,
            'customer_id' => $custB->id,
            'product_id' => $this->pb->id,
            'state_data' => ['ai_last_order' => ['order_id' => $orderB->id]],
        ]);

        $built = app(ContextBuilder::class)->build($convA);
        $this->assertStringNotContainsString('B_SECRET', $built['prompt_text']);
        $this->assertStringNotContainsString('B-INV-2', $built['prompt_text']);
    }

    public function test_foreign_product_in_own_context_source_is_never_named_in_the_prompt(): void
    {
        $convA = $this->conv($this->a);
        // Direct DB tamper: Seller A's context source references Seller B's product.
        ContextSource::create([
            'business_id' => $this->a->id,
            'conversation_id' => $convA->id,
            'source_type' => 'post',
            'external_ref' => 'post-123',
            'product_id' => $this->pb->id,
            'captured_at' => now(),
        ]);

        $built = app(ContextBuilder::class)->build($convA);
        $this->assertStringNotContainsString('B_SECRET', $built['prompt_text']);
        $this->assertStringNotContainsString('P3-B-SECRET', $built['prompt_text']);
    }

    // ------------------------------------------------------------------ retrieval layer

    public function test_retrieval_is_scoped_even_when_the_conversation_and_ids_point_at_another_seller(): void
    {
        KnowledgeEntry::create(['business_id' => $this->a->id, 'title' => 'A Shipping', 'body' => 'We ship with Steadfast courier']);
        KnowledgeEntry::create(['business_id' => $this->b->id, 'title' => 'B Shipping', 'body' => 'B_SECRET ships with Steadfast courier secret watch']);
        Policy::create(['business_id' => $this->b->id, 'type' => 'return', 'title' => 'B_SECRET_POLICY', 'content' => 'steadfast B_SECRET return', 'is_active' => true]);

        $idx = app(KnowledgeIndexer::class);
        $idx->reindexBusiness($this->a->id, false);
        $idx->reindexBusiness($this->b->id, false);
        $this->assertGreaterThan(0, KnowledgeChunk::forBusiness($this->b->id)->count(), 'precondition: B has chunks');

        // Conversation of Seller B (product_id = B's product) handed to Seller A's retrieval.
        $convB = $this->conv($this->b, ['product_id' => $this->pb->id]);

        $ret = app(HybridRetriever::class)->retrieve(
            $this->a->id,
            'steadfast courier secret watch B_SECRET',
            $convB,
            ['resolved_product_id' => $this->pb->id, 'product_refs' => [['product_id' => $this->pb->id]]],
            false
        );

        $this->assertStringNotContainsString('B_SECRET', $this->dump($ret));
        $this->assertNotContains($this->pb->id, $ret['discussed_product_ids']);
        foreach ($ret['retrieved_ids'] as $row) {
            $chunk = KnowledgeChunk::find($row['id']);
            $this->assertSame($this->a->id, (int) $chunk->business_id, 'every retrieved chunk must belong to seller A');
        }
    }

    // ------------------------------------------------------------------ tool layer (same ids, other tenant)

    public function test_order_lookup_cannot_reach_other_seller_orders_by_invoice_phone_or_last_order_pointer(): void
    {
        $orderB = $this->order($this->b, 'INV-SHARED-77');
        $convA = $this->conv($this->a, ['state_data' => ['ai_last_order' => ['order_id' => $orderB->id]]]);
        $tool = app(LookupOrderStatusTool::class);

        foreach ([
            ['conversation_id' => $convA->id, 'invoice_no' => 'INV-SHARED-77'],
            ['conversation_id' => $convA->id, 'phone' => self::PHONE],
            ['conversation_id' => $convA->id],
            ['verified_phone' => self::PHONE],
        ] as $args) {
            $res = $tool->execute($this->a->id, $args);
            $this->assertStringNotContainsString('INV-SHARED-77', $this->dump($res), 'args='.$this->dump($args));
            $this->assertStringNotContainsString('B_SECRET', $this->dump($res));
            $this->assertSame([], (array) ($res['orders'] ?? []), 'A has no orders; nothing may be returned');
        }

        // Control: Seller B can still see its own order (the tool is not simply blocking everything).
        $convB = $this->conv($this->b);
        $own = $tool->execute($this->b->id, ['conversation_id' => $convB->id, 'phone' => self::PHONE]);
        $this->assertStringContainsString('INV-SHARED-77', $this->dump($own));
    }

    public function test_write_tools_reject_another_sellers_conversation_order_and_product(): void
    {
        $orderB = $this->order($this->b, 'INV-B-CANCEL');
        $convB = $this->conv($this->b);
        $convA = $this->conv($this->a);
        ChatMessage::create(['business_id' => $this->a->id, 'conversation_id' => $convA->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'order korbo', 'status' => 'sent']);

        $ordersBefore = Order::count();

        // 1. Seller A context + Seller B product id -> no order, no leak.
        $draft = app(CreateOrderDraftTool::class)->execute($this->a->id, [
            'conversation_id' => $convA->id,
            'product_id' => $this->pb->id,
            'quantity' => 1,
            'customer_name' => 'X',
            'customer_phone' => self::PHONE,
            'customer_address' => 'গ্রাম: টেস্ট, থানা: সদর, জেলা: ঢাকা',
            'confirmed' => true,
        ]);
        $this->assertSame($ordersBefore, Order::count(), 'no order may be created for a foreign product');
        $this->assertStringNotContainsString('B_SECRET', $this->dump($draft));
        $this->assertStringNotContainsString('7777', $this->dump($draft));

        // 2. Seller A uses Seller B's conversation id.
        $res = app(CreateOrderDraftTool::class)->execute($this->a->id, [
            'conversation_id' => $convB->id,
            'product_id' => $this->pa->id,
            'quantity' => 1,
            'customer_name' => 'X',
            'customer_phone' => self::PHONE,
            'customer_address' => 'গ্রাম: টেস্ট, থানা: সদর, জেলা: ঢাকা',
            'confirmed' => true,
        ]);
        $this->assertSame($ordersBefore, Order::count(), 'foreign conversation id must not create an order');
        $this->assertNotSame('order_created', $res['status'] ?? null);

        // 3. Cancel / update Seller B's order from Seller A.
        foreach ([['invoice_no' => 'INV-B-CANCEL'], ['order_id' => $orderB->id]] as $ref) {
            $cancel = app(UpdateOrderDetailsTool::class)->execute($this->a->id, ['conversation_id' => $convA->id, 'cancel' => true] + $ref);
            $this->assertNotSame('cancelled', $cancel['status'] ?? null);
        }
        $this->assertSame('Pending', $orderB->fresh()->status, "B's order must be untouched");

        // 4. Escalate Seller B's conversation from Seller A.
        $handoffsBefore = Handoff::count();
        app(EscalateToHumanTool::class)->execute($this->a->id, ['conversation_id' => $convB->id, 'reason' => 'attack']);
        $this->assertSame($handoffsBefore, Handoff::count(), 'no handoff may be opened on a foreign conversation');

        // 5. Stock + negotiation tools on a foreign product.
        $stock = app(CheckStockTool::class)->execute($this->a->id, ['product_id' => $this->pb->id]);
        $this->assertStringNotContainsString('B_SECRET', $this->dump($stock));
        $quote = app(QuoteNegotiationTool::class)->execute($this->a->id, ['product_id' => $this->pb->id, 'conversation_id' => $convA->id, 'customer_offer' => 100]);
        $this->assertStringNotContainsString('B_SECRET', $this->dump($quote));
        $this->assertStringNotContainsString('7777', $this->dump($quote));
    }

    public function test_tool_registry_always_executes_under_the_callers_business_id(): void
    {
        $registry = app(ToolRegistry::class);
        // A hostile model tries to smuggle a business_id through tool args.
        $trace = $registry->execute('GetProductDetailsTool', $this->a->id, ['product_id' => $this->pb->id, 'business_id' => $this->b->id]);
        $this->assertFalse((bool) ($trace['result']['found'] ?? false));
        $this->assertStringNotContainsString('B_SECRET', $this->dump($trace));

        $bad = $registry->execute('GetProductDetailsTool', 0, ['product_id' => $this->pb->id]);
        $this->assertFalse($bad['ok']);
    }

    // ------------------------------------------------------------------ policy / settings / cache layer

    public function test_policies_delivery_settings_and_setting_cache_do_not_cross_sellers(): void
    {
        $settings = app(SettingsService::class);
        $settings->set("ai.{$this->b->id}.training", ['delivery_inside' => 7771, 'delivery_outside' => 7772, 'return_rule' => 'B_SECRET_RETURN_RULE']);
        Policy::create(['business_id' => $this->b->id, 'type' => 'return', 'title' => 'B_SECRET_POLICY', 'content' => 'B_SECRET_BODY', 'is_active' => true]);

        // Warm B's values (populates any cache), then read as A.
        $this->assertNotEmpty($settings->bizGet($this->b->id, "ai.{$this->b->id}.training", 'ai.training', []));

        $this->assertSame([], $settings->bizGet($this->a->id, "ai.{$this->a->id}.training", 'ai.training', []));
        $this->assertNull($settings->bizGet($this->a->id, "ai.{$this->a->id}.behavior", 'ai.behavior', null));

        // Even if a legacy GLOBAL value exists and belongs to B, A must not inherit it.
        $settings->set('ai.training', ['delivery_inside' => 7771, 'return_rule' => 'B_SECRET_LEGACY']);
        $settings->set('channels.business_id', $this->b->id);
        $this->assertSame([], $settings->bizGet($this->a->id, "ai.{$this->a->id}.training", 'ai.training', []));

        $policyA = app(GetShopPolicyTool::class)->execute($this->a->id, ['type' => 'return']);
        $this->assertStringNotContainsString('B_SECRET', $this->dump($policyA));

        $deliveryA = app(GetDeliveryInfoTool::class)->execute($this->a->id, ['area' => 'Dhaka', 'product_id' => $this->pb->id]);
        $this->assertStringNotContainsString('777', $this->dump($deliveryA));
        $this->assertStringNotContainsString('B_SECRET', $this->dump($deliveryA));
    }

    // ------------------------------------------------------------------ background job layer

    public function test_outbound_job_refuses_a_message_whose_conversation_belongs_to_another_seller(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $convB = $this->conv($this->b);
        // Message claims Seller A but is attached to Seller B's conversation (forged payload).
        $msg = ChatMessage::create([
            'business_id' => $this->a->id,
            'conversation_id' => $convB->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'forged cross-seller send',
            'status' => 'queued',
        ]);

        (new \App\Jobs\Ai\SendZernioMessageJob($msg->id))->handle(
            app(\App\Services\Zernio\ZernioClient::class),
            app(\App\Services\Zernio\WindowGuard::class)
        );

        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->assertSame('queued', $msg->fresh()->status, 'forged cross-tenant message must not be sent or mutated');
    }

    public function test_pre_stored_message_ids_from_another_conversation_are_never_adopted(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $convA = $this->conv($this->a);
        $convB = $this->conv($this->b);
        $foreign = ChatMessage::create(['business_id' => $this->b->id, 'conversation_id' => $convB->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'B_SECRET_PRESTORED', 'status' => 'sent']);

        app(\App\Services\RuleBrainService::class)->handleIncoming($convA, 'hello', ['prestored_ids' => [$foreign->id]]);

        // The foreign row must not have been processed/answered as part of Seller A's thread.
        $this->assertSame(0, ChatMessage::where('conversation_id', $convB->id)->where('direction', 'out')->count());
        $this->assertTrue(
            ChatMessage::where('conversation_id', $convA->id)->where('direction', 'in')->where('body', 'hello')->exists(),
            "Seller A's own text must be stored as its own incoming message"
        );
    }

    // ------------------------------------------------------------------ vector / embedding layer

    public function test_semantic_vector_embeddings_never_return_another_sellers_chunks_even_with_identical_vectors(): void
    {
        $embedModel = app(\App\Services\Ai\AiConfigService::class)->embeddingModel() ?: 'gemini-embedding-001';
        $this->app->instance(\App\Services\Ai\Contracts\LLMClient::class, new class($embedModel) implements \App\Services\Ai\Contracts\LLMClient
        {
            public function __construct(private readonly string $embedModel) {}

            public function generateText(\App\Services\Ai\DTO\LLMRequest $request): \App\Services\Ai\DTO\LLMResponse
            {
                return new \App\Services\Ai\DTO\LLMResponse(ok: true, provider: 'fake', model: 'fake', text: 'ok');
            }

            public function generateJson(\App\Services\Ai\DTO\LLMRequest $request): \App\Services\Ai\DTO\LLMResponse
            {
                return new \App\Services\Ai\DTO\LLMResponse(ok: true, provider: 'fake', model: 'fake', json: []);
            }

            public function describeImage(\App\Services\Ai\DTO\LLMRequest $request, string $mimeType, string $base64Data): \App\Services\Ai\DTO\LLMResponse
            {
                return new \App\Services\Ai\DTO\LLMResponse(ok: true, provider: 'fake', model: 'fake', text: '');
            }

            public function transcribeAudio(\App\Services\Ai\DTO\LLMRequest $request, string $mimeType, string $base64Data): \App\Services\Ai\DTO\LLMResponse
            {
                return new \App\Services\Ai\DTO\LLMResponse(ok: true, provider: 'fake', model: 'fake', text: '');
            }

            public function embedText(string $text, ?int $businessId = null): \App\Services\Ai\DTO\EmbeddingResponse
            {
                // Return IDENTICAL unit vector [1.0, 0.0] for every chunk & query (cosine similarity = 1.0 across tenants!).
                return new \App\Services\Ai\DTO\EmbeddingResponse(ok: true, model: $this->embedModel, vector: [1.0, 0.0]);
            }
        });

        KnowledgeEntry::create(['business_id' => $this->a->id, 'title' => 'A FAQ', 'body' => 'Seller A cotton dress delivery info']);
        KnowledgeEntry::create(['business_id' => $this->b->id, 'title' => 'B_SECRET Vector FAQ', 'body' => 'B_SECRET_VECTOR_PAYLOAD secret luxury watch']);

        $indexer = app(KnowledgeIndexer::class);
        $indexer->reindexBusiness($this->a->id, true);
        $indexer->reindexBusiness($this->b->id, true);

        $this->assertTrue(
            KnowledgeChunk::forBusiness($this->b->id)->whereNotNull('embedding_json')->exists(),
            'precondition: Seller B has embedded vector chunks'
        );

        $retA = app(HybridRetriever::class)->retrieve($this->a->id, 'luxury watch secret payload', null, null, true);
        $this->assertTrue($retA['semantic_used']);
        $this->assertStringNotContainsString('B_SECRET', $this->dump($retA));
        foreach ($retA['retrieved_ids'] as $row) {
            $chunk = KnowledgeChunk::find($row['id']);
            $this->assertSame($this->a->id, (int) $chunk->business_id);
        }
    }

    // ------------------------------------------------------------------ merchant profile layer

    public function test_merchant_public_profile_never_leaks_another_sellers_contact_or_policies(): void
    {
        $this->b->forceFill([
            'phone' => '01999888777',
            'email' => 'b_secret@sellerb.example',
            'address' => 'B_SECRET_PLAZA, Gulshan',
        ])->save();

        $settings = app(SettingsService::class);
        $settings->set("business.{$this->b->id}.website", 'https://b-secret.example');
        $settings->set("ai.{$this->b->id}.training", [
            'cod_enabled' => false,
            'advance_amount' => '500 টাকা',
            'return_rule' => 'B_SECRET_RETURN_ONLY',
            'exchange_rule' => 'B_SECRET_EXCHANGE_ONLY',
            'cancellation_window_minutes' => 90,
            'opening_hours' => 'B_SECRET_HOURS',
        ]);
        // Also populate legacy globals owned by Seller B.
        $settings->set('channels.business_id', $this->b->id);
        $settings->set('business.mobile', '01999888777');
        $settings->set('business.address', 'B_SECRET_LEGACY_ADDRESS');
        $settings->set('ai.working_hours', 'B_SECRET_LEGACY_HOURS');

        $profileSvc = app(\App\Services\Ai\MerchantPublicProfileService::class);
        $profileA = $profileSvc->forBusiness($this->a->id);
        $sectionA = $profileSvc->formatPromptSection($this->a->id);

        $this->assertSame($this->a->id, $profileA['business_id']);
        $this->assertTrue($profileA['cod_enabled']);
        $this->assertFalse($profileA['advance_required']);
        $this->assertSame(30, $profileA['cancellation_window_minutes']);
        $this->assertStringNotContainsString('B_SECRET', $this->dump($profileA));
        $this->assertStringNotContainsString('01999888777', $this->dump($profileA));
        $this->assertStringNotContainsString('b_secret@sellerb.example', $sectionA);
        $this->assertStringNotContainsString('B_SECRET', $sectionA);
    }

    // ------------------------------------------------------------------ summary updater layer

    public function test_summary_updater_ignores_messages_from_other_sellers_even_with_forged_conversation_id(): void
    {
        $convA = $this->conv($this->a);
        ChatMessage::create(['business_id' => $this->a->id, 'conversation_id' => $convA->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'Panjabi dam koto?', 'status' => 'sent']);
        // Forged cross-tenant message row pointing at Seller A's conversation_id.
        ChatMessage::create(['business_id' => $this->b->id, 'conversation_id' => $convA->id, 'direction' => 'in', 'sender' => 'customer', 'body' => 'B_SECRET_INJECTED_SUMMARY_LINE', 'status' => 'sent']);

        $capturedPrompt = '';
        $this->app->instance(\App\Services\Ai\Contracts\LLMClient::class, new class($capturedPrompt) implements \App\Services\Ai\Contracts\LLMClient
        {
            public function __construct(private string &$capturedPrompt) {}

            public function generateText(\App\Services\Ai\DTO\LLMRequest $request): \App\Services\Ai\DTO\LLMResponse
            {
                return new \App\Services\Ai\DTO\LLMResponse(ok: true, provider: 'fake', model: 'fake', text: 'ok');
            }

            public function generateJson(\App\Services\Ai\DTO\LLMRequest $request): \App\Services\Ai\DTO\LLMResponse
            {
                $this->capturedPrompt .= ($request->systemPrompt ?? '')."\n".$request->prompt;

                return new \App\Services\Ai\DTO\LLMResponse(ok: true, provider: 'fake', model: 'fake', json: ['last_topic' => 'panjabi']);
            }

            public function describeImage(\App\Services\Ai\DTO\LLMRequest $request, string $mimeType, string $base64Data): \App\Services\Ai\DTO\LLMResponse
            {
                return new \App\Services\Ai\DTO\LLMResponse(ok: true, provider: 'fake', model: 'fake', text: '');
            }

            public function transcribeAudio(\App\Services\Ai\DTO\LLMRequest $request, string $mimeType, string $base64Data): \App\Services\Ai\DTO\LLMResponse
            {
                return new \App\Services\Ai\DTO\LLMResponse(ok: true, provider: 'fake', model: 'fake', text: '');
            }

            public function embedText(string $text, ?int $businessId = null): \App\Services\Ai\DTO\EmbeddingResponse
            {
                return new \App\Services\Ai\DTO\EmbeddingResponse(ok: false, model: 'fake', vector: []);
            }
        });

        app(\App\Services\Ai\Pipeline\SummaryUpdater::class)->updateForConversation($convA, true);
        $this->assertStringContainsString('Panjabi dam koto?', $capturedPrompt);
        $this->assertStringNotContainsString('B_SECRET_INJECTED_SUMMARY_LINE', $capturedPrompt);
    }

    // ------------------------------------------------------------------ transport & credential layer

    public function test_meta_graph_service_never_hands_legacy_global_channel_token_to_another_seller(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $settings = app(SettingsService::class);
        $settings->set('channels.business_id', $this->b->id);
        $settings->set('channels.facebook', [
            'account_id' => 'B_SECRET_PAGE_ID',
            'token_enc' => \App\Services\MetaGraphService::encrypt('B_SECRET_META_TOKEN'),
        ]);

        $convA = $this->conv($this->a, ['channel' => 'facebook', 'external_id' => 'psid_a_1']);
        $convB = $this->conv($this->b, ['channel' => 'facebook', 'external_id' => 'psid_b_1']);

        $graph = app(\App\Services\MetaGraphService::class);
        // Seller A (no connection of its own) MUST NOT receive Seller B's legacy global token.
        $cfgA = $graph->configForConversation($convA);
        $this->assertEmpty($cfgA['token'] ?? null);
        $this->assertStringNotContainsString('B_SECRET', $this->dump($cfgA));

        // Control: Seller B (the legacy owner) still resolves its own legacy token.
        $cfgB = $graph->configForConversation($convB);
        $this->assertSame('B_SECRET_META_TOKEN', $cfgB['token'] ?? null);

        // Dispatching Seller A's message must NOT call Meta Graph API using Seller B's token.
        $msgA = ChatMessage::create([
            'business_id' => $this->a->id,
            'conversation_id' => $convA->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Hello from A',
            'status' => 'sent',
        ]);
        [$okA] = $graph->dispatch($msgA);
        $this->assertFalse($okA);
        \Illuminate\Support\Facades\Http::assertNothingSent();

        // Also when channels.business_id is unset in a multi-seller DB, NO seller may silently inherit the global token.
        $settings->forget('channels.business_id');
        $this->assertEmpty($graph->configForConversation($convA)['token'] ?? null);
        $this->assertEmpty($graph->configForConversation($convB)['token'] ?? null);
    }

    public function test_transports_block_cross_tenant_message_conversation_and_connection_mismatches(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $convA = $this->conv($this->a, ['channel' => 'facebook', 'external_id' => 'psid_a_2']);
        $convB = $this->conv($this->b, ['channel' => 'facebook', 'external_id' => 'psid_b_2']);
        $connB = \App\Models\ChannelConnection::create([
            'business_id' => $this->b->id,
            'channel' => \App\Services\ZernioService::CHANNEL,
            'external_id' => 'z_acc_b',
            'status' => 'connected',
        ]);

        // Forged message claiming Seller A on Seller B's conversation.
        $forged = ChatMessage::create([
            'business_id' => $this->a->id,
            'conversation_id' => $convB->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Cross-tenant attempt',
            'status' => 'sent',
        ]);

        [$metaOk, $metaErr] = app(\App\Services\MetaGraphService::class)->dispatch($forged);
        $this->assertFalse($metaOk);
        $this->assertSame('tenant_mismatch', $metaErr);

        [$qrOk, $qrErr] = app(\App\Services\MetaGraphService::class)->dispatchQuickReplies($forged, [['title' => 'Yes', 'payload' => 'YES']]);
        $this->assertFalse($qrOk);
        $this->assertSame('tenant_mismatch', $qrErr);

        [$zOk, $zErr] = app(\App\Services\ZernioService::class)->dispatch($forged, $connB);
        $this->assertFalse($zOk);
        $this->assertSame('tenant_mismatch', $zErr);

        // Legitimate Seller A message paired with Seller B's Zernio connection must also be refused.
        $msgA = ChatMessage::create([
            'business_id' => $this->a->id,
            'conversation_id' => $convA->id,
            'direction' => 'out',
            'sender' => 'ai',
            'body' => 'Seller A msg',
            'status' => 'sent',
        ]);
        [$zOk2, $zErr2] = app(\App\Services\ZernioService::class)->dispatch($msgA, $connB);
        $this->assertFalse($zOk2);
        $this->assertSame('tenant_mismatch', $zErr2);

        // WhatsAppSender refuses cross-tenant message/conversation mismatch.
        [$waOk, $waErr] = app(\App\Services\WhatsApp\WhatsAppSender::class)->sendForConversation($convB, $forged);
        $this->assertFalse($waOk);
        $this->assertSame('tenant_mismatch', $waErr);

        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    // ------------------------------------------------------------------ background job payload layer

    public function test_background_jobs_ignore_cross_tenant_voice_media_and_reindex_payloads(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $convB = $this->conv($this->b);

        // 1. Forged voice message (business_id=A, conversation_id=B) -> ProcessVoiceMessageJob & CacheVoiceMediaJob do nothing.
        $forgedVoice = ChatMessage::create([
            'business_id' => $this->a->id,
            'conversation_id' => $convB->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => '[voice]',
            'attachment_type' => 'audio',
            'status' => 'sent',
        ]);
        (new \App\Jobs\ProcessVoiceMessageJob($forgedVoice->id))->handle(
            app(\App\Services\Messaging\VoiceMediaService::class),
            app(\App\Services\Ai\Pipeline\MessageNormalizer::class),
            app(\App\Services\Ai\Pipeline\AiPipelineOrchestrator::class)
        );
        (new \App\Jobs\CacheVoiceMediaJob($forgedVoice->id))->handle(app(\App\Services\Messaging\VoiceMediaService::class));

        // 2. Forged image message (business_id=A, conversation_id=B) -> ProcessMediaMessageJob does nothing.
        $forgedImg = ChatMessage::create([
            'business_id' => $this->a->id,
            'conversation_id' => $convB->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => '[image]',
            'attachment_type' => 'image',
            'status' => 'sent',
        ]);
        (new \App\Jobs\ProcessMediaMessageJob($forgedImg->id))->handle(
            app(\App\Services\RuleBrainService::class),
            app(\App\Services\MetaGraphService::class),
            app(\App\Services\ImageMatchService::class)
        );
        $this->assertSame(0, ChatMessage::where('conversation_id', $convB->id)->where('direction', 'out')->count());
        \Illuminate\Support\Facades\Http::assertNothingSent();

        // 3. ReindexSellerKnowledgeJob scoped to Seller A with Seller B's product ID MUST neither index it into A nor delete B's chunks.
        app(KnowledgeIndexer::class)->indexProduct($this->pb, false);
        $bChunksBefore = KnowledgeChunk::forBusiness($this->b->id)
            ->where('source_type', 'product')
            ->where('source_id', $this->pb->id)
            ->count();
        $this->assertGreaterThan(0, $bChunksBefore);

        (new \App\Jobs\Ai\ReindexSellerKnowledgeJob($this->a->id, 'product', $this->pb->id, false))
            ->handle(app(KnowledgeIndexer::class));

        $this->assertSame(
            0,
            KnowledgeChunk::forBusiness($this->a->id)->where('source_type', 'product')->where('source_id', $this->pb->id)->count(),
            'Seller B product must never be indexed under Seller A'
        );
        $this->assertSame(
            $bChunksBefore,
            KnowledgeChunk::forBusiness($this->b->id)->where('source_type', 'product')->where('source_id', $this->pb->id)->count(),
            'Seller A reindex job must never delete Seller B chunks'
        );
    }
}
