<?php

namespace Tests\Feature;

use App\Models\BusinessWallet;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** storefront-ui design: save -> publish -> public page with SEO head + live catalogue. */
class StorefrontSfxTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('businesses')->insert([
            'id' => 1, 'name' => 'Sfx Shop', 'public_id' => 'biz_sfx',
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        BusinessWallet::create(['business_id' => 1, 'balance' => 100, 'first_purchase_at' => now()]);
        $this->seller = User::factory()->create(['business_id' => 1, 'is_owner' => true]);
    }

    private function design(): array
    {
        $texts = fn ($t) => ['promoTitle' => '', 'title' => $t, 'subtitle' => 'Fresh styles every week', 'buttonText' => 'Shop'];
        $sec = fn ($id) => ['id' => $id, 'visible' => true, 'showHeader' => true, 'showButton' => true, 'template' => 'classic',
            'texts' => ['en' => $texts('Hello '.$id), 'bn' => $texts('হ্যালো')], 'image' => 'data:image/png;base64,AAAA'];

        return [
            'version' => 1, 'businessType' => 'fashion', 'storeLanguage' => 'en',
            'theme' => ['primaryColor' => '#123456', 'secondaryColor' => '#111827', 'fontFamily' => 'Outfit'],
            'header' => ['logoText' => ['en' => 'Sfx Shop', 'bn' => 'Sfx Shop'], 'location' => ['en' => '', 'bn' => ''],
                'showSearch' => true, 'showWishlist' => true, 'showCart' => true],
            'footer' => ['tagline' => ['en' => '', 'bn' => ''], 'email' => '', 'phone' => '01712345678',
                'address' => ['en' => '', 'bn' => ''], 'copyright' => ['en' => '', 'bn' => ''], 'showNewsletter' => false],
            'sectionOrder' => ['intro', 'footer'],
            'sections' => ['intro' => $sec('intro'), 'footer' => $sec('footer')],
            'banners' => [], 'testimonials' => [], 'whyChooseItems' => [], 'pages' => [], 'stats' => [],
            'elementStyles' => ['intro.button' => ['backgroundColor' => '#111827', 'borderRadius' => 'full']],
            'products' => [['id' => 'x', 'name' => ['en' => 'FAKE DEMO PRODUCT', 'bn' => 'x']]],
            'domain' => ['visible' => true, 'subdomain' => 'evil', 'baseDomain' => 'evil.com', 'customDomain' => 'evil.com', 'customDomainVerified' => true],
        ];
    }

    public function test_sfx_publish_renders_seo_head_and_live_products_only(): void
    {
        Product::create(['business_id' => 1, 'name' => 'Real Kurti', 'sku' => 'R1', 'price' => 990, 'stock_qty' => 5, 'is_active' => true]);

        $this->actingAs($this->seller)->post('/storefront/wizard/publish', [
            'template' => 'noksha', 'name' => 'Sfx Shop', 'color' => '#123456', 'slug' => 'sfx-shop', 'sfx' => $this->design(),
        ])->assertRedirect('/storefront/published');

        $html = $this->get('https://sfx-shop.scalenowbd.com/')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Sfx Shop', $html);
        $this->assertStringContainsString('property="og:title"', $html);
        $this->assertStringContainsString('rel="canonical" href="https://sfx-shop.scalenowbd.com/"', $html);
        $this->assertStringContainsString('application/ld+json', $html);
        $this->assertStringContainsString('"price":"990.00"', $html);
        $this->assertStringContainsString('window.__SFX__', $html);
        $this->assertStringContainsString('"intro.button"', $html);
        $this->assertStringContainsString('<link rel="stylesheet" href="/storefront-ui/assets/', $html);
        $this->assertStringContainsString('<script type="module" src="/storefront-ui/assets/live-', $html);
        $this->assertStringContainsString('Real Kurti', $html);
        // Demo products and fake domain/base64 never reach the public page.
        $this->assertStringNotContainsString('FAKE DEMO PRODUCT', $html);
        $this->assertStringNotContainsString('data:image/png', $html);
        $this->assertStringNotContainsString('evil.com', $html);
    }

    public function test_product_page_has_share_meta_with_price(): void
    {
        $p = Product::create(['business_id' => 1, 'name' => 'Share Me', 'sku' => 'S1', 'price' => 450, 'stock_qty' => 5, 'is_active' => true, 'image' => 'products/a.jpg']);
        $this->actingAs($this->seller)->post('/storefront/wizard/publish', [
            'template' => 'noksha', 'name' => 'Sfx Shop', 'color' => '#123456', 'slug' => 'sfx-shop', 'sfx' => $this->design(),
        ]);

        $html = $this->get('https://sfx-shop.scalenowbd.com/p/'.$p->id)->assertOk()->getContent();
        $this->assertStringContainsString('property="og:image" content="https://sfx-shop.scalenowbd.com/storage/products/a.jpg"', $html);
        $this->assertStringContainsString('property="product:price:amount" content="450.00"', $html);
        $this->assertStringContainsString('"@type":"Product"', $html);
    }

    public function test_invalid_sfx_is_rejected(): void
    {
        $this->actingAs($this->seller)->post('/storefront/wizard/publish', [
            'template' => 'noksha', 'name' => 'Sfx Shop', 'color' => '#123456', 'slug' => 'sfx-bad', 'sfx' => ['junk' => 1],
        ])->assertSessionHas('error');
        $this->assertDatabaseMissing('storefronts', ['subdomain' => 'sfx-bad']);
    }

    public function test_multi_item_cart_checkout_and_public_order_tracking(): void
    {
        $p1 = Product::create(['business_id' => 1, 'name' => 'Kurti A', 'sku' => 'KA1', 'price' => 500, 'stock_qty' => 5, 'manage_stock' => true, 'is_active' => true]);
        $p2 = Product::create(['business_id' => 1, 'name' => 'Scarf B', 'sku' => 'SB1', 'price' => 300, 'stock_qty' => 2, 'manage_stock' => true, 'is_active' => true]);

        $this->actingAs($this->seller)->post('/storefront/wizard/publish', [
            'template' => 'noksha', 'name' => 'Sfx Shop', 'color' => '#123456', 'slug' => 'sfx-shop', 'sfx' => $this->design(),
        ]);

        // Over-stock split across two duplicate lines must be blocked.
        $this->post('https://sfx-shop.scalenowbd.com/order', [
            'customer_name' => 'Rahim',
            'customer_phone' => '01712345678',
            'customer_address' => 'House 10, Dhanmondi, Dhaka',
            'district' => 'Dhaka',
            'delivery_note' => 'Call after 5 PM please',
            'items' => [
                ['product_id' => $p2->id, 'qty' => 2],
                ['product_id' => $p2->id, 'qty' => 1],
            ],
        ])->assertRedirect();
        $this->assertDatabaseCount('orders', 0);

        // Valid multi-item COD checkout creates one order with both line items at DB prices.
        $res = $this->post('https://sfx-shop.scalenowbd.com/order', [
            'customer_name' => 'Rahim',
            'customer_phone' => '01712345678',
            'customer_address' => 'House 10, Dhanmondi, Dhaka',
            'district' => 'Dhaka',
            'delivery_note' => 'Call after 5 PM please',
            'items' => [
                ['product_id' => $p1->id, 'qty' => 2],
                ['product_id' => $p2->id, 'qty' => 1],
            ],
        ]);
        $res->assertRedirect();
        $this->assertStringContainsString('/order-success/', (string) $res->headers->get('Location'));

        $order = \App\Models\Order::with('items')->first();
        $this->assertNotNull($order);
        $this->assertMatchesRegularExpression('/^ORD-\d{4}-\d{4}$/', (string) $order->invoice_no);
        $this->assertCount(2, $order->items);
        $this->assertSame(1300.0, (float) $order->subtotal);
        $this->assertSame('Call after 5 PM please', $order->delivery_note);

        // Public order confirmation + downloadable customer invoice (token-protected).
        $successLoc = (string) $res->headers->get('Location');
        $successUrl = str_starts_with($successLoc, 'http') ? $successLoc : 'https://sfx-shop.scalenowbd.com'.$successLoc;
        $this->get($successUrl)
            ->assertOk()
            ->assertSee($order->invoice_no)
            ->assertSee('/order-invoice/'.$order->invoice_no);

        $this->get('https://sfx-shop.scalenowbd.com/order-invoice/'.$order->invoice_no.'?t='.$order->success_token)
            ->assertOk()
            ->assertSee($order->invoice_no)
            ->assertSee('Kurti A')
            ->assertSee('Call after 5 PM please');

        $this->get('https://sfx-shop.scalenowbd.com/order-invoice/'.$order->invoice_no.'?t=wrong')
            ->assertNotFound();

        // Public order tracking: matching invoice (case-insensitive) + Bangla/English phone succeeds and includes invoice_url.
        $this->postJson('https://sfx-shop.scalenowbd.com/track', [
            'invoice_no' => strtolower((string) $order->invoice_no),
            'phone' => '০১৭১২৩৪৫৬৭৮',
        ])->assertOk()->assertJson([
            'found' => true,
            'invoice_no' => $order->invoice_no,
            'status' => 'Pending',
        ])->assertJsonPath('invoice_url', '/order-invoice/'.urlencode((string) $order->invoice_no).'?t='.urlencode((string) $order->success_token));

        // Wrong phone must NOT reveal order info.
        $this->postJson('https://sfx-shop.scalenowbd.com/track', [
            'invoice_no' => $order->invoice_no,
            'phone' => '01799999999',
        ])->assertNotFound();
    }

    public function test_builder_frame_and_ai_guardrail_work_for_authenticated_seller(): void
    {
        $this->actingAs($this->seller)
            ->get('/storefront/builder-frame?embedded=1')
            ->assertOk()
            ->assertSee('Scalenow Store Builder', false);

        // AI guardrail blocks price/stock edits without calling LLM.
        $this->actingAs($this->seller)
            ->postJson('/storefront/ai/sfx', ['message' => 'পণ্যের দাম কমিয়ে ৫০০ টাকা করো'])
            ->assertOk()
            ->assertJson(['toolCalls' => []]);

        // AI design edit returns usable tool calls (via Gemini or deterministic fallback).
        $aiRes = $this->actingAs($this->seller)
            ->postJson('/storefront/ai/sfx', [
                'message' => 'বাটনটার ব্যাকগ্রাউন্ড যেন কালো হয়',
                'target' => ['sectionId' => 'intro', 'elementKind' => 'button'],
            ])
            ->assertOk()
            ->json();
        $this->assertNotEmpty($aiRes['toolCalls'] ?? []);
        $this->assertSame('styleElement', $aiRes['toolCalls'][0]['name'] ?? null);
        $this->assertContains(strtoupper((string) ($aiRes['toolCalls'][0]['args']['backgroundColor'] ?? '')), ['#000000', '#111827']);
    }

    public function test_ai_sfx_deterministic_fallback_when_llm_fails(): void
    {
        $this->app->instance(\App\Services\Ai\Contracts\LLMClient::class, new class implements \App\Services\Ai\Contracts\LLMClient
        {
            public function generateText(\App\Services\Ai\DTO\LLMRequest $r): \App\Services\Ai\DTO\LLMResponse
            {
                return \App\Services\Ai\DTO\LLMResponse::failure('gemini', 'test', 'timeout');
            }

            public function generateJson(\App\Services\Ai\DTO\LLMRequest $r): \App\Services\Ai\DTO\LLMResponse
            {
                return \App\Services\Ai\DTO\LLMResponse::failure('gemini', 'test', 'timeout');
            }

            public function describeImage(\App\Services\Ai\DTO\LLMRequest $r, string $m, string $b): \App\Services\Ai\DTO\LLMResponse
            {
                return \App\Services\Ai\DTO\LLMResponse::failure('gemini', 'test', 'timeout');
            }

            public function transcribeAudio(\App\Services\Ai\DTO\LLMRequest $r, string $m, string $b): \App\Services\Ai\DTO\LLMResponse
            {
                return \App\Services\Ai\DTO\LLMResponse::failure('gemini', 'test', 'timeout');
            }

            public function embedText(string $t, ?int $biz = null): \App\Services\Ai\DTO\EmbeddingResponse
            {
                return \App\Services\Ai\DTO\EmbeddingResponse::failure('test', 'timeout');
            }
        });

        $fbRes = $this->actingAs($this->seller)
            ->postJson('/storefront/ai/sfx', [
                'message' => 'বাটনটার ব্যাকগ্রাউন্ড যেন কালো হয়',
                'target' => ['sectionId' => 'intro', 'elementKind' => 'button'],
            ])
            ->assertOk()
            ->json();
        $this->assertNotEmpty($fbRes['toolCalls'] ?? []);
        $this->assertSame('styleElement', $fbRes['toolCalls'][0]['name'] ?? null);
        $this->assertSame('#111827', $fbRes['toolCalls'][0]['args']['backgroundColor'] ?? null);
    }
}
