<?php

namespace Tests\Feature;

use App\Jobs\Integrations\EnsureWooShippingZoneJob;
use App\Jobs\Integrations\ImportWooHistoryJob;
use App\Jobs\Integrations\ImportWooProductsJob;
use App\Jobs\Integrations\PushWooStockJob;
use App\Jobs\Integrations\WooReconciliationJob;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\IntegrationConnection;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Storefront;
use App\Models\StorefrontPage;
use App\Models\User;
use App\Services\Ai\Contracts\LLMClient;
use App\Services\Ai\DTO\EmbeddingResponse;
use App\Services\Ai\DTO\LLMRequest;
use App\Services\Ai\DTO\LLMResponse;
use App\Services\StorefrontService;
use App\Services\StorefrontTheme;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Module 9 (Storefront, WooCommerce & Gemini AI Integration) comprehensive verification:
 * - Storefront Products catalog (/storefront/products): auto-pulls Inventory, All vs Selected mode,
 *   per-product visibility, featured toggle, bulk visibility, category update, public filtering, cross-tenant isolation
 * - Unified Pages & Store Editor (/storefront/pages): custom URL slugs, page types, reserved slug block,
 *   rename & slug update (PATCH /storefront/pages/{page}/meta), independent page design blocks
 * - Real Gemini AI Integration:
 *   1) POST /storefront/ai/command (price/stock guardrail, JSON mutation sanitization, StorefrontTheme CSS tokens)
 *   2) POST /assistant/ask ("Ask Scalenow Bd" tenant-scoped assistant + allowed-path link filtering)
 * - Audit & Security Fixes:
 *   - Q4-002: throttle middleware on WooCommerce webhooks, /order, and Storefront webhook/integration routes
 *   - Q4-008: UTF-8 Bangla preservation & script stripping in sanitizeHtml()
 *   - Q2-006: WooCommerce job $backoff/$timeout/failed() (ImportWooHistoryJob resets 'running' -> 'failed')
 *   - Q2-007: storefront:lapse-sweep withoutOverlapping()
 *   - Q5-003: Mobile 390px single-column media query guard in scalenow-bd-storefront-v2.html
 */
class Module9StorefrontTest extends TestCase
{
    use RefreshDatabase;

    private function seedStorefrontShop(string $name, string $email, string $subdomain): array
    {
        $biz = Business::create([
            'name' => $name,
            'public_id' => 'SF9'.str()->upper(str()->random(7)),
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id,
            'balance' => 500,
            'first_purchase_at' => now(),
        ]);
        $sf = Storefront::create([
            'business_id' => $biz->id,
            'subdomain' => $subdomain,
            'status' => 'published',
            'branding' => [
                'display_name' => $name,
                'theme_color' => '#411550',
            ],
            'settings' => [
                'product_catalog_mode' => 'all',
            ],
        ]);
        $seller = User::factory()->create([
            'business_id' => $biz->id,
            'role' => 'admin',
            'email' => $email,
            'is_platform_admin' => false,
        ]);

        return [$biz, $sf, $seller];
    }

