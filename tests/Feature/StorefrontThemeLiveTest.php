<?php

namespace Tests\Feature;

use App\Http\Controllers\StorefrontPublicController;
use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Product;
use App\Models\Storefront;
use App\Services\StorefrontService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Theme live (Task B, 2026-12-20): Noksha / Focus / Shohoj saved in the
 * builder design must make the CUSTOMER shop genuinely different -
 * classes, validated colour/font variables, Focus spec rows, hero
 * image, section scheme/spacing/columns - while legacy shops keep the
 * previous look and a draft design never leaks to customers.
 */
class StorefrontThemeLiveTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        config(['storefront.domain' => 'scalenowbd.com', 'app.url' => 'https://scalenowbd.com',
            'simulation.enabled' => false]);
    }

    private function design(string $theme, array $over = []): array
    {
        return array_merge([
            'theme' => $theme, 'palette' => 'plum', 'customColors' => null,
            'font' => 'classic', 'fontSize' => 'medium',
            'layout' => ['hero' => 'right', 'cols' => '3', 'cat' => 'round'],
            'sections' => [
                ['uid' => 'hero', 'type' => 'hero', 'visible' => true, 'config' => ['scheme' => 'soft', 'spacing' => 'medium', 'layout' => 'right', 'title' => '']],
                ['uid' => 'product', 'type' => 'product', 'visible' => true, 'config' => ['scheme' => 'light', 'spacing' => 'medium', 'layout' => '3', 'title' => '']],
            ],
            'copy' => ['heroTitle' => 'Same Headline', 'heroText' => 'Same text'],
            'productTitle' => 'Our Products', 'footerText' => 'Call us any time',
            'setup' => ['phone' => '01711111111', 'deliveryInside' => '60', 'deliveryOutside' => '120'],
        ], $over);
    }

    /** A published shop whose root page holds exactly what the builder
     *  publish path stores (builderDesignToBlocks), plus one product. */
    private function shop(string $sub, ?array $blocks, string $template = 'store'): array
    {
        $biz = Business::create(['name' => 'Theme Shop', 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => 500, 'first_purchase_at' => now()]);
        Storefront::updateOrCreate(['business_id' => $biz->id], ['subdomain' => $sub, 'status' => 'draft']);
        $sf = app(StorefrontService::class)->ensureFor($biz->id);
        $root = $sf->rootPage();
        if ($blocks !== null) {
            $root->update(['template' => $template, 'draft_blocks' => $blocks,
                'published_blocks' => $blocks, 'status' => 'live']);
        } else {
            $root->update(['published_blocks' => $root->draft_blocks, 'status' => 'live']);
        }
        $sf->update(['status' => 'published', 'published_at' => now()]);
        $p = Product::create(['business_id' => $biz->id, 'name' => 'Same Product',
            'sku' => 'SKU-'.$biz->id, 'price' => 1290, 'stock_qty' => 10, 'is_active' => true]);

        return [$sf->fresh(), $root->fresh(), $p];
    }

    private function html(string $sub, string $path = '/'): string
    {
        return $this->get('https://'.$sub.'.scalenowbd.com'.$path)->assertOk()->getContent();
    }

    public function test_three_saved_themes_render_genuinely_different_customer_shops(): void
    {
        $pages = [];
        foreach (['noksha', 'focus', 'shohoj'] as $theme) {
            $blocks = app(StorefrontService::class)->builderDesignToBlocks($this->design($theme), 'Theme Shop');
            $this->shop('theme-'.$theme, $blocks, $theme);
            $pages[$theme] = $this->html('theme-'.$theme);
            $this->assertStringContainsString('sf-themed sf-theme-'.$theme, $pages[$theme]);
            $this->assertStringContainsString('data-sf-theme="'.$theme.'"', $pages[$theme]);
            $this->assertStringContainsString('Same Headline', $pages[$theme]);
            $this->assertStringContainsString('Same Product', $pages[$theme]);
        }

        // Structural, not just a class name: Focus alone carries the
        // builder's spec rows with the real product + price; Shohoj
        // alone drops the announcement bar; Noksha forces the serif
        // display heading the builder sets for it.
        $this->assertStringContainsString('class="sf-spec"', $pages['focus']);
        $this->assertStringContainsString('<dd>৳1,290</dd>', $pages['focus']);
        $this->assertStringContainsString('Cash on Delivery', $pages['focus']);
        $this->assertStringNotContainsString('sf-spec', $pages['noksha']);
        $this->assertStringNotContainsString('sf-spec', $pages['shohoj']);
        $this->assertStringContainsString('sf-announcement', $pages['noksha']);
        $this->assertStringContainsString('sf-announcement', $pages['focus']);
        $this->assertStringNotContainsString('sf-announcement', $pages['shohoj']);
        $this->assertStringContainsString("--store-heading:Georgia, 'Noto Serif Bengali', serif", $pages['noksha']);

        // The stylesheet the pages load really draws them differently:
        // Noksha arched images, Focus dark + yellow, Shohoj square/black.
        $css = file_get_contents(public_path('css/storefront.css'));
        $this->assertMatchesRegularExpression('/\.sf-theme-noksha \.sf-hero-media img\{[^}]*999px 999px/', $css);
        $this->assertMatchesRegularExpression('/\.sf-theme-noksha \.sf-card\{[^}]*text-align:center/', $css);
        $this->assertMatchesRegularExpression('/\.sf-theme-focus \.sf-hero\{background:#16151b/', $css);
        $this->assertMatchesRegularExpression('/\.sf-theme-focus \.sf-hero \.sf-btn\{background:#ffd54a/', $css);
        $this->assertMatchesRegularExpression('/\.sf-theme-shohoj \.sf-card \.sf-thumb\{[^}]*border-radius:0/', $css);
        $this->assertMatchesRegularExpression('/\.sf-theme-shohoj \.sf-card \.sf-btn[^{]*\{background:#17151a/', $css);

        // Same copy, same product - the three documents still differ.
        $strip = fn ($h) => preg_replace(['#/\d+#', '/SKU-\d+/', '/[A-Za-z0-9]{32,}/'], 'X', $h);
        $this->assertNotSame($strip($pages['noksha']), $strip($pages['focus']));
        $this->assertNotSame($strip($pages['focus']), $strip($pages['shohoj']));
        $this->assertNotSame($strip($pages['noksha']), $strip($pages['shohoj']));
    }

    public function test_saved_colour_font_scale_columns_section_settings_and_hero_image_apply(): void
    {
        $design = $this->design('shohoj', [
            'palette' => 'earth',
            'customColors' => ['primary' => '#0f766e', 'soft' => '#e0f2f1', 'bg' => '#f7fcfb', 'ink' => '#123332', 'button' => '#0f766e'],
            'font' => 'literary', 'fontSize' => 'large',
            'layout' => ['hero' => 'right', 'cols' => '2'],
            'heroImage' => self::PNG,
            'sections' => [
                ['uid' => 'hero', 'type' => 'hero', 'visible' => true, 'config' => ['scheme' => 'soft', 'spacing' => 'high', 'layout' => 'right', 'title' => '']],
                ['uid' => 'product', 'type' => 'product', 'visible' => true, 'config' => ['scheme' => 'light', 'spacing' => 'low', 'layout' => '2', 'title' => '']],
            ],
        ]);
        $blocks = app(StorefrontService::class)->builderDesignToBlocks($design, 'Theme Shop');
        [, , $p] = $this->shop('theme-custom', $blocks, 'shohoj');
        $h = $this->html('theme-custom');

        $this->assertStringContainsString('--store-primary:#0f766e', $h);
        $this->assertStringContainsString('--sf-accent:#0f766e', $h);
        $this->assertStringContainsString('--store-soft:#e0f2f1', $h);
        $this->assertStringContainsString('--store-bg:#f7fcfb', $h);
        $this->assertStringContainsString('--store-heading:"Noto Serif Bengali", Georgia', $h); // literary
        $this->assertStringContainsString('--store-scale:1.13', $h); // large
        $this->assertStringContainsString('sf-cols-2', $h);
        $this->assertStringContainsString('sf-scheme-soft sf-space-high sf-lay-right', $h);
        $this->assertStringContainsString('sf-space-low sf-lay-2', $h);
        $this->assertStringContainsString('class="sf-hero-media"><img src="'.self::PNG.'"', $h);
        $this->assertStringContainsString('Call us any time', $h); // design footer

        // The product page follows the shop's published theme too.
        $prod = $this->html('theme-custom', '/p/'.$p->id);
        $this->assertStringContainsString('sf-theme-shohoj', $prod);
        $this->assertStringContainsString('--store-primary:#0f766e', $prod);
    }

    public function test_palette_and_font_pack_resolve_from_saved_ids(): void
    {
        $blocks = app(StorefrontService::class)->builderDesignToBlocks(
            $this->design('focus', ['palette' => 'ink', 'font' => 'simple', 'fontSize' => 'small']), 'Theme Shop');
        $this->shop('theme-ink', $blocks, 'focus');
        $h = $this->html('theme-ink');
        $this->assertStringContainsString('--store-primary:#243d52', $h); // builder ink palette
        $this->assertStringContainsString('--store-heading:"Hind Siliguri"', $h); // simple sans
        $this->assertStringContainsString('--store-scale:0.9', $h);
    }

    public function test_template_only_page_and_legacy_shop_and_text_only_hero(): void
    {
        // Page created from the Focus template, never opened in the
        // builder: theme id alone still themes the shop, and the
        // seller's branding colour stays the accent.
        $blocks = app(StorefrontService::class)->templateBlocks('focus', 'Theme Shop');
        [$sf] = $this->shop('theme-tpl', $blocks, 'focus');
        $b = (array) $sf->branding;
        $b['theme_color'] = '#123456';
        $sf->update(['branding' => $b]);
        $h = $this->html('theme-tpl');
        $this->assertStringContainsString('sf-theme-focus', $h);
        $this->assertStringContainsString('class="sf-spec"', $h);
        $this->assertStringContainsString('--store-primary:#123456', $h);

        // Legacy shop (store template, no design): exact previous look.
        $this->shop('theme-legacy', null);
        $legacy = $this->html('theme-legacy');
        $this->assertStringNotContainsString('sf-themed', $legacy);
        $this->assertStringNotContainsString('sf-spec', $legacy);
        $this->assertStringContainsString('--sf-accent:#411550', $legacy);

        // Seller explicitly set the hero to text-only: no hero image.
        $design = $this->design('noksha', ['heroImage' => self::PNG, 'sections' => [
            ['uid' => 'hero', 'type' => 'hero', 'visible' => true, 'config' => ['scheme' => 'soft', 'spacing' => 'medium', 'layout' => 'text', 'title' => '']],
            ['uid' => 'product', 'type' => 'product', 'visible' => true, 'config' => ['title' => '']],
        ]]);
        $this->shop('theme-text', app(StorefrontService::class)->builderDesignToBlocks($design, 'Theme Shop'), 'noksha');
        $this->assertStringNotContainsString('sf-hero-media', $this->html('theme-text'));
    }

    public function test_draft_design_never_leaks_live_but_preview_shows_it_and_tampering_is_dropped(): void
    {
        $svc = app(StorefrontService::class);
        $live = $svc->builderDesignToBlocks($this->design('noksha'), 'Theme Shop');
        [$sf, $root] = $this->shop('theme-draft', $live, 'noksha');
        $root->update(['draft_blocks' => $svc->builderDesignToBlocks($this->design('focus'), 'Theme Shop')]);

        $h = $this->html('theme-draft');
        $this->assertStringContainsString('sf-theme-noksha', $h);
        $this->assertStringNotContainsString('sf-spec', $h);

        $preview = app(StorefrontPublicController::class)
            ->renderPageHtml(Request::create('/'), $sf, $root->fresh(), (array) $root->fresh()->draft_blocks, true);
        $this->assertStringContainsString('sf-theme-focus', $preview);
        $this->assertStringContainsString('class="sf-spec"', $preview);

        // Tampered saved JSON can never inject CSS/markup into the shop.
        $evil = $this->design('focus', [
            'customColors' => ['primary' => 'red}body{opacity:0.12345', 'bg' => 'url(javascript:alert(1))'],
            'font' => 'x;}</style><script>alert(1)</script>',
            'heroImage' => 'javascript:alert(1)',
            'sections' => [
                ['uid' => 'hero', 'type' => 'hero', 'visible' => true, 'config' => ['scheme' => 'evil', 'spacing' => 'huge', 'layout' => 'right" onclick="x', 'title' => '']],
                ['uid' => 'product', 'type' => 'product', 'visible' => true, 'config' => ['title' => '']],
            ],
        ]);
        $this->shop('theme-evil', $svc->builderDesignToBlocks($evil, 'Theme Shop'), 'focus');
        $h = $this->html('theme-evil');
        $this->assertStringNotContainsString('opacity:0.12345', $h);
        $this->assertStringNotContainsString('alert(1)', $h);
        $this->assertStringNotContainsString('sf-scheme-evil', $h);
        $this->assertStringContainsString('--store-primary:#5b314d', $h); // plum fallback
        $this->assertStringNotContainsString('sf-hero-media', $h);
    }
}
