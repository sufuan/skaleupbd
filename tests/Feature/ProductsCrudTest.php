<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\ComboComponent;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\StockLedger;
use App\Models\TokenLedger;
use App\Models\User;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Products module full CRUD gate (2026-12-20): every route the
 * redesign Products / Add Product pages actually call, with the exact
 * payload shapes those pages send (useForm + forceFormData, so numbers
 * and booleans arrive as strings, empty boxes as ''), for the platform
 * admin in his own shop, the admin in view-as, and a seller in his own
 * shop only. Stock ADJUSTMENT itself belongs to the Inventory round;
 * here stock only enters through product/variant forms.
 */
class ProductsCrudTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: Business, 1: User} */
    private function shop(int $balance = 500, string $name = 'Sitara Fashion'): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 'shop-'.uniqid(), 'status' => 'approved']);
        DB::table('storefronts')->insert([
            'business_id' => $biz->id, 'subdomain' => 'sf-'.$biz->id.'-'.uniqid(), 'status' => 'published',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        BusinessWallet::create([
            'business_id' => $biz->id, 'balance' => $balance, 'status' => 'active',
            'first_purchase_at' => now(),
        ]);
        $user = User::factory()->owner()->create(['business_id' => $biz->id]);

        return [$biz, $user];
    }

    /** The AddProduct.jsx useForm shape, filled like a real BD seller. */
    private function createPayload(array $over = []): array
    {
        return array_merge([
            'name' => 'Premium Cotton Panjabi', 'sku' => 'SF-PNJ-001', 'barcode' => '8801234567890',
            'price' => '1450.50', 'cost' => '920', 'original_price' => '1850',
            'offer_price' => '', 'offer_starts_at' => '', 'offer_ends_at' => '',
            'aliases' => 'sada panjabi, eid panjabi', 'max_discount_pct' => '10',
            'stock_qty' => '40', 'alert_qty' => '5',
            'manage_stock' => '1', 'featured' => '0', 'is_active' => '1', 'type' => 'single',
            'category_id' => '', 'brand_id' => '', 'weight' => '0.450', 'weight_unit' => 'kg',
            'short_description' => 'Soft premium cotton, Eid collection',
            'long_description' => '100% cotton, embroidered collar, made in Bangladesh.',
            'shipping_note' => 'Dhaka 80 taka, outside 130 taka', 'admin_note' => 'Baburhat lot',
            'warranty_policy' => '', 'warranty_coverage' => '',
            'gallery' => [], 'mode' => 'single', 'variants' => [], 'components' => [],
        ], $over);
    }

    /** The Products.jsx EditModal useForm shape for an existing product. */
    private function editPayload(Product $p, array $over = []): array
    {
        return array_merge([
            '_method' => 'PATCH',
            'name' => $p->name, 'sku' => $p->sku, 'barcode' => $p->barcode ?: '',
            'price' => (string) $p->price, 'cost' => (string) $p->cost,
            'original_price' => $p->original_price ?: '', 'offer_price' => $p->offer_price ?: '',
            'offer_starts_at' => '', 'offer_ends_at' => '', 'aliases' => $p->aliases ?: '',
            'max_discount_pct' => $p->max_discount_pct ?? '', 'stock_qty' => (string) $p->stock_qty,
            'alert_qty' => (string) $p->alert_qty,
            'manage_stock' => $p->manage_stock ? '1' : '0', 'featured' => $p->featured ? '1' : '0',
            'is_active' => $p->is_active ? '1' : '0', 'type' => $p->type,
            'category_id' => $p->category_id ?: '', 'brand_id' => $p->brand_id ?: '',
            'weight' => $p->weight ?: '', 'weight_unit' => $p->weight_unit ?: 'kg',
            'short_description' => $p->short_description ?: '', 'long_description' => $p->long_description ?: '',
            'shipping_note' => $p->shipping_note ?: '', 'admin_note' => $p->admin_note ?: '',
            'warranty_policy' => $p->warranty_policy ?: '', 'warranty_coverage' => $p->warranty_coverage ?: '',
            'gallery' => $p->gallery ?: [], 'remove_image' => '0',
            'components' => [], 'components_present' => '1',
        ], $over);
    }

    private function makeProduct(int $biz, array $over = []): Product
    {
        return Product::create(array_merge([
            'business_id' => $biz, 'name' => 'Cotton Panjabi', 'sku' => 'SF-'.uniqid(),
            'price' => 1450, 'cost' => 920, 'stock_qty' => 0, 'is_active' => true,
            'manage_stock' => true, 'type' => 'single', 'alert_qty' => 5,
        ], $over));
    }

    // ---------------- pages render, empty and populated ----------------

    public function test_products_and_create_pages_render_empty_with_the_props_the_design_reads(): void
    {
        [$biz, $seller] = $this->shop();

        $this->actingAs($seller)->get('/inventory/products')->assertOk()->assertInertia(
            fn (Assert $p) => $p->component('Inventory/Products')
                ->has('products.data', 0)->where('products.total', 0)
                ->where('summary.products', 0)->where('summary.total_stock', 0)
                ->has('inactive', 0)->has('combos', 0)->has('wraps', 0)
                ->has('categories', 0)->has('brands', 0)->has('allProducts', 0)
                ->where('filters.search', '')
        );
        $this->actingAs($seller)->get('/inventory/products/create')->assertOk()->assertInertia(
            fn (Assert $p) => $p->component('Inventory/AddProduct')
                ->has('categories', 0)->has('brands', 0)->has('allProducts', 0)
                ->where('businessName', 'Sitara Fashion')
        );
    }

    public function test_create_read_search_and_summary_round_trip(): void
    {
        [$biz, $seller] = $this->shop();
        $cat = ProductCategory::create(['business_id' => $biz->id, 'name' => 'Panjabi']);
        $brand = ProductBrand::create(['business_id' => $biz->id, 'name' => 'Sitara']);

        $this->actingAs($seller)->post('/inventory/products', $this->createPayload([
            'category_id' => (string) $cat->id, 'brand_id' => (string) $brand->id,
        ]))->assertRedirect('/inventory/products')->assertSessionHas('success');

        $p = Product::where('business_id', $biz->id)->firstOrFail();
        $this->assertSame('SF-PNJ-001', $p->sku);
        $this->assertSame('8801234567890', $p->barcode);
        $this->assertEqualsWithDelta(1450.50, (float) $p->price, 0.001);
        $this->assertSame(40, (int) $p->stock_qty, 'opening stock must land');
        $this->assertTrue(StockLedger::where('product_id', $p->id)->where('type', 'adjust_in')->exists(), 'opening stock goes through the ledger');
        $this->assertSame($cat->id, (int) $p->category_id);
        $this->assertSame($brand->id, (int) $p->brand_id);

        // List props: the row carries every field the table + EditModal read.
        $this->actingAs($seller)->get('/inventory/products')->assertOk()->assertInertia(
            fn (Assert $i) => $i->has('products.data', 1)
                ->where('products.data.0.name', 'Premium Cotton Panjabi')
                ->where('products.data.0.available', 40)
                ->where('products.data.0.barcode', '8801234567890')
                ->where('summary.products', 1)->where('summary.total_stock', 40)
                ->where('summary.sell_value', fn ($v) => abs((float) $v - 40 * 1450.50) < 0.01)
                ->where('summary.cost_value', fn ($v) => abs((float) $v - 40 * 920) < 0.01)
        );

        // Server search must find the product by name, SKU AND barcode -
        // the page filters on all three, so a barcode-only miss on the
        // server made a scanned/typed barcode read "no products".
        foreach (['Panjabi', 'SF-PNJ', '8801234567890'] as $q) {
            $this->actingAs($seller)->get('/inventory/products?search='.urlencode($q))
                ->assertOk()->assertInertia(fn (Assert $i) => $i->has('products.data', 1)->where('filters.search', $q));
        }
        $this->actingAs($seller)->get('/inventory/products?search=does-not-exist')
            ->assertOk()->assertInertia(fn (Assert $i) => $i->has('products.data', 0));
    }

    public function test_blank_sku_auto_generates_and_pagination_holds(): void
    {
        [$biz, $seller] = $this->shop();
        $this->actingAs($seller)->post('/inventory/products', $this->createPayload([
            'sku' => '', 'barcode' => '', 'stock_qty' => '0',
        ]))->assertSessionHasNoErrors();
        $this->assertStringStartsWith('PRODUCT-AUTO-', Product::firstOrFail()->sku);

        for ($n = 1; $n <= 24; $n++) {
            $this->makeProduct($biz->id, ['name' => sprintf('Item %02d', $n), 'sku' => 'IT-'.$n]);
        }
        $this->actingAs($seller)->get('/inventory/products')->assertInertia(
            fn (Assert $i) => $i->has('products.data', 20)->where('products.total', 25)->has('allProducts', 25)
        );
        $this->actingAs($seller)->get('/inventory/products?page=2')->assertInertia(
            fn (Assert $i) => $i->has('products.data', 5)
        );
    }

    // ---------------- validation: honest errors, never a 500 ----------------

    public function test_validation_errors_are_honest_and_nothing_is_created(): void
    {
        [$biz, $seller] = $this->shop();

        $cases = [
            'name' => ['name' => ''],
            'price' => ['price' => ''],
            'negative price' => ['price' => '-100'],
            'negative cost' => ['cost' => '-5'],
            'negative stock' => ['stock_qty' => '-3'],
            'bad type' => ['type' => 'service'],
            'discount over 90' => ['max_discount_pct' => '95'],
        ];
        foreach ($cases as $label => $over) {
            $r = $this->actingAs($seller)->from('/inventory/products/create')
                ->post('/inventory/products', $this->createPayload($over));
            $this->assertNotSame(500, $r->status(), $label);
            $r->assertSessionHasErrors();
        }
        $this->assertSame(0, Product::count());

        // Another shop's category/brand can never be stored.
        [$other] = $this->shop(name: 'Other Shop');
        $foreignCat = ProductCategory::create(['business_id' => $other->id, 'name' => 'Foreign']);
        $this->actingAs($seller)->from('/inventory/products/create')->post('/inventory/products', $this->createPayload([
            'category_id' => (string) $foreignCat->id,
        ]))->assertSessionHasErrors('category_id');
        $this->assertSame(0, Product::count());
    }

    public function test_duplicate_sku_or_barcode_is_a_plain_error_not_a_crash(): void
    {
        Storage::fake('public');
        [$biz, $seller] = $this->shop();
        $this->makeProduct($biz->id, ['sku' => 'SF-PNJ-001', 'barcode' => '8801234567890']);

        // The form's own "generate SKU" is random SN-####, so a collision
        // is a real seller path: it must be a validation error, not the
        // (business_id, sku) unique constraint blowing up as a 500.
        $this->actingAs($seller)->from('/inventory/products/create')
            ->post('/inventory/products', $this->createPayload(['barcode' => '']))
            ->assertSessionHasErrors('sku');
        $this->assertSame(1, Product::count());

        // Duplicate barcode with a photo attached: refused, and the
        // uploaded file must not be orphaned on disk.
        $this->actingAs($seller)->from('/inventory/products/create')
            ->post('/inventory/products', $this->createPayload([
                'sku' => 'SF-NEW-9', 'image' => UploadedFile::fake()->image('panjabi.jpg', 600, 600),
            ]))->assertSessionHasErrors('barcode');
        $this->assertSame(1, Product::count());
        $this->assertSame([], Storage::disk('public')->allFiles('products'), 'a refused save leaves no orphan photo');

        // Same SKU in ANOTHER shop is fine - SKUs are per shop.
        [$other, $otherSeller] = $this->shop(name: 'Other Shop');
        $this->actingAs($otherSeller)->post('/inventory/products', $this->createPayload(['stock_qty' => '0']))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, Product::where('business_id', $other->id)->count());
    }

    public function test_editing_onto_an_existing_sku_is_refused_cleanly(): void
    {
        [$biz, $seller] = $this->shop();
        $a = $this->makeProduct($biz->id, ['sku' => 'SF-A']);
        $b = $this->makeProduct($biz->id, ['sku' => 'SF-B', 'name' => 'Silk Saree']);

        $this->actingAs($seller)->from('/inventory/products')
            ->post("/inventory/products/{$b->id}", $this->editPayload($b, ['sku' => 'SF-A']))
            ->assertSessionHasErrors('sku');
        $this->assertSame('SF-B', $b->fresh()->sku);

        // A blanked SKU box on edit keeps the current code (NOT NULL
        // column - this used to crash the save).
        $this->actingAs($seller)->post("/inventory/products/{$b->id}", $this->editPayload($b, ['sku' => '']))
            ->assertSessionHasNoErrors();
        $this->assertSame('SF-B', $b->fresh()->sku);

        // Keeping its own SKU on a normal edit stays allowed.
        $this->actingAs($seller)->post("/inventory/products/{$a->id}", $this->editPayload($a, ['price' => '1550']))
            ->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(1550, (float) $a->fresh()->price, 0.001);
    }

    public function test_a_reversed_offer_window_is_refused_instead_of_silently_never_running(): void
    {
        [$biz, $seller] = $this->shop();
        $this->actingAs($seller)->from('/inventory/products/create')->post('/inventory/products', $this->createPayload([
            'offer_price' => '1190', 'offer_starts_at' => '2026-12-25', 'offer_ends_at' => '2026-12-20',
        ]))->assertSessionHasErrors('offer_ends_at');
        $this->assertSame(0, Product::count());

        $this->actingAs($seller)->post('/inventory/products', $this->createPayload([
            'stock_qty' => '0', 'offer_price' => '1190',
            'offer_starts_at' => now()->toDateString(), 'offer_ends_at' => now()->addDays(5)->toDateString(),
        ]))->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(1190, Product::firstOrFail()->effectivePrice(), 0.001);
    }

    // ---------------- image upload / replace / remove ----------------

    public function test_image_upload_replace_remove_and_delete_cleanup(): void
    {
        Storage::fake('public');
        [$biz, $seller] = $this->shop();

        $this->actingAs($seller)->post('/inventory/products', $this->createPayload([
            'stock_qty' => '0', 'image' => UploadedFile::fake()->image('panjabi.jpg', 800, 800),
        ]))->assertSessionHasNoErrors();
        $p = Product::firstOrFail();
        $this->assertNotNull($p->image);
        Storage::disk('public')->assertExists($p->image);
        $this->assertSame('/storage/'.$p->image, $p->imageUrl());
        $first = $p->image;

        // A non-image and an oversize image are refused, old photo kept.
        $this->actingAs($seller)->from('/inventory/products')
            ->post("/inventory/products/{$p->id}", $this->editPayload($p, [
                'image' => UploadedFile::fake()->create('notes.pdf', 40, 'application/pdf'),
            ]))->assertSessionHasErrors('image');
        $this->actingAs($seller)->from('/inventory/products')
            ->post("/inventory/products/{$p->id}", $this->editPayload($p, [
                'image' => UploadedFile::fake()->image('huge.jpg')->size(6000),
            ]))->assertSessionHasErrors('image');
        $this->assertSame($first, $p->fresh()->image);

        // Replace: new file stored, old file deleted.
        $this->actingAs($seller)->post("/inventory/products/{$p->id}", $this->editPayload($p->fresh(), [
            'image' => UploadedFile::fake()->image('panjabi-2.png', 800, 800),
        ]))->assertSessionHasNoErrors();
        $second = $p->fresh()->image;
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertExists($second);
        Storage::disk('public')->assertMissing($first);

        // Remove control: back to no image, file gone.
        $this->actingAs($seller)->post("/inventory/products/{$p->id}", $this->editPayload($p->fresh(), [
            'remove_image' => '1',
        ]))->assertSessionHasNoErrors();
        $this->assertNull($p->fresh()->image);
        Storage::disk('public')->assertMissing($second);
    }

    public function test_gallery_keeps_real_links_and_drops_dead_browser_blob_links(): void
    {
        [$biz, $seller] = $this->shop();
        // PhotoUploadField turns picked gallery FILES into blob: object
        // URLs and sends those strings; a blob: link dies with the tab,
        // so storing it leaves a permanently broken photo. The backend
        // must never persist one (real gallery file upload needs the
        // frontend to send the files - design list).
        $this->actingAs($seller)->post('/inventory/products', $this->createPayload([
            'stock_qty' => '0',
            'gallery' => ['https://cdn.example.com/a.jpg', 'blob:https://scalenowbd.com/9f2c-11', ''],
        ]))->assertSessionHasNoErrors();
        $this->assertSame(['https://cdn.example.com/a.jpg'], Product::firstOrFail()->gallery);
    }

    // ---------------- update / toggles / money ----------------

    public function test_update_saves_fields_but_never_stock_or_client_totals(): void
    {
        [$biz, $seller] = $this->shop();
        $p = $this->makeProduct($biz->id, ['stock_qty' => 40]);

        $this->actingAs($seller)->post("/inventory/products/{$p->id}", $this->editPayload($p, [
            'name' => 'Premium Cotton Panjabi - Eid', 'price' => '1590', 'cost' => '950',
            'stock_qty' => '9999', 'featured' => '1', 'warranty_policy' => '7 days easy exchange',
            'sell_value' => '1', 'business_id' => '999',
        ]))->assertSessionHasNoErrors()->assertSessionHas('success');

        $p->refresh();
        $this->assertSame('Premium Cotton Panjabi - Eid', $p->name);
        $this->assertSame(40, (int) $p->stock_qty, 'stock only moves through Adjust, never the edit form');
        $this->assertSame($biz->id, (int) $p->business_id);
        $this->assertTrue((bool) $p->featured);

        // Inactive (draft) products leave the active totals but stay listed.
        $this->actingAs($seller)->post("/inventory/products/{$p->id}/toggle", ['field' => 'is_active']);
        $this->assertFalse((bool) $p->fresh()->is_active);
        $this->actingAs($seller)->get('/inventory/products')->assertInertia(
            fn (Assert $i) => $i->where('summary.products', 0)->where('summary.total_stock', 0)->has('inactive', 1)
        );
        $this->actingAs($seller)->post("/inventory/products/{$p->id}/toggle", ['field' => 'is_active']);
        $this->actingAs($seller)->post("/inventory/products/{$p->id}/toggle", ['field' => 'manage_stock']);
        $this->assertTrue((bool) $p->fresh()->is_active);
        $this->assertFalse((bool) $p->fresh()->manage_stock);
        $this->actingAs($seller)->post("/inventory/products/{$p->id}/toggle", ['field' => 'price'])
            ->assertStatus(422);
    }

    // ---------------- variants ----------------

    public function test_variants_from_the_create_form_and_their_stock_counts_in_the_header(): void
    {
        [$biz, $seller] = $this->shop();

        // AddProduct "With Variants": rows are {name, price, stock_qty},
        // an untouched placeholder row rides along.
        $this->actingAs($seller)->post('/inventory/products', $this->createPayload([
            'name' => 'Cotton Polo T-Shirt', 'sku' => 'SF-POLO-1', 'barcode' => '',
            'price' => '650', 'cost' => '380', 'stock_qty' => '0', 'mode' => 'variants',
            'variants' => [
                ['name' => 'Size: M / Color: Navy', 'price' => '650', 'stock_qty' => '25'],
                ['name' => 'Size: L / Color: Navy', 'price' => '690', 'stock_qty' => '15'],
                ['name' => '', 'price' => '', 'stock_qty' => '0'],
            ],
        ]))->assertSessionHasNoErrors();

        $p = Product::firstOrFail();
        $this->assertSame(2, ProductVariant::where('product_id', $p->id)->count());

        // The header totals a seller acts on must include variant stock:
        // the parent row's own stock is 0 by design, so summing it read
        // "0 stock, 0 taka" over a fully stocked variant catalogue.
        $this->actingAs($seller)->get('/inventory/products')->assertInertia(
            fn (Assert $i) => $i->where('products.data.0.available', 40)
                ->where('products.data.0.has_variants', true)
                ->where('summary.total_stock', 40)
                ->where('summary.sell_value', fn ($v) => abs((float) $v - (25 * 650 + 15 * 690)) < 0.01)
                ->where('summary.cost_value', fn ($v) => abs((float) $v - 40 * 380) < 0.01)
                ->where('summary.out_of_stock', 0)
                ->has('variants.'.$p->id, 2)
        );
        // AI readiness sees the variants' stock too.
        $this->assertNotContains('Stock recorded', $p->fresh()->aiReadiness()['missing']);
    }

    public function test_a_bad_variant_row_refuses_the_whole_create_and_orphans_no_photo(): void
    {
        Storage::fake('public');
        [$biz, $seller] = $this->shop();
        $this->actingAs($seller)->from('/inventory/products/create')->post('/inventory/products', $this->createPayload([
            'stock_qty' => '0', 'mode' => 'variants',
            'image' => UploadedFile::fake()->image('polo.jpg', 600, 600),
            'variants' => [['name' => 'Size: L', 'price' => '690', 'stock_qty' => '-4']],
        ]))->assertSessionHasErrors();
        $this->assertSame(0, Product::count());
        $this->assertSame([], Storage::disk('public')->allFiles('products'));
    }

    public function test_variant_add_edit_stock_delta_floor_and_delete_guard(): void
    {
        [$biz, $seller] = $this->shop();
        $p = $this->makeProduct($biz->id);

        // Variations tab add shape: {name, price, stock_qty}
        $this->actingAs($seller)->post("/inventory/products/{$p->id}/variants", [
            'name' => 'Size: XL / Color: Maroon', 'price' => '720', 'stock_qty' => '10',
        ])->assertSessionHas('success');
        $v = ProductVariant::firstOrFail();

        // VariantRow save shape, with a stock delta that must hit the ledger.
        $this->actingAs($seller)->patch("/inventory/variants/{$v->id}", [
            'name' => 'Size: XL / Color: Maroon', 'sku' => null, 'price' => '750',
            'cost' => null, 'stock_delta' => 5, 'reason' => 'Manual Adjustment',
        ])->assertSessionHas('success');
        $this->assertSame(15, (int) $v->fresh()->stock_qty);
        $this->assertTrue(StockLedger::where('variant_id', $v->id)->exists());

        // Floor: below zero refused with a plain error, nothing moves.
        $this->actingAs($seller)->patch("/inventory/variants/{$v->id}", [
            'name' => $v->name, 'sku' => null, 'price' => '750', 'cost' => null,
            'stock_delta' => -99, 'reason' => 'Manual Adjustment',
        ])->assertSessionHas('error');
        $this->assertSame(15, (int) $v->fresh()->stock_qty);

        // A variant holding stock cannot be deleted; an empty one can.
        $this->actingAs($seller)->delete("/inventory/variants/{$v->id}")->assertSessionHas('error');
        $this->assertSame(1, ProductVariant::count());
        $empty = ProductVariant::create(['business_id' => $biz->id, 'product_id' => $p->id, 'name' => 'Size: S', 'stock_qty' => 0]);
        $this->actingAs($seller)->delete("/inventory/variants/{$empty->id}")->assertSessionHas('success');
        $this->assertSame(1, ProductVariant::count());

        $this->actingAs($seller)->from('/inventory/products')->post("/inventory/products/{$p->id}/variants", [
            'name' => 'Size: M', 'price' => '-10', 'stock_qty' => '1',
        ])->assertSessionHasErrors('price');
    }

    // ---------------- combo / wrap ----------------

    public function test_combo_create_edit_recipe_and_derived_stock(): void
    {
        [$biz, $seller] = $this->shop();
        $shirt = $this->makeProduct($biz->id, ['name' => 'Polo Shirt', 'sku' => 'SF-SH', 'stock_qty' => 30]);
        $cap = $this->makeProduct($biz->id, ['name' => 'Cap', 'sku' => 'SF-CAP', 'stock_qty' => 12]);

        $this->actingAs($seller)->post('/inventory/products', $this->createPayload([
            'name' => 'Eid Combo: Polo + Cap', 'sku' => 'SF-COMBO-1', 'barcode' => '',
            'price' => '990', 'cost' => '600', 'stock_qty' => '0', 'type' => 'combo',
            'components' => [
                ['product_id' => (string) $shirt->id, 'qty' => '1'],
                ['product_id' => (string) $cap->id, 'qty' => '2'],
            ],
        ]))->assertSessionHasNoErrors();
        $combo = Product::where('sku', 'SF-COMBO-1')->firstOrFail();
        $this->assertSame(6, $combo->available(), '12 caps / 2 per combo');

        $this->actingAs($seller)->get('/inventory/products')->assertInertia(
            fn (Assert $i) => $i->has('combos', 1)->has('combos.0.components', 2)
                // Combo units are the components themselves - never double counted.
                ->where('summary.total_stock', 42)
        );

        // Recipe replace through the edit form.
        $this->actingAs($seller)->post("/inventory/products/{$combo->id}", $this->editPayload($combo, [
            'components' => [['product_id' => (string) $shirt->id, 'qty' => '2']],
        ]))->assertSessionHasNoErrors();
        $this->assertSame(1, ComboComponent::where('combo_product_id', $combo->id)->count());
        $this->assertSame(15, $combo->fresh()->available());

        // A combo with no component, a foreign component, and a variant
        // product as component are all refused plainly.
        $this->actingAs($seller)->from('/inventory/products/create')->post('/inventory/products', $this->createPayload([
            'sku' => 'SF-COMBO-2', 'barcode' => '', 'type' => 'combo', 'components' => [],
        ]))->assertSessionHasErrors('components');
        [$other] = $this->shop(name: 'Other Shop');
        $foreign = $this->makeProduct($other->id);
        $this->actingAs($seller)->from('/inventory/products/create')->post('/inventory/products', $this->createPayload([
            'sku' => 'SF-COMBO-3', 'barcode' => '', 'type' => 'combo',
            'components' => [['product_id' => (string) $foreign->id, 'qty' => '1']],
        ]))->assertSessionHasErrors();
        $variantProduct = $this->makeProduct($biz->id, ['name' => 'Variant Tee', 'sku' => 'SF-VT']);
        ProductVariant::create(['business_id' => $biz->id, 'product_id' => $variantProduct->id, 'name' => 'L', 'stock_qty' => 5]);
        $this->actingAs($seller)->from('/inventory/products/create')->post('/inventory/products', $this->createPayload([
            'sku' => 'SF-COMBO-4', 'barcode' => '', 'type' => 'combo',
            'components' => [['product_id' => (string) $variantProduct->id, 'qty' => '1']],
        ]))->assertSessionHasErrors('components');
        // A combo created WITH variant rows could never sell either.
        $this->actingAs($seller)->from('/inventory/products/create')->post('/inventory/products', $this->createPayload([
            'sku' => 'SF-COMBO-5', 'barcode' => '', 'type' => 'combo', 'mode' => 'variants',
            'components' => [['product_id' => (string) $shirt->id, 'qty' => '1']],
            'variants' => [['name' => 'Size: L', 'price' => '990', 'stock_qty' => '3']],
        ]))->assertSessionHasErrors('variants');
        $this->assertSame(1, Product::where('type', 'combo')->count());
    }

    public function test_adding_a_variant_cannot_silently_break_a_combo(): void
    {
        [$biz, $seller] = $this->shop();
        $shirt = $this->makeProduct($biz->id, ['name' => 'Polo Shirt', 'sku' => 'SF-SH', 'stock_qty' => 30]);
        $combo = $this->makeProduct($biz->id, ['name' => 'Combo', 'sku' => 'SF-CB', 'type' => 'combo']);
        ComboComponent::create(['business_id' => $biz->id, 'combo_product_id' => $combo->id, 'component_product_id' => $shirt->id, 'qty' => 1]);

        // The reverse door of the variant-component rule: the combo save
        // refuses a variant product, so adding a variant to a product a
        // combo already uses (or to the combo itself) must refuse too -
        // otherwise the combo reads out of stock forever, unexplained.
        $this->actingAs($seller)->post("/inventory/products/{$shirt->id}/variants", [
            'name' => 'Size: L', 'price' => '690', 'stock_qty' => '5',
        ])->assertSessionHas('error');
        $this->actingAs($seller)->post("/inventory/products/{$combo->id}/variants", [
            'name' => 'Size: L', 'price' => '990', 'stock_qty' => '5',
        ])->assertSessionHas('error');
        $this->assertSame(0, ProductVariant::count());
        $this->assertSame(30, $combo->fresh()->available());

        // Wraps list in their own tab.
        $this->actingAs($seller)->post('/inventory/products', $this->createPayload([
            'name' => 'Gift Wrap', 'sku' => 'SF-WRAP', 'barcode' => '', 'type' => 'wrap',
            'price' => '120', 'stock_qty' => '0',
        ]))->assertSessionHasNoErrors();
        $this->actingAs($seller)->get('/inventory/products')->assertInertia(fn (Assert $i) => $i->has('wraps', 1));
    }

    // ---------------- copy / delete ----------------

    public function test_copy_twice_keeps_unique_skus_variants_and_recipe_without_the_barcode(): void
    {
        Storage::fake('public');
        [$biz, $seller] = $this->shop();
        $p = $this->makeProduct($biz->id, ['sku' => 'SF-POLO-1', 'barcode' => '8801234567890', 'image' => 'products/polo.jpg']);
        Storage::disk('public')->put('products/polo.jpg', 'x');
        ProductVariant::create(['business_id' => $biz->id, 'product_id' => $p->id, 'name' => 'Size: L', 'sku' => 'SF-POLO-1-L', 'price' => 690, 'stock_qty' => 7]);

        $this->actingAs($seller)->post("/inventory/products/{$p->id}/copy")->assertSessionHas('success');
        $this->actingAs($seller)->post("/inventory/products/{$p->id}/copy")->assertSessionHas('success');

        $skus = Product::where('business_id', $biz->id)->pluck('sku')->all();
        $this->assertSame($skus, array_values(array_unique($skus)));
        $copies = Product::where('id', '!=', $p->id)->get();
        $this->assertCount(2, $copies);
        foreach ($copies as $copy) {
            $this->assertNull($copy->barcode);
            $this->assertSame(1, ProductVariant::where('product_id', $copy->id)->count());
        }
        // Variant SKUs must stay unique per shop too: the import matches a
        // row to a variant BY SKU, so a copied duplicate made the sheet
        // update whichever variant came first.
        $vskus = ProductVariant::where('business_id', $biz->id)->whereNotNull('sku')->pluck('sku')->all();
        $this->assertSame($vskus, array_values(array_unique($vskus)), implode(',', $vskus));

        // Deleting one copy keeps the shared photo for the original.
        $copy = $copies->first();
        ProductVariant::where('product_id', $copy->id)->update(['stock_qty' => 0]);
        $this->actingAs($seller)->delete("/inventory/products/{$copy->id}")->assertSessionHas('success');
        Storage::disk('public')->assertExists('products/polo.jpg');
        $this->assertSame(0, ProductVariant::where('product_id', $copy->id)->count(), 'no orphan variant rows');
    }

    public function test_delete_guards_history_variant_stock_and_combo_use_and_cleans_a_plain_delete(): void
    {
        Storage::fake('public');
        [$biz, $seller] = $this->shop();

        // Note 15: A brand-new product with ONLY its creation opening stock and
        // zero orders/subsequent movements CAN be cleanly deleted along with its opening row.
        $this->actingAs($seller)->post('/inventory/products', $this->createPayload())->assertSessionHasNoErrors();
        $freshProduct = Product::firstOrFail();
        $this->actingAs($seller)->delete("/inventory/products/{$freshProduct->id}")->assertSessionHas('success');
        $this->assertNull($freshProduct->fresh());
        $this->assertSame(0, StockLedger::where('product_id', $freshProduct->id)->count());

        // Real operational stock history (subsequent manual adjust / purchase / order) -> deactivate instead.
        $this->actingAs($seller)->post('/inventory/products', $this->createPayload(['sku' => 'SF-HIST-01']))->assertSessionHasNoErrors();
        $stocked = Product::where('sku', 'SF-HIST-01')->firstOrFail();
        $this->actingAs($seller)->post("/inventory/products/{$stocked->id}/adjust", [
            'delta' => 5, 'reason' => 'Manual Adjustment', 'note' => 'Added lot',
        ])->assertSessionHas('success');
        $this->actingAs($seller)->delete("/inventory/products/{$stocked->id}")->assertSessionHas('error');
        $this->assertNotNull($stocked->fresh());

        // Variant stock with no ledger row of its own must not vanish.
        $variantProduct = $this->makeProduct($biz->id, ['name' => 'Variant Tee', 'sku' => 'SF-VT']);
        ProductVariant::create(['business_id' => $biz->id, 'product_id' => $variantProduct->id, 'name' => 'L', 'stock_qty' => 9]);
        $this->actingAs($seller)->delete("/inventory/products/{$variantProduct->id}")->assertSessionHas('error');
        $this->assertNotNull($variantProduct->fresh());

        // A product a combo recipe uses cannot be pulled out from under it.
        $component = $this->makeProduct($biz->id, ['name' => 'Cap', 'sku' => 'SF-CAP']);
        $combo = $this->makeProduct($biz->id, ['name' => 'Combo', 'sku' => 'SF-CB', 'type' => 'combo']);
        ComboComponent::create(['business_id' => $biz->id, 'combo_product_id' => $combo->id, 'component_product_id' => $component->id, 'qty' => 1]);
        $this->actingAs($seller)->delete("/inventory/products/{$component->id}")->assertSessionHas('error');
        $this->assertNotNull($component->fresh());

        // Deleting the combo itself takes its recipe with it.
        $this->actingAs($seller)->delete("/inventory/products/{$combo->id}")->assertSessionHas('success');
        $this->assertSame(0, ComboComponent::count());

        // Plain delete: row and photo both gone.
        $plain = $this->makeProduct($biz->id, ['name' => 'Plain', 'sku' => 'SF-PL', 'image' => 'products/plain.jpg']);
        Storage::disk('public')->put('products/plain.jpg', 'x');
        $this->actingAs($seller)->delete("/inventory/products/{$plain->id}")->assertSessionHas('success');
        $this->assertNull($plain->fresh());
        Storage::disk('public')->assertMissing('products/plain.jpg');
    }

    // ---------------- categories & brands ----------------

    public function test_categories_and_brands_crud_without_duplicates_or_dangling_children(): void
    {
        [$biz, $seller] = $this->shop();

        $this->actingAs($seller)->post('/inventory/categories', ['name' => 'Panjabi'])->assertSessionHas('success');
        // The product form's inline "add category" can be pressed again
        // with the same name (any case) - one category, never twins the
        // seller then has to guess between.
        $this->actingAs($seller)->post('/inventory/categories', ['name' => 'panjabi '])->assertSessionHas('success');
        $this->assertSame(1, ProductCategory::where('business_id', $biz->id)->count());
        $cat = ProductCategory::firstOrFail();

        $this->actingAs($seller)->post('/inventory/categories', ['name' => 'Eid Panjabi', 'parent_id' => $cat->id])
            ->assertSessionHas('success');
        $child = ProductCategory::where('name', 'Eid Panjabi')->firstOrFail();

        $this->actingAs($seller)->post('/inventory/brands', ['name' => 'Sitara'])->assertSessionHas('success');
        $this->actingAs($seller)->post('/inventory/brands', ['name' => 'SITARA'])->assertSessionHas('success');
        $this->assertSame(1, ProductBrand::count());
        $brand = ProductBrand::firstOrFail();

        $p = $this->makeProduct($biz->id, ['category_id' => $cat->id, 'brand_id' => $brand->id]);
        $this->actingAs($seller)->delete("/inventory/categories/{$cat->id}")->assertSessionHas('success');
        $this->assertNull($p->fresh()->category_id);
        $this->assertNull($child->fresh()->parent_id, 'a child never points at a deleted parent');
        $this->actingAs($seller)->delete("/inventory/brands/{$brand->id}")->assertSessionHas('success');
        $this->assertNull($p->fresh()->brand_id);

        $this->actingAs($seller)->from('/inventory/products')->post('/inventory/categories', ['name' => ''])
            ->assertSessionHasErrors('name');
    }

    // ---------------- tenant isolation ----------------

    public function test_seller_b_cannot_touch_seller_a_products_variants_taxonomy_or_photo(): void
    {
        Storage::fake('public');
        [$a] = $this->shop(name: 'Shop A');
        [$b, $sellerB] = $this->shop(name: 'Shop B');
        $this->makeProduct($b->id, ['name' => 'B own product']);
        $p = $this->makeProduct($a->id, ['name' => 'A Secret Panjabi', 'sku' => 'A-1', 'image' => 'products/a.jpg']);
        Storage::disk('public')->put('products/a.jpg', 'x');
        $v = ProductVariant::create(['business_id' => $a->id, 'product_id' => $p->id, 'name' => 'L', 'stock_qty' => 0]);
        $cat = ProductCategory::create(['business_id' => $a->id, 'name' => 'A Cat']);
        $brand = ProductBrand::create(['business_id' => $a->id, 'name' => 'A Brand']);

        // Not even visible in B's list or export.
        $this->actingAs($sellerB)->get('/inventory/products')->assertInertia(
            fn (Assert $i) => $i->has('products.data', 1)->where('products.data.0.name', 'B own product')
        );
        $csv = $this->actingAs($sellerB)->get('/inventory/products/export?format=csv')->assertOk()->streamedContent();
        $this->assertStringNotContainsString('A Secret Panjabi', $csv);

        $this->actingAs($sellerB)->post("/inventory/products/{$p->id}", $this->editPayload($p, ['price' => '1', 'remove_image' => '1']))->assertForbidden();
        $this->actingAs($sellerB)->delete("/inventory/products/{$p->id}")->assertForbidden();
        $this->actingAs($sellerB)->post("/inventory/products/{$p->id}/copy")->assertForbidden();
        $this->actingAs($sellerB)->post("/inventory/products/{$p->id}/toggle", ['field' => 'is_active'])->assertForbidden();
        $this->actingAs($sellerB)->post("/inventory/products/{$p->id}/variants", ['name' => 'X', 'stock_qty' => 1])->assertForbidden();
        $this->actingAs($sellerB)->patch("/inventory/variants/{$v->id}", ['name' => 'X'])->assertForbidden();
        $this->actingAs($sellerB)->delete("/inventory/variants/{$v->id}")->assertForbidden();
        $this->actingAs($sellerB)->delete("/inventory/categories/{$cat->id}")->assertForbidden();
        $this->actingAs($sellerB)->delete("/inventory/brands/{$brand->id}")->assertForbidden();

        $this->assertEqualsWithDelta(1450, (float) $p->fresh()->price, 0.001);
        Storage::disk('public')->assertExists('products/a.jpg');
        $this->assertSame(1, ProductVariant::count());
    }

    // ---------------- import / export / template ----------------

    public function test_csv_import_creates_updates_skips_bad_rows_and_export_round_trips(): void
    {
        [$biz, $seller] = $this->shop();
        $existing = $this->makeProduct($biz->id, ['name' => 'Old Name', 'sku' => 'SF-001', 'price' => 1000, 'stock_qty' => 0]);

        $csv = "name,sku,price,cost,stock_qty,category,brand,alert_qty,description,image_url,image_name\n"
            ."Cotton Panjabi,SF-001,1450,920,40,Panjabi,Sitara,5,Eid collection,,\n"
            ."Silk Saree,SF-002,3400,2200,18,Saree,,3,Soft silk,,\n"
            .",SF-003,500,300,5,,,,,,\n"
            ."Bad Price,SF-004,-500,300,5,,,,,,\n"
            ."Not A Number,SF-005,abc,300,5,,,,,,\n";
        $file = UploadedFile::fake()->createWithContent('products.csv', $csv);

        $this->actingAs($seller)->post('/inventory/products/import', ['file' => $file])
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1 new') && str_contains($m, '1 updated') && str_contains($m, '3 skipped'));

        $existing->refresh();
        $this->assertSame('Cotton Panjabi', $existing->name);
        $this->assertSame(40, (int) $existing->stock_qty);
        $this->assertSame(2, Product::where('business_id', $biz->id)->count());
        $this->assertSame('Panjabi', ProductCategory::find($existing->category_id)?->name);

        // A variant rides the export as its own row and re-imports onto
        // the variant, not as a duplicate product.
        $v = ProductVariant::create(['business_id' => $biz->id, 'product_id' => $existing->id, 'name' => 'Size: L', 'sku' => 'SF-001-L', 'price' => 1490, 'stock_qty' => 6]);
        $out = $this->actingAs($seller)->get('/inventory/products/export?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('SF-001-L', $out);
        $this->assertStringContainsString('Silk Saree', $out);

        $reimport = "name,sku,price,cost,stock_qty,category,brand,alert_qty,description,image_url,image_name\n"
            ."Cotton Panjabi (Size: L),SF-001-L,1550,,9,,,,,,\n";
        $this->actingAs($seller)->post('/inventory/products/import', [
            'file' => UploadedFile::fake()->createWithContent('v.csv', $reimport),
        ])->assertSessionHas('success');
        $this->assertSame(2, Product::where('business_id', $biz->id)->count());
        $this->assertSame(9, (int) $v->fresh()->stock_qty);
        $this->assertEqualsWithDelta(1550, (float) $v->fresh()->price, 0.001);

        $this->actingAs($seller)->get('/inventory/products/export?format=xlsx')->assertOk();
        $this->actingAs($seller)->get('/inventory/products/template')->assertOk();
        $this->actingAs($seller)->from('/inventory/products')->post('/inventory/products/import', [])
            ->assertSessionHasErrors('file');
    }

    // ---------------- admin: own shop + view-as ----------------

    public function test_admin_works_products_directly_in_his_own_shop_and_points_never_move(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $ownBiz = ShopContext::adminShopId();
        BusinessWallet::updateOrCreate(['business_id' => $ownBiz], ['balance' => 0, 'status' => 'active', 'first_purchase_at' => null]);

        $this->actingAs($admin)->get('/inventory/products')->assertOk();
        $this->actingAs($admin)->get('/inventory/products/create')->assertOk();
        $this->actingAs($admin)->post('/inventory/products', $this->createPayload())->assertSessionHasNoErrors();
        $p = Product::where('business_id', $ownBiz)->firstOrFail();
        $this->actingAs($admin)->post("/inventory/products/{$p->id}", $this->editPayload($p, ['price' => '1500']))
            ->assertSessionHasNoErrors();
        $this->actingAs($admin)->post('/inventory/categories', ['name' => 'Admin Cat'])->assertSessionHas('success');
        $this->actingAs($admin)->post("/inventory/products/{$p->id}/copy")->assertSessionHas('success');
        $this->actingAs($admin)->get('/inventory/products/export?format=csv')->assertOk();

        $this->assertSame(0, (int) BusinessWallet::where('business_id', $ownBiz)->value('balance'));
        $this->assertSame(0, TokenLedger::where('business_id', $ownBiz)->count());
    }

    public function test_admin_in_view_as_has_full_power_on_the_seller_shop_only(): void
    {
        [$biz] = $this->shop(name: 'Sitara Fashion');
        $admin = User::factory()->platformAdmin()->create();
        $ownBiz = ShopContext::adminShopId();

        $this->actingAs($admin)->post(route('platform.viewAs.enter', $biz))->assertRedirect('/dashboard');

        // The create page must name the SHOP IN SCOPE, not the admin.
        $this->actingAs($admin)->get('/inventory/products/create')->assertOk()->assertInertia(
            fn (Assert $i) => $i->where('businessName', 'Sitara Fashion')
        );
        $this->actingAs($admin)->post('/inventory/products', $this->createPayload())->assertSessionHasNoErrors();
        $p = Product::where('business_id', $biz->id)->firstOrFail();
        $this->assertSame(0, Product::where('business_id', $ownBiz)->count());

        $this->actingAs($admin)->post("/inventory/products/{$p->id}", $this->editPayload($p, ['price' => '1600']))
            ->assertSessionHasNoErrors();
        $this->actingAs($admin)->post("/inventory/products/{$p->id}/variants", ['name' => 'Size: L', 'price' => '1650', 'stock_qty' => '4'])
            ->assertSessionHas('success');
        $this->actingAs($admin)->post("/inventory/products/{$p->id}/toggle", ['field' => 'featured']);
        $this->assertTrue((bool) $p->fresh()->featured);
        $this->actingAs($admin)->get('/inventory/products')->assertOk()->assertInertia(
            fn (Assert $i) => $i->has('products.data', 1)
        );
    }

    // ---------------- zero points: the existing view-only rule ----------------

    public function test_zero_points_seller_can_view_products_but_every_write_is_blocked(): void
    {
        [$biz, $seller] = $this->shop(balance: 0);
        $p = $this->makeProduct($biz->id);

        $this->actingAs($seller)->get('/inventory/products')->assertOk();
        $this->actingAs($seller)->get('/inventory/products/create')->assertOk();

        $this->actingAs($seller)->from('/inventory/products')->post('/inventory/products', $this->createPayload())
            ->assertSessionHas('error');
        $this->actingAs($seller)->from('/inventory/products')->post("/inventory/products/{$p->id}/toggle", ['field' => 'is_active'])
            ->assertSessionHas('error');
        $this->actingAs($seller)->from('/inventory/products')->delete("/inventory/products/{$p->id}")
            ->assertSessionHas('error');
        $this->assertSame(1, Product::count());
        $this->assertTrue((bool) $p->fresh()->is_active);
    }

    public function test_guests_cannot_reach_products(): void
    {
        $this->get('/inventory/products')->assertRedirect();
        $this->post('/inventory/products', $this->createPayload())->assertRedirect();
        $this->assertSame(0, Product::count());
    }
}