    public function test_storefront_products_catalog_crud_and_cross_tenant_isolation(): void
    {
        [$bizA, $sfA, $sellerA] = $this->seedStorefrontShop('Deshi Loom BD', 'loom-m9@test.local', 'deshi-loom-m9');
        [$bizB, , $sellerB] = $this->seedStorefrontShop('Other Shop BD', 'other-m9@test.local', 'other-shop-m9');

        $catPanjabi = ProductCategory::create(['business_id' => $bizA->id, 'name' => 'Panjabi']);
        $catAcc = ProductCategory::create(['business_id' => $bizA->id, 'name' => 'Accessories']);

        $prod1 = Product::create([
            'business_id' => $bizA->id,
            'name' => 'Cotton Panjabi - Royal Blue',
            'sku' => 'PNJ-001',
            'category_id' => $catPanjabi->id,
            'price' => 1250,
            'stock_qty' => 18,
            'is_active' => true,
            'show_on_storefront' => true,
            'featured' => false,
        ]);
        $prod2 = Product::create([
            'business_id' => $bizA->id,
            'name' => 'Leather Wallet - Classic Brown',
            'sku' => 'WLT-002',
            'category_id' => $catAcc->id,
            'price' => 650,
            'stock_qty' => 25,
            'is_active' => true,
            'show_on_storefront' => true,
            'featured' => false,
        ]);
        $prodB = Product::create([
            'business_id' => $bizB->id,
            'name' => 'Secret Competitor Product',
            'sku' => 'SEC-999',
            'price' => 999,
            'stock_qty' => 10,
            'is_active' => true,
            'show_on_storefront' => true,
        ]);

        $this->actingAs($sellerA);

        // 1. Page loads with seller A's inventory automatically synced
        $this->get('/storefront/products')->assertStatus(200);

        $svc = app(StorefrontService::class);
        $this->assertCount(2, $svc->catalogProductQuery($sfA)->get());

        // 2. Switch catalog mode to 'selected' & hide prod2
        $this->post('/storefront/products/mode', ['mode' => 'selected'])
            ->assertRedirect();
        $sfA->refresh();
        $this->assertSame('selected', $sfA->settings['product_catalog_mode']);

        $this->post('/storefront/products/toggle', ['product_id' => $prod2->id, 'show' => false])
            ->assertRedirect();
        $prod2->refresh();
        $this->assertFalse((bool) $prod2->show_on_storefront);

        // Only prod1 is returned by public catalog query now!
        $visibleIds = $svc->catalogProductQuery($sfA)->pluck('id')->all();
        $this->assertSame([$prod1->id], $visibleIds);

        // 3. Toggle featured & edit category inline (auto-creates ProductCategory)
        $this->post('/storefront/products/featured', ['product_id' => $prod1->id, 'featured' => true])
            ->assertRedirect();
        $this->post('/storefront/products/category', ['product_id' => $prod1->id, 'category' => 'Eid Collection'])
            ->assertRedirect();
        $prod1->refresh();
        $this->assertTrue((bool) $prod1->featured);
        $eidCat = ProductCategory::where('business_id', $bizA->id)->where('name', 'Eid Collection')->first();
        $this->assertNotNull($eidCat);
        $this->assertSame($eidCat->id, (int) $prod1->category_id);

        // 4. Bulk restore visibility
        $this->post('/storefront/products/bulk', [
            'product_ids' => [$prod1->id, $prod2->id],
            'show' => true,
        ])->assertRedirect();
        $this->assertCount(2, $svc->catalogProductQuery($sfA)->get());

        // 5. Cross-tenant isolation: seller A cannot mutate seller B's product
        $this->post('/storefront/products/toggle', ['product_id' => $prodB->id, 'show' => false])
            ->assertStatus(404);
        $this->actingAs($sellerB);
        $this->post('/storefront/products/category', ['product_id' => $prod1->id, 'category' => 'Hacked'])
            ->assertStatus(404);
        $this->assertSame($eidCat->id, (int) $prod1->fresh()->category_id);
    }

