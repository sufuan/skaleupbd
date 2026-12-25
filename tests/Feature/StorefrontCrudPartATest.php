<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessWallet;
use App\Models\Product;
use App\Models\Storefront;
use App\Models\StorefrontOnboarding;
use App\Models\StorefrontPage;
use App\Models\User;
use App\Services\StorefrontService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Storefront CRUD gate, PART A (2026-12-20): overview / state /
 * publish / unpublish, wizard + onboarding + published, logo upload,
 * My Pages full lifecycle (list, create, edit, preview, draft,
 * publish, duplicate, pause, resume, restore, delete), every store
 * settings section, setup, availability / subdomain / branding /
 * builder blocks / image upload. Real routes, realistic payloads
 * (the exact shapes the redesign JSX sends), DB read-back after every
 * write, error paths, cross-shop isolation, and the platform admin
 * working in his OWN shop (points stay 0) plus view-as.
 *
 * Part B (connect / integrations / platform admin storefronts /
 * domains / public shop) is deliberately not covered here.
 */
class StorefrontCrudPartATest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function shop(int $balance = 500, bool $paid = true, string $name = 'Real Shop'): array
    {
        $biz = Business::create(['name' => $name, 'public_id' => 's-'.uniqid(), 'status' => 'approved']);
        BusinessWallet::create(['business_id' => $biz->id, 'balance' => $balance,
            'first_purchase_at' => $paid ? now() : null]);
        $user = User::factory()->create(['business_id' => $biz->id, 'is_owner' => true]);

        return [$biz, $user];
    }

    private function addressed(Business $biz, ?string $sub = null): Storefront
    {
        Storefront::updateOrCreate(['business_id' => $biz->id],
            ['subdomain' => $sub ?? 'shop-'.$biz->id, 'status' => 'draft']);

        return app(StorefrontService::class)->ensureFor($biz->id);
    }

    /** The builder frame's design shape (same as StorefrontBuilderWiringTest). */
    private function design(string $hero = 'Asol Shironam', array $over = []): array
    {
        return array_merge([
            'theme' => 'noksha', 'palette' => 'plum', 'font' => 'classic',
            'layout' => ['hero' => 'right', 'cols' => '3'],
            'sections' => [
                ['uid' => 'hero', 'type' => 'hero', 'visible' => true, 'config' => ['scheme' => 'soft', 'spacing' => 'medium', 'layout' => 'right', 'icon' => 'layout', 'title' => '']],
                ['uid' => 'product', 'type' => 'product', 'visible' => true, 'config' => ['title' => '']],
                ['uid' => 'offer', 'type' => 'offer', 'visible' => true, 'config' => ['title' => '']],
                ['uid' => 'about', 'type' => 'about', 'visible' => true, 'config' => ['title' => '']],
                ['uid' => 'contact', 'type' => 'contact', 'visible' => true, 'config' => ['title' => '']],
            ],
            'copy' => ['heroTitle' => $hero, 'heroText' => 'Asol bornona', 'aboutText' => 'Amader porichoy',
                'offerTitle' => 'Asol offer', 'offerText' => 'Shorto', 'deliveryText' => 'Delivery', 'returnText' => 'Return'],
            'productTitle' => 'Amader Product', 'aboutTitle' => 'Amader somporke', 'contactTitle' => 'Likun',
            'footerText' => 'Footer', 'styles' => [], 'icons' => [], 'hidden' => [],
            'setup' => ['phone' => '01711111111', 'whatsapp' => '01811111111', 'deliveryInside' => '70', 'deliveryOutside' => '130'],
        ], $over);
    }

    private function product(Business $biz, string $name = 'Real Kurti'): Product
    {
        return Product::create(['business_id' => $biz->id, 'name' => $name, 'sku' => 'SKU-'.uniqid(),
            'price' => 990, 'stock_qty' => 5, 'is_active' => true]);
    }

    // ------------------------------------------------- overview / state

    public function test_overview_and_state_for_every_seller_state(): void
    {
        [$biz, $user] = $this->shop();
        // Brand new: overview is the door to the wizard, menu never empty.
        $this->actingAs($user)->get('/storefront')->assertRedirect('/storefront/wizard');
        $this->actingAs($user)->getJson('/storefront/state')->assertOk()
            ->assertJson(['hasStore' => false, 'mode' => 'hosted', 'suspended' => false,
                'hasPaid' => true, 'menu' => ['overview', 'wizard'], 'subdomain' => null]);

        // Door 2 chosen, still no store: overview renders (connect case).
        $this->actingAs($user)->postJson('/storefront/onboarding',
            ['step' => 0, 'payload' => ['has_website' => true]])->assertOk();
        $this->actingAs($user)->getJson('/storefront/state')->assertOk()
            ->assertJson(['hasStore' => false, 'mode' => 'connect', 'menu' => ['overview', 'wizard', 'connect']]);
        $this->actingAs($user)->get('/storefront')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Storefront/Overview')->where('state.mode', 'connect'));

        // Hosted store with a product and an extra page: real counts only.
        $sf = $this->addressed($biz);
        $this->product($biz);
        $this->actingAs($user)->post('/storefront/pages', ['name' => 'Eid Offer', 'template' => 'offer']);
        $root = $sf->rootPage();
        $this->actingAs($user)->getJson('/storefront/state')->assertOk()
            ->assertJson(['hasStore' => true, 'menu' => ['overview', 'products', 'pages', 'settings'],
                'subdomain' => 'shop-'.$biz->id]);
        $this->actingAs($user)->get('/storefront')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Storefront/Overview')
                ->where('pageCount', 2)->where('livePageCount', 0)->where('orderCount', 0)
                ->where('viewsTotal', 0)->where('hasAddress', true)
                ->where('rootEditUrl', '/storefront/pages/'.$root->id.'/edit')
                ->where('products.0.name', 'Real Kurti')->where('products.0.stock', 5));

        // Taken down: overview still opens (the seller must see why),
        // the menu shrinks to overview only.
        $sf->update(['status' => 'taken_down']);
        $this->actingAs($user)->getJson('/storefront/state')->assertOk()
            ->assertJson(['suspended' => true, 'menu' => ['overview']]);
        $this->actingAs($user)->get('/storefront')->assertOk()
            ->assertInertia(fn ($p) => $p->where('sf.status', 'taken_down'));
    }

    public function test_store_publish_unpublish_and_every_refusal(): void
    {
        // Unpaid (manual grant is not a purchase): address lock refuses.
        [$unpaidBiz, $unpaid] = $this->shop(5000, paid: false);
        $this->actingAs($unpaid)->post('/storefront/publish')->assertSessionHas('error');
        $this->assertSame('draft', Storefront::where('business_id', $unpaidBiz->id)->first()->status);

        // Paid but no address yet.
        [$biz, $user] = $this->shop();
        $this->actingAs($user)->post('/storefront/publish')->assertSessionHas('error');

        // Address + a root page that was NEVER published: the public
        // home would render "unavailable", so "now live" would be a
        // lie. The default legacy blocks ensureFor() seeds must not
        // defeat the empty-page gate.
        $sf = $this->addressed($biz);
        $this->assertNotEmpty($sf->blocks); // the seeded defaults that used to defeat it
        $this->actingAs($user)->post('/storefront/publish')->assertSessionHas('error');
        $this->assertSame('draft', $sf->fresh()->status);

        // Publish the root page for real, then the store.
        $root = $sf->rootPage();
        $this->actingAs($user)->post('/storefront/pages/'.$root->id.'/publish')->assertSessionHas('success');
        $this->actingAs($user)->post('/storefront/publish')->assertSessionHas('success');
        $sf->refresh();
        $this->assertSame('published', $sf->status);
        $this->assertNotNull($sf->published_at);
        $this->assertNull($sf->unpublished_reason);

        $this->actingAs($user)->post('/storefront/unpublish')->assertSessionHas('success');
        $sf->refresh();
        $this->assertSame('draft', $sf->status);
        $this->assertSame('seller', $sf->unpublished_reason);
        // The page itself stays live-status; re-publishing the store works.
        $this->assertSame('live', $root->fresh()->status);
        $this->actingAs($user)->post('/storefront/publish')->assertSessionHas('success');
        $this->assertSame('published', $sf->fresh()->status);

        // A platform takedown is NOT the seller's to undo - neither by
        // publishing straight over it, nor by unpublishing it back to
        // draft and then publishing. The UI hides the button; the
        // backend must hold the same line on a direct POST.
        $sf->update(['status' => 'taken_down']);
        $this->actingAs($user)->post('/storefront/publish')->assertSessionHas('error');
        $this->assertSame('taken_down', $sf->fresh()->status);
        $this->actingAs($user)->post('/storefront/unpublish')->assertSessionHas('error');
        $this->assertSame('taken_down', $sf->fresh()->status);
    }

    // ------------------------------------------------- wizard / onboarding

    public function test_onboarding_autosave_merges_bounds_and_mode(): void
    {
        [$biz, $user] = $this->shop();
        $this->actingAs($user)->get('/storefront/wizard')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Storefront/Wizard')
                ->where('shopName', 'Real Shop')->where('onboarding.step', 0));

        foreach ([0, 1, 2, 3, 4, 5, 6, 7] as $step) {
            $this->actingAs($user)->postJson('/storefront/onboarding',
                ['step' => $step, 'payload' => ['field'.$step => 'value'.$step]])
                ->assertOk()->assertJson(['ok' => true, 'step' => $step]);
        }
        // Back never loses data: earlier fields survive later saves.
        $ob = StorefrontOnboarding::where('business_id', $biz->id)->firstOrFail();
        $this->assertSame(7, (int) $ob->step);
        $this->assertSame('value0', $ob->payload['field0']);
        $this->assertSame('value7', $ob->payload['field7']);

        $this->actingAs($user)->postJson('/storefront/onboarding',
            ['step' => 7, 'payload' => ['design' => $this->design(), 'slug' => 'real-shop-x', 'name' => 'Real Shop']])->assertOk();
        $this->actingAs($user)->get('/storefront/wizard')->assertOk()
            ->assertInertia(fn ($p) => $p->where('onboarding.payload.slug', 'real-shop-x')
                ->where('onboarding.payload.design.theme', 'noksha'));

        // Door choice flips the mode both ways.
        $this->actingAs($user)->postJson('/storefront/onboarding', ['step' => 0, 'payload' => ['has_website' => true]])->assertOk();
        $this->assertSame('connect', Storefront::where('business_id', $biz->id)->first()->settings['mode']);
        $this->actingAs($user)->postJson('/storefront/onboarding', ['step' => 0, 'payload' => ['has_website' => false]])->assertOk();
        $this->assertSame('hosted', Storefront::where('business_id', $biz->id)->first()->settings['mode']);

        // Bounds + shape.
        $this->actingAs($user)->postJson('/storefront/onboarding', ['step' => 8, 'payload' => []])->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/onboarding', ['step' => -1, 'payload' => []])->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/onboarding', ['payload' => []])->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/onboarding', ['step' => 2])->assertOk(); // payload optional
    }

    public function test_wizard_publish_refusals_leave_no_trace(): void
    {
        [$otherBiz] = $this->shop(name: 'Other Shop');
        $this->addressed($otherBiz, 'taken-name');
        [$biz, $user] = $this->shop();
        $base = ['template' => 'noksha', 'name' => 'Real Shop', 'color' => '#5b314d', 'slug' => 'free-name-'.$biz->id];

        $refused = function (array $payload) use ($user, $biz) {
            $this->actingAs($user)->post('/storefront/wizard/publish', $payload)->assertSessionHas('error');
            $sf = Storefront::where('business_id', $biz->id)->first();
            $this->assertEmpty($sf?->subdomain, 'a refused wizard publish must not claim an address');
            $this->assertSame(0, StorefrontPage::where('business_id', $biz->id)->count());
        };
        $refused(array_merge($base, ['slug' => 'taken-name']));            // another shop's link
        $refused(array_merge($base, ['slug' => 'bkash']));                 // reserved / brand slug
        $refused(array_merge($base, ['slug' => 'ab']));                    // too short
        $refused(array_merge($base, ['slug' => 'Bad Slug!']));             // invalid characters
        $refused(array_merge($base, ['name' => 'Bkash Official Shop']));   // brand impersonation
        $refused(array_merge($base, ['name' => str_repeat('A', 41)]));     // over the 40-char store name
        $refused(array_merge($base, ['design' => $this->design('X', [
            'sections' => [['uid' => 'h', 'type' => 'hero', 'visible' => false, 'config' => []]]])])); // nothing visible

        // Validation-level refusals.
        $this->actingAs($user)->post('/storefront/wizard/publish', array_merge($base, ['template' => 'invented']))
            ->assertSessionHasErrors('template');
        $this->actingAs($user)->post('/storefront/wizard/publish', array_merge($base, ['color' => 'plum']))
            ->assertSessionHasErrors('color');
        $this->actingAs($user)->post('/storefront/wizard/publish', ['template' => 'noksha'])
            ->assertSessionHasErrors(['name', 'color', 'slug']);

        // Unpaid: Rule 2, even with a big manual grant.
        [$unpaidBiz, $unpaid] = $this->shop(5000, paid: false);
        $this->actingAs($unpaid)->post('/storefront/wizard/publish',
            array_merge($base, ['slug' => 'unpaid-'.$unpaidBiz->id]))->assertSessionHas('error');
        $this->assertEmpty(Storefront::where('business_id', $unpaidBiz->id)->first()?->subdomain);
    }

    public function test_wizard_publish_success_published_page_and_immutable_link(): void
    {
        [$biz, $user] = $this->shop();
        $this->product($biz);
        // A logo uploaded in the wizard first (the real order of events).
        $logo = $this->actingAs($user)->postJson('/storefront/logo',
            ['logo' => UploadedFile::fake()->image('logo.png', 600, 400)])->assertOk()->json('path');
        $this->actingAs($user)->postJson('/storefront/onboarding',
            ['step' => 7, 'payload' => ['design' => $this->design()]])->assertOk();

        $this->actingAs($user)->post('/storefront/wizard/publish', [
            'template' => 'noksha', 'name' => 'Real Shop', 'color' => '#5b314d',
            'slug' => 'Real-Shop-'.$biz->id, 'design' => $this->design(), 'logo' => $logo,
        ])->assertRedirect('/storefront/published');

        $sf = Storefront::where('business_id', $biz->id)->firstOrFail();
        $this->assertSame('real-shop-'.$biz->id, $sf->subdomain); // lowercased
        $this->assertSame('published', $sf->status);
        $this->assertSame('Real Shop', $sf->branding['display_name']);
        $this->assertSame($logo, $sf->branding['logo']);
        $this->assertSame(70.0, $sf->deliveryInside()); // builder setup is real store data
        $this->assertSame('01711111111', $sf->branding['contact_phone']);
        $this->assertSame(0, StorefrontOnboarding::where('business_id', $biz->id)->count());
        $root = $sf->rootPage();
        $this->assertSame('live', $root->status);
        $this->assertSame($root->draft_blocks, $root->published_blocks);

        $this->actingAs($user)->get('/storefront/published')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Storefront/Published')
                ->where('rootEditUrl', '/storefront/pages/'.$root->id.'/edit')
                ->where('design.theme', 'noksha')->where('products.0.name', 'Real Kurti'));
        // Owner rule 2026-12-20: a seller whose store exists never
        // sees the wizard again - Edit Store instead.
        $this->actingAs($user)->get('/storefront/wizard')->assertRedirect('/storefront/edit');
        $this->actingAs($user)->post('/storefront/wizard/publish', [
            'template' => 'store', 'name' => 'Second Shop', 'color' => '#411550', 'slug' => 'second-'.$biz->id,
        ])->assertSessionHas('error');
        $this->assertSame('real-shop-'.$biz->id, $sf->fresh()->subdomain);
        $this->assertSame(1, $sf->pages()->count());
    }

    public function test_wizard_publish_without_design_and_foreign_logo_ignored(): void
    {
        [$otherBiz, $other] = $this->shop(name: 'Other Shop');
        $foreign = $this->actingAs($other)->postJson('/storefront/logo',
            ['logo' => UploadedFile::fake()->image('other.png', 300, 300)])->assertOk()->json('path');

        [$biz, $user] = $this->shop();
        $this->actingAs($user)->post('/storefront/wizard/publish', [
            'template' => 'offer', 'name' => 'Plain Shop', 'color' => '#ffffff',
            'slug' => 'plain-'.$biz->id, 'logo' => $foreign,
        ])->assertRedirect('/storefront/published');
        $sf = Storefront::where('business_id', $biz->id)->firstOrFail();
        // Another shop's stored file is never adopted as this shop's logo
        // (a later logo swap would otherwise delete the other shop's file).
        $this->assertNotSame($foreign, $sf->branding['logo'] ?? null);
        Storage::disk('public')->assertExists($foreign);
        $this->assertNotSame('#ffffff', $sf->branding['theme_color']); // contrast guard
        $this->assertSame('offer', $sf->rootPage()->template);
        $this->assertNotEmpty($sf->rootPage()->published_blocks['blocks']);
    }

    // ------------------------------------------------- uploads

    public function test_logo_and_image_uploads_real_files_and_refusals(): void
    {
        [$biz, $user] = $this->shop();
        $sf = $this->addressed($biz);

        // A phone photo logo well over 1 MB: the server re-encodes it to
        // a 256px WebP anyway, and the branding endpoint already allows
        // 5 MB - the wizard/settings logo must not refuse it.
        $res = $this->actingAs($user)->postJson('/storefront/logo',
            ['logo' => UploadedFile::fake()->image('phone-logo.jpg', 2400, 1600)->size(3072)])->assertOk();
        $path = $res->json('path');
        $this->assertStringStartsWith('storefront/'.$biz->id.'/', $path);
        $this->assertStringEndsWith('.webp', $path);
        $this->assertSame('/storage/'.$path, $res->json('url'));
        Storage::disk('public')->assertExists($path);
        $this->assertSame($path, $sf->fresh()->branding['logo']);
        [$w] = getimagesize(Storage::disk('public')->path($path));
        $this->assertLessThanOrEqual(256, $w);

        // Swapping the logo deletes the replaced own file, keeps the new.
        $new = $this->actingAs($user)->postJson('/storefront/logo',
            ['logo' => UploadedFile::fake()->image('logo2.png', 400, 400)])->assertOk()->json('path');
        Storage::disk('public')->assertMissing($path);
        Storage::disk('public')->assertExists($new);
        $this->assertSame($new, $sf->fresh()->branding['logo']);

        // Builder image upload.
        $img = $this->actingAs($user)->postJson('/storefront/images',
            ['image' => UploadedFile::fake()->image('hero.jpg', 1800, 900)])->assertOk();
        Storage::disk('public')->assertExists($img->json('path'));
        $this->assertStringStartsWith('storefront/'.$biz->id.'/', $img->json('path'));

        // Refusals: not an image, missing file, wrong field.
        $this->actingAs($user)->postJson('/storefront/logo',
            ['logo' => UploadedFile::fake()->create('shell.php', 10, 'application/x-php')])->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/images',
            ['image' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain')])->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/logo', [])->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/images', [])->assertUnprocessable();
        $this->assertSame($new, $sf->fresh()->branding['logo']); // refusals changed nothing
    }

    // ------------------------------------------------- my pages lifecycle

    public function test_pages_create_slugs_list_and_refusals(): void
    {
        [$biz, $user] = $this->shop();
        $sf = $this->addressed($biz);

        foreach (StorefrontService::TEMPLATES as $tpl) {
            $this->actingAs($user)->post('/storefront/pages', ['name' => 'Page '.$tpl, 'template' => $tpl])
                ->assertRedirect()->assertSessionHas('success');
        }
        // Same name three times: system slugs stay unique inside the store.
        foreach (range(1, 3) as $i) {
            $this->actingAs($user)->post('/storefront/pages', ['name' => 'Eid Offer', 'template' => 'offer']);
        }
        $this->assertSame(['eid-offer', 'eid-offer-2', 'eid-offer-3'],
            $sf->pages()->where('name', 'Eid Offer')->orderBy('id')->pluck('slug')->all());
        // A Bangla name transliterates to a reachable slug; a name with
        // nothing slugifiable in it falls back to the page id.
        $this->actingAs($user)->post('/storefront/pages', ['name' => 'ঈদ অফার', 'template' => 'store']);
        $bangla = $sf->pages()->where('name', 'ঈদ অফার')->firstOrFail();
        $this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9-]*$/', $bangla->slug);
        $this->actingAs($user)->post('/storefront/pages', ['name' => '!!!', 'template' => 'store']);
        $symbols = $sf->pages()->where('name', '!!!')->firstOrFail();
        $this->assertSame('page-'.$symbols->id, $symbols->slug);
        // "Report" is the public shop's own /report route: a page with
        // that exact slug could never be reached, so it is suffixed.
        $this->actingAs($user)->post('/storefront/pages', ['name' => 'Report', 'template' => 'store']);
        $this->assertNotSame('report', $sf->pages()->where('name', 'Report')->firstOrFail()->slug);
        // Trimmed name, draft status, nothing published yet.
        $this->actingAs($user)->post('/storefront/pages', ['name' => '  Winter Sale  ', 'template' => 'focus']);
        $winter = $sf->pages()->where('name', 'Winter Sale')->firstOrFail();
        $this->assertSame('draft', $winter->status);
        $this->assertNull($winter->published_blocks);
        $this->assertSame($biz->id, (int) $winter->business_id);

        $this->actingAs($user)->get('/storefront/pages')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Storefront/Pages')
                ->has('pages', 1 + count(StorefrontService::TEMPLATES) + 7)
                ->where('pages.0.isRoot', true));

        // A 60-char name (the max) still duplicates without truncation errors.
        $long = trim(str_repeat('Long Page Name ', 4)).'X'; // exactly 60
        $this->actingAs($user)->post('/storefront/pages', ['name' => $long, 'template' => 'store'])
            ->assertSessionHas('success');
        $longPage = $sf->pages()->where('name', $long)->firstOrFail();
        $this->actingAs($user)->post('/storefront/pages/'.$longPage->id.'/duplicate')->assertSessionHas('success');

        $before = $sf->pages()->count();
        $this->actingAs($user)->post('/storefront/pages', ['name' => 'X', 'template' => 'store'])->assertSessionHasErrors('name');
        $this->actingAs($user)->post('/storefront/pages', ['name' => str_repeat('A', 61), 'template' => 'store'])->assertSessionHasErrors('name');
        $this->actingAs($user)->post('/storefront/pages', ['name' => 'Fine Name', 'template' => 'invented'])->assertSessionHasErrors('template');
        $this->actingAs($user)->post('/storefront/pages', [])->assertSessionHasErrors(['name', 'template']);
        $this->assertSame($before, $sf->pages()->count());
    }

    public function test_page_edit_preview_draft_publish_versions_restore(): void
    {
        [$biz, $user] = $this->shop();
        $sf = $this->addressed($biz);
        $own = $this->product($biz);
        $this->actingAs($user)->post('/storefront/pages', ['name' => 'Eid Offer', 'template' => 'offer']);
        $page = $sf->pages()->where('name', 'Eid Offer')->firstOrFail();

        $this->actingAs($user)->get('/storefront/pages/'.$page->id.'/edit')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Storefront/Editor')
                ->where('page.id', $page->id)->where('page.status', 'draft')
                ->where('previewUrl', '/storefront/pages/'.$page->id.'/preview')
                ->where('products.0.name', 'Real Kurti')->has('page.versions', 0));

        // Draft as the editor sends it (builder design) + setup read-back.
        $this->actingAs($user)->postJson('/storefront/pages/'.$page->id.'/draft',
            ['design' => $this->design('Eid Hero One')])->assertOk()->assertJson(['ok' => true]);
        $page->refresh();
        $this->assertSame('noksha', $page->template);
        $this->assertSame('Eid Hero One', $page->draft_blocks['design']['copy']['heroTitle']);
        $this->assertNull($page->published_blocks); // a draft save never goes live
        $this->assertSame(70.0, $sf->fresh()->deliveryInside());
        $this->assertSame('01811111111', $sf->fresh()->branding['whatsapp']);

        // Draft as raw v2 blocks (the editor fallback), sanitised.
        $this->actingAs($user)->postJson('/storefront/pages/'.$page->id.'/draft', ['blocks' => [
            'version' => 2, 'theme' => 'focus', 'blocks' => [
                ['id' => 'h', 'type' => 'hero', 'props' => ['title' => '<script>x</script>Blocks Hero', 'subtitle' => 'Sub', 'hidden' => false]],
                ['id' => 'p', 'type' => 'products', 'props' => ['product_ids' => [$own->id], 'title' => 'Picks']],
                ['id' => 'c', 'type' => 'countdown', 'props' => ['ends_at' => now()->addDays(3)->format('Y-m-d H:i:s'), 'hidden' => false]],
                ['id' => 'f', 'type' => 'faq', 'props' => ['items' => [['q' => 'Delivery?', 'a' => '2 days']], 'hidden' => false]],
                ['id' => 'z', 'type' => 'invented', 'props' => ['title' => 'gone']],
                ['id' => 'o', 'type' => 'order_form', 'props' => ['product_id' => $own->id, 'title' => 'Order']],
            ]]])->assertOk();
        $page->refresh();
        $this->assertSame(['hero', 'products', 'countdown', 'faq', 'order_form'],
            array_column($page->draft_blocks['blocks'], 'type'));
        $this->assertStringNotContainsString('<script>', $page->draft_blocks['blocks'][0]['props']['title']);

        // Preview renders the DRAFT through the public renderer + bridge.
        $html = $this->actingAs($user)->get('/storefront/pages/'.$page->id.'/preview')
            ->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->getContent();
        $this->assertStringContainsString('Blocks Hero', $html);
        $this->assertStringContainsString('Real Kurti', $html);
        $this->assertStringContainsString('sfSelect', $html);

        // Empty / catastrophic drafts never touch the page.
        $keep = $page->fresh()->draft_blocks;
        $this->actingAs($user)->postJson('/storefront/pages/'.$page->id.'/draft', [])->assertUnprocessable();
        $this->actingAs($user)->postJson('/storefront/pages/'.$page->id.'/draft',
            ['blocks' => ['version' => 2, 'blocks' => []]])->assertUnprocessable();
        $this->assertSame($keep, $page->fresh()->draft_blocks);

        // Publish with design + colour in one press (the editor's shape).
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/publish',
            ['design' => $this->design('Live Hero'), 'color' => '#1B4332'])->assertSessionHas('success');
        $page->refresh();
        $this->assertSame('live', $page->status);
        $this->assertNotNull($page->published_at);
        $this->assertSame('Live Hero', $page->published_blocks['design']['copy']['heroTitle']);
        $this->assertSame('#1b4332', $sf->fresh()->branding['theme_color']);

        // A catastrophic design on publish changes neither draft nor live.
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/publish', ['design' => $this->design('No', [
            'sections' => [['uid' => 'h', 'type' => 'hero', 'visible' => false, 'config' => []]]])])->assertSessionHas('error');
        $this->assertSame('Live Hero', $page->fresh()->published_blocks['design']['copy']['heroTitle']);

        // Versions: each later publish snapshots the previous live, cap 5.
        foreach (range(2, 8) as $i) {
            $this->actingAs($user)->postJson('/storefront/pages/'.$page->id.'/draft',
                ['design' => $this->design('Hero V'.$i)])->assertOk();
            $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/publish')->assertSessionHas('success');
        }
        $this->assertSame(5, $page->versions()->count());
        $this->assertSame('Hero V8', $page->fresh()->published_blocks['design']['copy']['heroTitle']);

        // Restore lands in the DRAFT only; live + status untouched.
        $oldest = $page->versions()->orderBy('id')->first();
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/restore/'.$oldest->id)
            ->assertSessionHas('success');
        $page->refresh();
        $this->assertSame($oldest->blocks, $page->draft_blocks);
        $this->assertSame('Hero V8', $page->published_blocks['design']['copy']['heroTitle']);
        $this->assertSame('live', $page->status);
        $this->assertTrue($page->hasUnpublishedChanges());
        // A version id that is not this page's is a 404, never a restore.
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/restore/999999')->assertNotFound();
    }

    public function test_page_duplicate_pause_resume_delete(): void
    {
        [$biz, $user] = $this->shop();
        $sf = $this->addressed($biz);
        $root = $sf->rootPage();
        $this->actingAs($user)->post('/storefront/pages', ['name' => 'About Us', 'template' => 'store']);
        $page = $sf->pages()->where('name', 'About Us')->firstOrFail();
        $this->actingAs($user)->postJson('/storefront/pages/'.$page->id.'/draft',
            ['design' => $this->design('About Hero')])->assertOk();
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/publish')->assertSessionHas('success');

        // Duplicate: draft copy of the draft, suffixed slug, never live.
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/duplicate')->assertSessionHas('success');
        $copy = $sf->pages()->where('name', 'About Us (copy)')->firstOrFail();
        $this->assertSame('about-us-2', $copy->slug);
        $this->assertSame('draft', $copy->status);
        $this->assertNull($copy->published_blocks);
        $this->assertSame('About Hero', $copy->draft_blocks['design']['copy']['heroTitle']);
        // Duplicating the root makes a normal slugged draft, root intact.
        $this->actingAs($user)->post('/storefront/pages/'.$root->id.'/duplicate')->assertSessionHas('success');
        $this->assertSame(1, $sf->pages()->whereNull('slug')->count());

        // Pause / resume a live page for real.
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/pause')->assertSessionHas('success');
        $this->assertSame('paused', $page->fresh()->status);
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/resume')->assertSessionHas('success');
        $this->assertSame('live', $page->fresh()->status);
        // Publishing a paused page updates the live copy AND brings it back live immediately.
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/pause')->assertSessionHas('success');
        $this->assertSame('paused', $page->fresh()->status);
        $this->actingAs($user)->postJson('/storefront/pages/'.$page->id.'/draft',
            ['design' => $this->design('Paused Edit')])->assertOk();
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/publish')->assertSessionHas('success');
        $this->assertSame('live', $page->fresh()->status);
        $this->assertSame('Paused Edit', $page->fresh()->published_blocks['design']['copy']['heroTitle']);

        // The My Pages list shows Pause on draft rows too: pressing it
        // must say so honestly, never flash "Page paused" over a page
        // that stayed draft (same for resuming what is not paused).
        $this->actingAs($user)->post('/storefront/pages/'.$copy->id.'/pause')->assertSessionHas('error');
        $this->assertSame('draft', $copy->fresh()->status);
        $this->actingAs($user)->post('/storefront/pages/'.$copy->id.'/resume')->assertSessionHas('error');
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/resume')->assertSessionHas('error');
        $this->assertSame('live', $page->fresh()->status);

        // Root can never be deleted; an extra page soft-deletes and 404s.
        $this->actingAs($user)->delete('/storefront/pages/'.$root->id)->assertSessionHas('error');
        $this->assertNotNull($sf->fresh()->rootPage());
        $this->actingAs($user)->delete('/storefront/pages/'.$copy->id)->assertSessionHas('success');
        $this->assertSoftDeleted('storefront_pages', ['id' => $copy->id]);
        $this->actingAs($user)->get('/storefront/pages/'.$copy->id.'/edit')->assertNotFound();
        // Its slug stays claimed (unique index covers trashed rows), so
        // re-duplicating steps past it instead of crashing.
        $this->actingAs($user)->post('/storefront/pages/'.$page->id.'/duplicate')->assertSessionHas('success');
        $this->assertSame('about-us-3',
            $sf->pages()->where('name', 'About Us (copy)')->firstOrFail()->slug);
    }

    public function test_legacy_page_opens_in_editor_as_v2(): void
    {
        [$biz, $user] = $this->shop();
        $sf = $this->addressed($biz);
        $root = $sf->rootPage();
        $root->update(['draft_blocks' => [
            ['id' => 'a', 'type' => 'hero', 'data' => ['title' => 'Legacy Hero', 'subtitle' => 'Old']],
            ['id' => 'b', 'type' => 'product_grid', 'data' => ['title' => 'All']],
            ['id' => 'c', 'type' => 'legal', 'data' => ['kind' => 'terms', 'title' => 'Terms', 'text' => '<p>x</p>']],
        ]]);
        $this->actingAs($user)->get('/storefront/pages/'.$root->id.'/edit')->assertOk()
            ->assertInertia(fn ($p) => $p->where('page.draft.version', 2));
        $draft = $root->fresh()->draft_blocks;
        $this->assertSame('Legacy Hero', $draft['blocks'][0]['props']['title']);
        $this->assertContains('order_form', array_column($draft['blocks'], 'type'));
    }

    // ------------------------------------------------- settings, all sections

    public function test_settings_every_section_persists_and_reads_back(): void
    {
        [$biz, $user] = $this->shop();
        $sf = $this->addressed($biz);
        $this->actingAs($user)->get('/storefront/settings')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Storefront/Settings')
                ->has('identity')->has('contact')->has('tracking')->has('charges')
                ->has('domains', 0)->has('reports', 0)->where('tracking.capi_token_set', false));

        $logo = $this->actingAs($user)->postJson('/storefront/logo',
            ['logo' => UploadedFile::fake()->image('logo.png', 400, 400)])->assertOk()->json('path');

        // Identity (white is darkened until white text passes AA).
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'identity',
            'display_name' => '  Renamed Shop  ', 'theme_color' => '#ffffff'])->assertSessionHas('success');
        $sf->refresh();
        $this->assertSame('Renamed Shop', $sf->branding['display_name']);
        $this->assertNotSame('#ffffff', $sf->branding['theme_color']);
        $this->assertSame($logo, $sf->branding['logo']); // no logo field = logo kept
        // Brand impersonation + shape refusals change nothing.
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'identity',
            'display_name' => 'Daraz Official', 'theme_color' => '#411550'])->assertSessionHas('error');
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'identity',
            'display_name' => 'X', 'theme_color' => '#411550'])->assertSessionHasErrors('display_name');
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'identity',
            'display_name' => 'Fine Shop', 'theme_color' => 'plum'])->assertSessionHasErrors('theme_color');
        $this->assertSame('Renamed Shop', $sf->fresh()->branding['display_name']);

        // Contact: every field.
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'contact',
            'phone' => '01722222222', 'whatsapp' => '01822222222',
            'facebook' => 'https://facebook.com/renamedshop', 'address' => 'Baburhat, Narsingdi',
            'return_policy' => '48 ghontay janale replace', 'footer_text' => 'Dhonnobad',
        ])->assertSessionHas('success');
        $b = $sf->fresh()->branding;
        $this->assertSame('01722222222', $b['contact_phone']);
        $this->assertSame('01822222222', $b['whatsapp']);
        $this->assertSame('https://facebook.com/renamedshop', $b['facebook']);
        $this->assertSame('Baburhat, Narsingdi', $b['address']);
        $this->assertSame('48 ghontay janale replace', $b['return_policy']);
        $this->assertSame('Dhonnobad', $b['footer_text']);

        // Delivery, plus the ordering alias, plus bounds.
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'delivery',
            'delivery_inside' => 80, 'delivery_outside' => 150])->assertSessionHas('success');
        $this->assertSame(80.0, $sf->fresh()->deliveryInside());
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'ordering',
            'delivery_inside' => 0, 'delivery_outside' => 120])->assertSessionHas('success');
        $this->assertSame(0.0, $sf->fresh()->deliveryInside()); // free delivery is real
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'delivery',
            'delivery_inside' => -5, 'delivery_outside' => 120])->assertSessionHasErrors('delivery_inside');
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'delivery',
            'delivery_inside' => 'free', 'delivery_outside' => 120])->assertSessionHasErrors('delivery_inside');
        $this->assertSame(120.0, $sf->fresh()->deliveryOutside());

        // Tracking: the CAPI token is encrypted at rest, never sent back,
        // and a blank re-save keeps the stored one.
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'tracking',
            'pixel_id' => '1234567890', 'ga4_id' => 'G-ABC123', 'capi_token' => 'dummy-capi-value-1',
        ])->assertSessionHas('success');
        $enc = $sf->fresh()->branding['capi_token_enc'];
        $this->assertNotSame('dummy-capi-value-1', $enc);
        $this->assertSame('dummy-capi-value-1', Crypt::decryptString($enc));
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'tracking',
            'pixel_id' => '1234567890', 'ga4_id' => 'G-ABC123', 'capi_token' => '',
        ])->assertSessionHas('success');
        $this->assertSame($enc, $sf->fresh()->branding['capi_token_enc']);

        $this->actingAs($user)->post('/storefront/settings', ['section' => 'invented'])->assertSessionHas('error');
        $this->actingAs($user)->post('/storefront/settings', [])->assertSessionHas('error');

        // Full read-back through the page itself; the token is not in it.
        $res = $this->actingAs($user)->get('/storefront/settings')->assertOk()
            ->assertInertia(fn ($p) => $p->where('identity.display_name', 'Renamed Shop')
                ->where('identity.logoUrl', '/storage/'.$logo)
                ->where('contact.phone', '01722222222')->where('contact.address', 'Baburhat, Narsingdi')
                ->where('tracking.pixel_id', '1234567890')->where('tracking.ga4_id', 'G-ABC123')
                ->where('tracking.capi_token_set', true)
                ->where('charges.delivery_outside', 120));
        $this->assertStringNotContainsString('dummy-capi-value-1', $res->getContent());

        // Removing the logo removes the stored file too, not just the row.
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'identity',
            'display_name' => 'Renamed Shop', 'theme_color' => '#411550', 'remove_logo' => true,
        ])->assertSessionHas('success');
        $this->assertNull($sf->fresh()->branding['logo']);
        Storage::disk('public')->assertMissing($logo);
    }

    // ------------------------------------------------- setup / address / legacy posts

    public function test_setup_page_for_new_finished_and_admin(): void
    {
        [$biz, $user] = $this->shop();
        $this->actingAs($user)->get('/storefront/setup')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Storefront/Setup')
                ->where('shopName', 'Real Shop')->where('businessPublicId', $biz->public_id)
                ->has('apiEndpoint')->has('callCenter')->has('domains', 0));
        $this->addressed($biz);
        $this->actingAs($user)->get('/storefront/setup')->assertOk(); // finished seller returns here

        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin)->get('/storefront/setup')->assertOk()
            ->assertInertia(fn ($p) => $p->where('businessPublicId', ShopContext::ADMIN_SHOP));
    }

    public function test_availability_and_subdomain_claim(): void
    {
        [$otherBiz] = $this->shop(name: 'Other Shop');
        $this->addressed($otherBiz, 'taken-name');
        [$biz, $user] = $this->shop();

        $check = fn (string $slug) => $this->actingAs($user)
            ->getJson('/storefront/availability?slug='.urlencode($slug))->assertOk();
        $check('free-name')->assertJson(['state' => 'available', 'slug' => 'free-name']);
        $check('FREE-Name')->assertJson(['state' => 'available', 'slug' => 'free-name']);
        $check('taken-name')->assertJson(['state' => 'taken']);
        $check('admin')->assertJson(['state' => 'blocked']);
        $check('bkash')->assertJson(['state' => 'blocked']);
        $check('ab')->assertJson(['state' => 'invalid']);
        $check('-bad-start')->assertJson(['state' => 'invalid']);
        $check('has space')->assertJson(['state' => 'invalid']);
        $check(str_repeat('a', 31))->assertJson(['state' => 'invalid']);
        $check('')->assertJson(['state' => 'invalid']);

        // Unpaid cannot claim, even a free name.
        [$unpaidBiz, $unpaid] = $this->shop(5000, paid: false);
        $this->actingAs($unpaid)->post('/storefront/subdomain', ['subdomain' => 'unpaid-name'])
            ->assertSessionHas('error');
        $this->assertEmpty(Storefront::where('business_id', $unpaidBiz->id)->first()?->subdomain);

        foreach (['taken-name', 'bkash', 'ab', 'Bad Slug!'] as $bad) {
            $this->actingAs($user)->post('/storefront/subdomain', ['subdomain' => $bad])->assertSessionHas('error');
        }
        $this->actingAs($user)->post('/storefront/subdomain', [])->assertSessionHasErrors('subdomain');
        $this->assertEmpty(Storefront::where('business_id', $biz->id)->first()?->subdomain);

        $this->actingAs($user)->post('/storefront/subdomain', ['subdomain' => '  My-Real-Shop  '])
            ->assertSessionHas('success');
        $sf = Storefront::where('business_id', $biz->id)->firstOrFail();
        $this->assertSame('my-real-shop', $sf->subdomain);
        // Own name still reads available to himself, taken to everyone else.
        $check('my-real-shop')->assertJson(['state' => 'available']);
        // One subdomain, chosen once.
        $this->actingAs($user)->post('/storefront/subdomain', ['subdomain' => 'another-name'])
            ->assertSessionHas('error');
        $this->assertSame('my-real-shop', $sf->fresh()->subdomain);
        // The address brings its root page with it on the next visit.
        $this->actingAs($user)->get('/storefront/pages')->assertOk()
            ->assertInertia(fn ($p) => $p->has('pages', 1)->where('pages.0.isRoot', true));

        // Legacy GET doors land on the merged screens, never 404.
        $this->actingAs($user)->get('/storefront/subdomain')->assertRedirect('/storefront/settings');
        $this->actingAs($user)->get('/storefront/branding')->assertRedirect('/storefront/settings');
        $this->actingAs($user)->get('/storefront/builder')->assertRedirect('/storefront/pages');
    }

    public function test_branding_post_full_payload_and_name_guard(): void
    {
        [$biz, $user] = $this->shop();
        $sf = $this->addressed($biz);
        $payload = ['display_name' => 'Branded Shop', 'theme_color' => '#1E3A5F',
            'pixel_id' => '987654321', 'ga4_id' => 'G-XYZ', 'footer_text' => 'Footer line',
            'capi_token' => 'dummy-capi-value-2', 'delivery_inside' => 65, 'delivery_outside' => 125];

        $this->actingAs($user)->post('/storefront/branding',
            $payload + ['logo' => UploadedFile::fake()->image('brand.png', 500, 500)])
            ->assertSessionHas('success');
        $sf->refresh();
        $this->assertSame('Branded Shop', $sf->branding['display_name']);
        $this->assertSame('987654321', $sf->branding['pixel_id']);
        $this->assertSame('dummy-capi-value-2', Crypt::decryptString($sf->branding['capi_token_enc']));
        $this->assertSame(65.0, $sf->deliveryInside());
        Storage::disk('public')->assertExists($sf->branding['logo']);
        $logo = $sf->branding['logo'];

        // This legacy POST must not be a side door around the store-name
        // guard the wizard and the settings identity section both enforce.
        $this->actingAs($user)->post('/storefront/branding',
            array_merge($payload, ['display_name' => 'Scalenow Bd']))->assertSessionHas('error');
        $this->actingAs($user)->post('/storefront/branding',
            array_merge($payload, ['display_name' => 'Bkash Shop']))->assertSessionHas('error');
        $this->assertSame('Branded Shop', $sf->fresh()->branding['display_name']);

        $this->actingAs($user)->post('/storefront/branding',
            array_merge($payload, ['theme_color' => 'blue']))->assertSessionHasErrors('theme_color');
        $this->actingAs($user)->post('/storefront/branding',
            array_merge($payload, ['delivery_inside' => -1]))->assertSessionHasErrors('delivery_inside');

        // Blank CAPI keeps the stored token; remove_logo deletes the file.
        $this->actingAs($user)->post('/storefront/branding',
            array_merge($payload, ['capi_token' => '', 'remove_logo' => true]))->assertSessionHas('success');
        $sf->refresh();
        $this->assertSame('dummy-capi-value-2', Crypt::decryptString($sf->branding['capi_token_enc']));
        $this->assertNull($sf->branding['logo']);
        Storage::disk('public')->assertMissing($logo);
    }

    public function test_builder_blocks_post_sanitises_and_never_empties(): void
    {
        [$biz, $user] = $this->shop();
        $sf = $this->addressed($biz);
        $own = $this->product($biz);
        $blocks = [
            ['id' => 'h', 'type' => 'hero', 'data' => ['title' => '<b>Hero</b> Title', 'subtitle' => 'Sub',
                'image' => 'https://evil.example/x.png', 'cta_text' => 'Shop now', 'cta_product_id' => $own->id]],
            ['id' => 'g', 'type' => 'product_grid', 'data' => ['source' => 'all', 'count' => 99, 'title' => 'All products']],
            ['id' => 's', 'type' => 'product_single', 'data' => ['product_id' => $own->id]],
            ['id' => 'o', 'type' => 'price_offer', 'data' => ['title' => 'Offer', 'text' => '<p>Save</p><script>x</script>', 'product_id' => $own->id]],
            ['id' => 't', 'type' => 'testimonials', 'data' => ['title' => 'Reviews', 'items' => [['name' => 'Rahim', 'text' => 'Bhalo']]]],
            ['id' => 'f', 'type' => 'faq', 'data' => ['title' => 'Questions', 'items' => [['q' => 'COD?', 'a' => 'Yes']]]],
            ['id' => 'c', 'type' => 'countdown', 'data' => ['title' => 'Ends', 'ends_at' => now()->addDays(2)->format('Y-m-d H:i:s')]],
            ['id' => 'l', 'type' => 'legal', 'data' => ['kind' => 'return', 'title' => 'Return', 'text' => '<p>48h</p>']],
            ['id' => 'r', 'type' => 'order_form', 'data' => ['product_id' => $own->id, 'title' => 'Order']],
            ['id' => 'z', 'type' => 'invented', 'data' => ['title' => 'gone']],
        ];
        $this->actingAs($user)->post('/storefront/builder', ['blocks' => $blocks])->assertSessionHas('success');
        $saved = $sf->fresh()->blocks;
        $this->assertCount(9, $saved);
        $this->assertSame('Hero Title', $saved[0]['data']['title']);
        $this->assertNull($saved[0]['data']['image']); // external image URL refused
        $this->assertSame(24, $saved[1]['data']['count']);
        $this->assertStringNotContainsString('<script>', $saved[3]['data']['text']);

        // A payload that sanitises to nothing must not empty the shop
        // behind a "Page saved" flash.
        $this->actingAs($user)->post('/storefront/builder',
            ['blocks' => [['id' => 'z', 'type' => 'invented', 'data' => []]]])->assertSessionHas('error');
        $this->assertSame($saved, $sf->fresh()->blocks);
        $this->actingAs($user)->post('/storefront/builder', [])->assertSessionHasErrors('blocks');
        $this->actingAs($user)->post('/storefront/builder',
            ['blocks' => array_fill(0, 41, $blocks[0])])->assertSessionHasErrors('blocks');
        $this->assertSame($saved, $sf->fresh()->blocks);
    }

    // ------------------------------------------------- isolation / gates

    public function test_cross_shop_isolation_on_every_page_action_and_files(): void
    {
        [$bizA, $userA] = $this->shop(name: 'Shop A');
        [$bizB, $userB] = $this->shop(name: 'Shop B');
        $sfA = $this->addressed($bizA, 'shop-a-'.$bizA->id);
        $sfB = $this->addressed($bizB, 'shop-b-'.$bizB->id);
        $productB = $this->product($bizB, 'Secret B Product');
        $this->actingAs($userB)->post('/storefront/pages', ['name' => 'B Page', 'template' => 'store']);
        $pageB = $sfB->pages()->where('name', 'B Page')->firstOrFail();
        $this->actingAs($userB)->post('/storefront/pages/'.$pageB->id.'/publish')->assertSessionHas('success');
        $this->actingAs($userB)->postJson('/storefront/pages/'.$pageB->id.'/draft',
            ['design' => $this->design('B Hero Two')])->assertOk();
        $this->actingAs($userB)->post('/storefront/pages/'.$pageB->id.'/publish')->assertSessionHas('success');
        $versionB = $pageB->versions()->firstOrFail();
        $logoB = $this->actingAs($userB)->postJson('/storefront/logo',
            ['logo' => UploadedFile::fake()->image('b.png', 300, 300)])->assertOk()->json('path');

        // Every page action on B's page, as A: 404, and B is untouched.
        $id = $pageB->id;
        $this->actingAs($userA)->get('/storefront/pages/'.$id.'/edit')->assertNotFound();
        $this->actingAs($userA)->get('/storefront/pages/'.$id.'/preview')->assertNotFound();
        $this->actingAs($userA)->postJson('/storefront/pages/'.$id.'/draft', ['design' => $this->design('Hijack')])->assertNotFound();
        $this->actingAs($userA)->post('/storefront/pages/'.$id.'/publish')->assertNotFound();
        $this->actingAs($userA)->post('/storefront/pages/'.$id.'/duplicate')->assertNotFound();
        $this->actingAs($userA)->post('/storefront/pages/'.$id.'/pause')->assertNotFound();
        $this->actingAs($userA)->post('/storefront/pages/'.$id.'/resume')->assertNotFound();
        $this->actingAs($userA)->post('/storefront/pages/'.$id.'/restore/'.$versionB->id)->assertNotFound();
        $this->actingAs($userA)->delete('/storefront/pages/'.$id)->assertNotFound();
        // B's version id against A's own page is still a 404.
        $rootA = $sfA->rootPage();
        $this->actingAs($userA)->post('/storefront/pages/'.$rootA->id.'/restore/'.$versionB->id)->assertNotFound();
        $this->assertSame('live', $pageB->fresh()->status);
        $this->assertSame('B Hero Two', $pageB->fresh()->published_blocks['design']['copy']['heroTitle']);

        // A cannot adopt B's stored logo path - and so can never get a
        // later logo swap to delete B's file.
        $this->actingAs($userA)->post('/storefront/settings', ['section' => 'identity',
            'display_name' => 'Shop A', 'theme_color' => '#411550', 'logo' => $logoB])->assertSessionHas('error');
        $this->assertNotSame($logoB, $sfA->fresh()->branding['logo'] ?? null);
        $this->actingAs($userA)->postJson('/storefront/logo',
            ['logo' => UploadedFile::fake()->image('a.png', 300, 300)])->assertOk();
        Storage::disk('public')->assertExists($logoB);
        $this->assertSame($logoB, $sfB->fresh()->branding['logo']);

        // B's product id inside A's page renders nothing of B's.
        $this->actingAs($userA)->postJson('/storefront/pages/'.$rootA->id.'/draft', ['blocks' => [
            'version' => 2, 'blocks' => [
                ['id' => 'h', 'type' => 'hero', 'props' => ['title' => 'A Hero', 'hidden' => false]],
                ['id' => 'p', 'type' => 'products', 'props' => ['product_ids' => [$productB->id], 'title' => 'Picks']],
            ]]])->assertOk();
        $html = $this->actingAs($userA)->get('/storefront/pages/'.$rootA->id.'/preview')->assertOk()->getContent();
        $this->assertStringNotContainsString('Secret B Product', $html);

        // Lists and settings only ever show the own shop.
        $this->actingAs($userA)->get('/storefront/pages')->assertOk()
            ->assertInertia(fn ($p) => $p->has('pages', 1));
        $this->actingAs($userA)->getJson('/storefront/state')
            ->assertJson(['subdomain' => 'shop-a-'.$bizA->id]);
    }

    public function test_zero_balance_is_view_only_and_guests_are_out(): void
    {
        [$biz, $user] = $this->shop(0);
        $sf = $this->addressed($biz);
        $root = $sf->rootPage();
        foreach (['/storefront', '/storefront/pages', '/storefront/settings', '/storefront/setup',
            '/storefront/pages/'.$root->id.'/edit', '/storefront/pages/'.$root->id.'/preview'] as $url) {
            $this->actingAs($user)->get($url)->assertOk();
        }
        $this->actingAs($user)->getJson('/storefront/state')->assertOk();
        // Every mutation is refused until top-up; nothing changes.
        $this->actingAs($user)->post('/storefront/pages', ['name' => 'Nope Page', 'template' => 'store'])
            ->assertSessionHas('error');
        $this->actingAs($user)->postJson('/storefront/pages/'.$root->id.'/draft',
            ['design' => $this->design('Nope')])->assertStatus(402);
        $this->actingAs($user)->post('/storefront/settings', ['section' => 'delivery',
            'delivery_inside' => 1, 'delivery_outside' => 1])->assertSessionHas('error');
        $this->actingAs($user)->post('/storefront/publish')->assertSessionHas('error');
        $this->assertSame(1, $sf->pages()->count());
        $this->assertSame('draft', $sf->fresh()->status);
        // The wizard draft itself stays open at zero (paying is what
        // publish waits for, not walking the steps).
        $this->actingAs($user)->postJson('/storefront/onboarding',
            ['step' => 3, 'payload' => ['name' => 'Still Drafting']])->assertOk();

        auth()->logout();
        foreach (['/storefront', '/storefront/pages', '/storefront/settings', '/storefront/setup', '/storefront/wizard'] as $url) {
            $this->get($url)->assertRedirect();
        }
        $this->getJson('/storefront/state')->assertUnauthorized();
        $this->getJson('/storefront/availability?slug=free-name')->assertUnauthorized();
    }

    // ------------------------------------------------- admin

    public function test_admin_full_crud_in_his_own_shop_points_stay_zero(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        foreach (['/storefront', '/storefront/pages', '/storefront/settings', '/storefront/setup'] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
        $biz = Business::where('public_id', ShopContext::ADMIN_SHOP)->firstOrFail();
        $sf = Storefront::where('business_id', $biz->id)->firstOrFail();
        $root = $sf->rootPage();
        $this->assertNotNull($root);
        $this->actingAs($admin)->getJson('/storefront/state')->assertOk()
            ->assertJson(['hasStore' => true, 'subdomain' => $sf->subdomain]);

        // Create -> draft -> preview -> publish -> pause -> resume -> duplicate -> delete.
        $this->actingAs($admin)->post('/storefront/pages', ['name' => 'Admin Landing', 'template' => 'noksha'])
            ->assertSessionHas('success');
        $page = $sf->pages()->where('name', 'Admin Landing')->firstOrFail();
        $this->actingAs($admin)->get('/storefront/pages/'.$page->id.'/edit')->assertOk();
        $this->actingAs($admin)->postJson('/storefront/pages/'.$page->id.'/draft',
            ['design' => $this->design('Admin Hero')])->assertOk();
        $this->assertStringContainsString('Admin Hero',
            $this->actingAs($admin)->get('/storefront/pages/'.$page->id.'/preview')->assertOk()->getContent());
        $this->actingAs($admin)->post('/storefront/pages/'.$page->id.'/publish')->assertSessionHas('success');
        $this->actingAs($admin)->post('/storefront/pages/'.$page->id.'/pause')->assertSessionHas('success');
        $this->assertSame('paused', $page->fresh()->status);
        $this->actingAs($admin)->post('/storefront/pages/'.$page->id.'/resume')->assertSessionHas('success');
        $this->actingAs($admin)->post('/storefront/pages/'.$page->id.'/duplicate')->assertSessionHas('success');
        $copy = $sf->pages()->where('name', 'Admin Landing (copy)')->firstOrFail();
        $this->actingAs($admin)->delete('/storefront/pages/'.$copy->id)->assertSessionHas('success');

        // Store publish / unpublish, settings, uploads, builder blocks.
        $this->actingAs($admin)->post('/storefront/pages/'.$root->id.'/publish')->assertSessionHas('success');
        $this->actingAs($admin)->post('/storefront/publish')->assertSessionHas('success');
        $this->assertSame('published', $sf->fresh()->status);
        $this->actingAs($admin)->get('/storefront/published')->assertOk();
        $this->actingAs($admin)->post('/storefront/unpublish')->assertSessionHas('success');
        $this->actingAs($admin)->post('/storefront/settings', ['section' => 'identity',
            'display_name' => 'Scalenow Bd', 'theme_color' => '#411550'])->assertSessionHas('success');
        $this->actingAs($admin)->post('/storefront/settings', ['section' => 'contact',
            'phone' => '01733333333'])->assertSessionHas('success');
        $this->actingAs($admin)->post('/storefront/settings', ['section' => 'delivery',
            'delivery_inside' => 60, 'delivery_outside' => 120])->assertSessionHas('success');
        $this->actingAs($admin)->post('/storefront/settings', ['section' => 'tracking',
            'pixel_id' => '111'])->assertSessionHas('success');
        $this->actingAs($admin)->postJson('/storefront/logo',
            ['logo' => UploadedFile::fake()->image('admin.png', 400, 400)])->assertOk();
        $this->actingAs($admin)->postJson('/storefront/images',
            ['image' => UploadedFile::fake()->image('admin-hero.jpg', 1200, 600)])->assertOk();
        $this->actingAs($admin)->post('/storefront/builder', ['blocks' => [
            ['id' => 'h', 'type' => 'hero', 'data' => ['title' => 'Admin blocks']],
        ]])->assertSessionHas('success');
        $this->actingAs($admin)->getJson('/storefront/availability?slug=some-free-name')
            ->assertOk()->assertJson(['state' => 'available']);
        // His link is already set, but the wizard still opens prefilled
        // (owner rule 2026-12-20); a re-claim of another link stays shut.
        $this->actingAs($admin)->get('/storefront/wizard')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Storefront/Wizard'));
        $this->actingAs($admin)->post('/storefront/subdomain', ['subdomain' => 'admin-new-name'])
            ->assertSessionHas('error');

        // No decision invented here: the admin shop's points stay 0 and
        // no purchase was faked for it.
        $wallet = BusinessWallet::where('business_id', $biz->id)->first();
        $this->assertSame(0, (int) ($wallet?->balance ?? 0));
        $this->assertNull($wallet?->first_purchase_at);
    }

    public function test_admin_view_as_seller_full_power_own_shop_untouched(): void
    {
        [$biz, $user] = $this->shop();
        $sf = $this->addressed($biz);
        $admin = User::factory()->platformAdmin()->create();
        $this->actingAs($admin)->get('/storefront/pages')->assertOk(); // his own shop exists
        $adminBiz = Business::where('public_id', ShopContext::ADMIN_SHOP)->firstOrFail();
        $adminPages = Storefront::where('business_id', $adminBiz->id)->firstOrFail()->pages()->count();

        $this->actingAs($admin)->post(route('platform.viewAs.enter', $biz));
        $this->actingAs($admin)->getJson('/storefront/state')
            ->assertJson(['subdomain' => 'shop-'.$biz->id]);
        $this->actingAs($admin)->post('/storefront/pages', ['name' => 'Admin Made', 'template' => 'store'])
            ->assertSessionHas('success');
        $page = $sf->pages()->where('name', 'Admin Made')->firstOrFail();
        $this->actingAs($admin)->postJson('/storefront/pages/'.$page->id.'/draft',
            ['design' => $this->design('Made For Seller')])->assertOk();
        $this->actingAs($admin)->post('/storefront/pages/'.$page->id.'/publish')->assertSessionHas('success');
        $this->actingAs($admin)->post('/storefront/settings', ['section' => 'delivery',
            'delivery_inside' => 55, 'delivery_outside' => 115])->assertSessionHas('success');
        $this->assertSame(55.0, $sf->fresh()->deliveryInside());
        // No platform-name exemption inside a seller shop.
        $this->actingAs($admin)->post('/storefront/settings', ['section' => 'identity',
            'display_name' => 'Scalenow Bd', 'theme_color' => '#411550'])->assertSessionHas('error');
        $this->actingAs($admin)->post('/storefront/branding', ['display_name' => 'Scalenow Bd',
            'theme_color' => '#411550', 'delivery_inside' => 55, 'delivery_outside' => 115])
            ->assertSessionHas('error');

        $this->assertSame($adminPages,
            Storefront::where('business_id', $adminBiz->id)->firstOrFail()->pages()->count());
        $this->assertSame(500, (int) BusinessWallet::where('business_id', $biz->id)->value('balance'));
    }
}