    public function test_unified_pages_and_custom_url_slug_crud(): void
    {
        [$biz, $sf, $seller] = $this->seedStorefrontShop('Loom Studio', 'pages-m9@test.local', 'loom-studio-m9');
        $this->actingAs($seller);

        $this->get('/storefront/pages')->assertStatus(200);

        // Create a landing page with custom slug
        $res = $this->post('/storefront/pages', [
            'name' => 'Eid Mega Offer',
            'slug' => 'eid-mega-2026',
            'page_type' => 'landing',
            'template' => 'focus',
        ]);
        $res->assertRedirect();

        $page = StorefrontPage::where('storefront_id', $sf->id)
            ->where('slug', 'eid-mega-2026')
            ->first();
        $this->assertNotNull($page);
        $this->assertSame('Eid Mega Offer', $page->name);
        $this->assertSame('landing', $page->draft_blocks['design']['pageType'] ?? null);
        $this->assertSame('Eid Mega Offer', $page->draft_blocks['design']['copy']['heroTitle'] ?? null);

        // Rename & update custom URL slug cleanly
        $this->patch("/storefront/pages/{$page->id}/meta", [
            'name' => 'Eid Flash Sale',
            'slug' => 'eid-flash-sale',
        ])->assertRedirect();
        $page->refresh();
        $this->assertSame('Eid Flash Sale', $page->name);
        $this->assertSame('eid-flash-sale', $page->slug);

        // Reserved system slugs must never overwrite /checkout or /api
        $this->patch("/storefront/pages/{$page->id}/meta", [
            'name' => 'Checkout Page',
            'slug' => 'checkout',
        ])->assertSessionHas('error');
        $this->assertSame('eid-flash-sale', $page->fresh()->slug);

        // Menu state includes unified products & pages doors
        $menu = app(StorefrontService::class)->menuState($biz->id);
        $this->assertContains('products', $menu['menu']);
        $this->assertContains('pages', $menu['menu']);
        $this->assertNotContains('edit', $menu['menu']);

        // Publishing a storefront whose root page was paused MUST resume root page to 'live'
        $root = $sf->rootPage() ?? StorefrontPage::create([
            'storefront_id' => $sf->id,
            'business_id' => $biz->id,
            'name' => 'Home Store',
            'slug' => null,
            'template' => 'noksha',
            'status' => 'paused',
            'draft_blocks' => $page->draft_blocks,
            'published_blocks' => $page->draft_blocks,
        ]);
        $root->update([
            'status' => 'paused',
            'draft_blocks' => $page->draft_blocks,
            'published_blocks' => $page->draft_blocks,
        ]);
        $sf->update(['status' => 'draft']);
        $this->post('/storefront/publish')->assertRedirect();
        $this->assertSame('published', $sf->fresh()->status);
        $this->assertSame('live', $root->fresh()->status);

        // Publishing a paused page directly via editor also makes it 'live' immediately
        $root->update(['status' => 'paused']);
        $this->post("/storefront/pages/{$root->id}/publish")->assertRedirect();
        $this->assertSame('live', $root->fresh()->status);
    }

    public function test_storefront_gemini_ai_command_and_ask_assistant_with_guardrails(): void
    {
        [, $sf, $seller] = $this->seedStorefrontShop('AI Boutique', 'ai-m9@test.local', 'ai-boutique-m9');
        $this->actingAs($seller);

        // Bind a fake Gemini LLMClient so we verify real JSON parsing, sanitization & CSS emission
        $this->app->bind(LLMClient::class, function () {
            return new class implements LLMClient
            {
                public function generateText(LLMRequest $request): LLMResponse
                {
                    return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash', text: 'ok');
                }

                public function describeImage(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
                {
                    return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash', text: 'ok');
                }

                public function transcribeAudio(LLMRequest $request, string $mimeType, string $base64Data): LLMResponse
                {
                    return new LLMResponse(ok: true, provider: 'gemini', model: 'gemini-2.5-flash', text: 'ok');
                }

                public function embedText(string $text, ?int $businessId = null): EmbeddingResponse
                {
                    return new EmbeddingResponse(ok: true, provider: 'gemini', model: 'text-embedding-004', vector: []);
                }

                public function generateJson(LLMRequest $req): LLMResponse
                {
                    if (str_contains($req->systemPrompt, 'Storefront Design AI')) {
                        return new LLMResponse(
                            ok: true,
                            text: '{}',
                            json: [
                                'summary' => 'হেডার গাঢ় বেগুনি এবং বাটন গোল করা হয়েছে।',
                                'mutations' => [
                                    'theme' => 'focus',
                                    'styleTokens' => [
                                        'header_bg' => '#411550',
                                        'header_text' => '#ffffff',
                                        'button_radius' => '999px',
                                        'headline_scale' => '1.12',
                                        'text_align' => 'center',
                                        'evil_css' => 'expression(alert(1))',
                                    ],
                                    'copy' => [
                                        'heroTitle' => '<b>ঈদ স্পেশাল</b> কালেকশন',
                                    ],
                                ],
                            ],
                            provider: 'gemini',
                            model: 'gemini-2.5-flash',
                        );
                    }

                    return new LLMResponse(
                        ok: true,
                        text: '{}',
                        json: [
                            'answer' => 'স্টোরফ্রন্ট প্রোডাক্ট সাজাতে Storefront -> Products পেজে যান।',
                            'links' => [
                                ['label' => 'Storefront Products', 'href' => '/storefront/products'],
                                ['label' => 'Blocked External', 'href' => 'https://evil.example.com'],
                            ],
                        ],
                        provider: 'gemini',
                        model: 'gemini-2.5-flash',
                    );
                }
            };
        });

        // 1. Price/stock guardrail MUST block before touching LLM
        $this->postJson('/storefront/ai/command', [
            'prompt' => 'সব প্রোডাক্টের দাম ৫০০ টাকা করে দাও',
        ])->assertOk()
            ->assertJson(['ok' => false, 'blocked' => true]);

        // 2. Valid design instruction returns sanitized mutations from Gemini
        $aiRes = $this->postJson('/storefront/ai/command', [
            'prompt' => 'হেডার গাঢ় বেগুনি আর বাটন গোল করো',
            'target_spot' => 'header',
            'step' => 'step_4',
        ])->assertOk()
            ->assertJson([
                'ok' => true,
                'source' => 'gemini',
            ]);

        $mutations = $aiRes->json('mutations');
        $this->assertSame('focus', $mutations['theme']);
        $this->assertSame('#411550', $mutations['styleTokens']['header_bg']);
        $this->assertSame('999px', $mutations['styleTokens']['button_radius']);
        $this->assertArrayNotHasKey('evil_css', $mutations['styleTokens']);
        $this->assertSame('ঈদ স্পেশাল কালেকশন', $mutations['copy']['heroTitle']);

        // 3. StorefrontTheme emits whitelisted --sf-* CSS variables for live Blade storefront
        $styledPage = StorefrontPage::create([
            'storefront_id' => $sf->id,
            'business_id' => $sf->business_id,
            'name' => 'AI Styled Home',
            'slug' => null,
            'template' => 'focus',
            'status' => 'live',
            'draft_blocks' => ['design' => ['theme' => 'focus', 'styleTokens' => $mutations['styleTokens']]],
            'published_blocks' => ['design' => ['theme' => 'focus', 'styleTokens' => $mutations['styleTokens']]],
        ]);
        $resolved = StorefrontTheme::resolve($sf, $styledPage, false);
        $this->assertStringContainsString('--sf-header-bg:#411550', $resolved['style']);
        $this->assertStringContainsString('--sf-btn-radius:999px', $resolved['style']);
        $this->assertStringContainsString('--sf-headline-scale:1.12', $resolved['style']);

        // 4. Header "Ask Scalenow Bd" assistant returns Gemini answer and strips disallowed external URLs
        $askRes = $this->postJson('/assistant/ask', [
            'question' => 'স্টোরফ্রন্টে প্রোডাক্ট কিভাবে দেখাবো?',
            'page' => '/dashboard',
        ])->assertOk()
            ->assertJson([
                'ok' => true,
                'source' => 'gemini',
            ]);

        $links = $askRes->json('links');
        $this->assertCount(1, $links);
        $this->assertSame('/storefront/products', $links[0]['href']);
    }

    public function test_module9_security_throttle_utf8_sanitizer_jobs_and_mobile_css(): void
    {
        // Q4-002: Throttle middleware present on public order, Woo webhooks, and Storefront integration routes
        $routes = collect(Route::getRoutes()->getRoutes());
        $findMiddleware = function (string $uri, string $method) use ($routes): array {
            $match = $routes->first(fn ($r) => $r->uri() === $uri && in_array($method, $r->methods(), true));
            $this->assertNotNull($match, "Expected route {$method} /{$uri} to exist");

            return $match->gatherMiddleware();
        };

        $this->assertTrue(collect($findMiddleware('api/webhooks/woo/{token}/{type}/{event}', 'POST'))->contains(fn ($m) => str_starts_with($m, 'throttle:')));
        $this->assertTrue(collect($findMiddleware('api/webhooks/woo-auth', 'POST'))->contains(fn ($m) => str_starts_with($m, 'throttle:')));
        $this->assertTrue(collect($findMiddleware('order', 'POST'))->contains(fn ($m) => str_starts_with($m, 'throttle:')));
        $this->assertTrue(collect($findMiddleware('storefront/integrations/webhook/test', 'POST'))->contains(fn ($m) => str_starts_with($m, 'throttle:')));
        $this->assertTrue(collect($findMiddleware('storefront/ai/command', 'POST'))->contains(fn ($m) => str_starts_with($m, 'throttle:')));

        // Q4-008: UTF-8 Bangla preserved and <script>/onclick stripped by sanitizeHtml
        $svc = app(StorefrontService::class);
        $clean = $svc->sanitizeHtml('<p onclick="alert(1)">বাংলা প্রোডাক্ট বিবরণ</p><script>evil()</script>');
        $this->assertStringContainsString('বাংলা প্রোডাক্ট বিবরণ', $clean);
        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('onclick', $clean);

        // Q2-006: WooCommerce jobs have $timeout, failed(), and retryable jobs ($tries > 1) have $backoff
        foreach ([EnsureWooShippingZoneJob::class, ImportWooHistoryJob::class, ImportWooProductsJob::class, PushWooStockJob::class, WooReconciliationJob::class] as $jobClass) {
            $ref = new \ReflectionClass($jobClass);
            $this->assertTrue($ref->hasProperty('timeout'), "{$jobClass} missing \$timeout");
            $this->assertTrue($ref->hasMethod('failed'), "{$jobClass} missing failed()");
            $defaultTries = $ref->hasProperty('tries') ? ($ref->getDefaultProperties()['tries'] ?? 1) : 1;
            if ($defaultTries > 1) {
                $this->assertTrue($ref->hasProperty('backoff'), "{$jobClass} missing \$backoff");
            }
        }

        [$biz] = $this->seedStorefrontShop('Woo Fail Shop', 'woofail-m9@test.local', 'woo-fail-m9');
        $conn = IntegrationConnection::create([
            'business_id' => $biz->id,
            'platform' => 'woocommerce',
            'status' => 'active',
            'site_url' => 'https://example-woo.test',
            'woo_history_status' => 'running',
        ]);
        (new ImportWooHistoryJob($conn->id, 7))->failed(new \RuntimeException('Simulated timeout'));
        $this->assertSame('failed', $conn->fresh()->woo_history_status);

        // Q2-007: storefront:lapse-sweep has withoutOverlapping()
        $schedule = app(Schedule::class);
        $sweep = collect($schedule->events())->first(fn ($ev) => str_contains((string) $ev->command, 'storefront:lapse-sweep'));
        $this->assertNotNull($sweep);
        $this->assertTrue((bool) $sweep->withoutOverlapping);

        // Q5-003: scalenow-bd-storefront-v2.html isolates embedded desktop grid to min-width: 881px and enforces 1-col <= 880px
        $html = file_get_contents(public_path('scalenow-bd-storefront-v2.html'));
        $this->assertIsString($html);
        $this->assertStringContainsString('@media (min-width: 881px)', $html);
        $this->assertStringContainsString('grid-template-columns: minmax(0, 1fr) !important;', $html);
    }
}
