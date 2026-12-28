<?php

namespace Tests\Feature;

use App\Jobs\ProcessVoiceMessageJob;
use App\Models\Business;
use App\Models\ChannelConnection;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\Product;
use App\Models\SellerSetting;
use App\Models\User;
use App\Services\AiTalkerService;
use App\Services\MetaGraphService;
use App\Services\RuleBrainService;
use App\Services\RuralAddressParser;
use App\Services\SettingsService;
use App\Support\ShopContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RuralTikTokVoiceGalleryAndExitViewTest extends TestCase
{
    use RefreshDatabase;

    private function seedSitaraShop(): array
    {
        $adminShop = Business::create(['name' => 'Scalenow Bd', 'public_id' => ShopContext::ADMIN_SHOP, 'status' => 'approved']);
        $biz = Business::create(['name' => 'Sitara Fashion', 'public_id' => 'sitara-'.uniqid(), 'status' => 'approved']);
        $admin = User::factory()->create(['business_id' => null, 'is_platform_admin' => true, 'role' => 'admin', 'is_owner' => true]);
        $seller = User::factory()->create(['business_id' => $biz->id, 'is_platform_admin' => false, 'role' => 'admin', 'is_owner' => true]);

        SellerSetting::updateOrCreate(
            ['business_id' => $biz->id],
            ['zernio_connect_enabled' => true, 'tiktok_enabled' => true, 'ai_pipeline_mode' => 'legacy'],
        );
        $s = app(SettingsService::class);
        $s->set("ai.{$biz->id}.autonomy", ['facebook' => 'draft', 'tiktok' => 'draft', 'whatsapp' => 'draft']);
        $s->set("business.{$biz->id}.default_delivery_cost", 100);
        $s->set("business.{$biz->id}.default_delivery_cost_outside", 150);

        $product = Product::create([
            'business_id' => $biz->id,
            'name' => '৩ পিস ১২০০ টাকা',
            'sku' => 'WOO-326',
            'price' => 1200,
            'stock_qty' => 200,
            'is_active' => true,
            'image' => 'products/main-3pc.jpg',
            'gallery' => ['products/orig-1.jpg', 'products/orig-2.jpg'],
        ]);

        return [$biz, $admin, $seller, $product, $adminShop];
    }

    public function test_admin_view_as_exit_permanently_exits_even_if_stale_session_poll_overwrites(): void
    {
        [$biz, $admin] = $this->seedSitaraShop();

        // Enter View-as-Seller
        $this->actingAs($admin)->post("/admin/sellers/{$biz->id}/view")->assertRedirect('/dashboard');
        $this->assertSame($biz->id, session(ShopContext::SESSION_BUSINESS));
        $startedAt = session(ShopContext::SESSION_STARTED);
        $startedPrecise = session(ShopContext::SESSION_STARTED_PRECISE);

        // Exit View-as-Seller
        $this->actingAs($admin)->post('/admin/view-as/exit')->assertRedirect('/admin/sellers');
        $this->assertNull(session(ShopContext::SESSION_BUSINESS));

        // Simulate a concurrent in-flight /sidebar-counts poll overwriting stale view_as.* back into DB session!
        $res = $this->actingAs($admin)->withSession([
            ShopContext::SESSION_BUSINESS => $biz->id,
            ShopContext::SESSION_STARTED => $startedAt,
            ShopContext::SESSION_STARTED_PRECISE => $startedPrecise,
            ShopContext::SESSION_ADMIN => $admin->id,
        ])->getJson('/sidebar-counts')->assertOk();

        // Tombstone MUST have defeated the zombie session and cleared view-as!
        $this->assertNull(session(ShopContext::SESSION_BUSINESS));
        $this->assertSame(0, $res->json('messages_inbox'));
    }

    public function test_extra_gallery_photos_upload_stores_real_files_and_ai_sends_original_photos(): void
    {
        Storage::fake('public');
        [$biz, , $seller, $product] = $this->seedSitaraShop();

        $file1 = UploadedFile::fake()->image('orig-front.jpg', 400, 400);
        $file2 = UploadedFile::fake()->image('orig-fabric.png', 400, 400);

        $res = $this->actingAs($seller)->patch("/inventory/products/{$product->id}", [
            'name' => $product->name,
            'sku' => $product->sku,
            'price' => 1200,
            'stock_qty' => 200,
            'gallery' => [],
            'gallery_files' => [$file1, $file2],
        ]);
        $res->assertRedirect();

        $product->refresh();
        $this->assertIsArray($product->gallery);
        $this->assertCount(2, $product->gallery);
        foreach ($product->gallery as $p) {
            Storage::disk('public')->assertExists($p);
        }

        // Now a TikTok customer asks for original product photos
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'external_id' => 'tt-photo-cust',
            'customer_name' => 'user991122',
            'last_inbound_at' => now(),
        ]);

        $reply = app(RuleBrainService::class)->handleIncoming($conv, 'কাপড়ের অরিজিনাল ছবি দেন ভাই', ['external_id' => 'in-photo-1']);
        $this->assertNotNull($reply);
        $this->assertSame('image', $reply->attachment_type);
        $this->assertCount(2, (array) ($reply->attachment_meta['all_urls'] ?? []));
        $this->assertStringContainsString('অরিজিনাল ছবি', (string) $reply->body);
        $this->assertStringContainsString('1,300', (string) $reply->body); // 1200 + 100 inside
        $this->assertStringContainsString('1,350', (string) $reply->body); // 1200 + 150 outside
    }

    public function test_tiktok_voice_message_from_zernio_cdn_downloads_transcribes_and_generates_reply(): void
    {
        Storage::fake('public');
        [$biz] = $this->seedSitaraShop();

        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'external_id' => 'tt-voice-cust',
            'customer_name' => 'user778899',
            'last_inbound_at' => now(),
        ]);

        $voiceMsg = ChatMessage::create([
            'business_id' => $biz->id,
            'conversation_id' => $conv->id,
            'direction' => 'in',
            'sender' => 'customer',
            'body' => '',
            'status' => 'sent',
            'attachment_type' => 'audio',
            'attachment_meta' => [
                'url' => 'https://media.zernio.com/tiktok-dm-media/voice-note-123.m4a',
                'mime' => 'audio/mp4',
            ],
        ]);

        app(SettingsService::class)->set('ai.talker', [
            'enabled' => true,
            'normal_provider' => 'gemini',
            'normal_model' => 'gemini-2.5-flash',
            'gemini_key_enc' => \App\Services\MetaGraphService::encrypt('test-gemini-key-1234'),
        ]);

        Http::fake([
            'media.zernio.com/*' => Http::response('FAKE_M4A_AUDIO_BYTES', 200, ['Content-Type' => 'audio/mp4']),
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'ভাই ৩ পিস ১২০০ টাকাটার দাম কত পরবে?']]],
                ]],
                'usageMetadata' => ['promptTokenCount' => 120, 'candidatesTokenCount' => 25],
            ], 200),
        ]);

        (new ProcessVoiceMessageJob($voiceMsg->id))->handle(
            app(RuleBrainService::class),
            app(MetaGraphService::class),
            app(AiTalkerService::class),
        );

        $voiceMsg->refresh();
        $this->assertNotNull($voiceMsg->attachment_path);
        Storage::disk('public')->assertExists($voiceMsg->attachment_path);
        $this->assertSame('ভাই ৩ পিস ১২০০ টাকাটার দাম কত পরবে?', $voiceMsg->meta['transcript'] ?? null);

        $aiReply = ChatMessage::where('conversation_id', $conv->id)->where('direction', 'out')->latest('id')->first();
        $this->assertNotNull($aiReply, 'Voice transcript must produce an AI reply/draft');
        $this->assertStringContainsString('1,200', (string) $aiReply->body);
        $this->assertStringContainsString('1,300', (string) $aiReply->body);
        $this->assertStringContainsString('1,350', (string) $aiReply->body);
    }

    public function test_tiktok_default_chips_and_price_query_show_item_price_delivery_and_total(): void
    {
        [$biz] = $this->seedSitaraShop();
        $brain = app(RuleBrainService::class);

        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'external_id' => 'tt-chip-cust',
            'customer_name' => 'user554433',
            'last_inbound_at' => now(),
        ]);

        // 1. Built-in TikTok 1-tap default chip
        $r1 = $brain->handleIncoming($conv, 'কিভাবে বুকিং করতে হয়?', ['external_id' => 'chip-1']);
        $this->assertNotNull($r1);
        $this->assertFalse((bool) $conv->fresh()->needs_human);
        $this->assertStringContainsString('1,200', (string) $r1->body);
        $this->assertStringContainsString('1,300', (string) $r1->body);
        $this->assertStringContainsString('1,350', (string) $r1->body);
        $this->assertStringContainsString('গ্রামের নাম', (string) $r1->body);

        // 2. Price question must show item price + delivery charge + total
        $conv2 = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'external_id' => 'tt-price-cust',
            'customer_name' => 'Rahim',
            'last_inbound_at' => now(),
        ]);
        $r2 = $brain->handleIncoming($conv2, 'দাম কত?', ['external_id' => 'price-1']);
        $this->assertNotNull($r2);
        $this->assertStringContainsString('1,200', (string) $r2->body);
        $this->assertStringContainsString('100', (string) $r2->body);
        $this->assertStringContainsString('1,300', (string) $r2->body);
        $this->assertStringContainsString('150', (string) $r2->body);
        $this->assertStringContainsString('1,350', (string) $r2->body);
    }

    public function test_rural_five_field_collection_enforces_village_thana_district_phone_and_name_across_messy_messages(): void
    {
        [$biz] = $this->seedSitaraShop();
        $brain = app(RuleBrainService::class);
        $parser = app(RuralAddressParser::class);

        // Parser unit checks
        $this->assertTrue($parser->isSyntheticName('user1482232415156'));
        $this->assertTrue($parser->isSyntheticName('md248979'));
        $this->assertTrue($parser->isSyntheticName('.1414526'));
        $this->assertFalse($parser->isSyntheticName('মোঃ করিম মিয়া'));

        // Multi-turn rural TikTok customer with synthetic handle
        $conv = Conversation::create([
            'business_id' => $biz->id,
            'channel' => 'tiktok',
            'external_id' => 'tt-rural-1',
            'customer_name' => 'user1482232415156',
            'last_inbound_at' => now(),
        ]);

        // Turn 1: Customer wants to order, gives phone + thana + district, FORGETS village and real name!
        $r1 = $brain->handleIncoming($conv, 'নিতে চাই 01712345678 থানা শেরপুর জেলা বগুড়া', ['external_id' => 'r-1']);
        $this->assertNotNull($r1);
        $this->assertSame('collect_question', $r1->meta['kind'] ?? null);
        $this->assertStringContainsString('নাম', (string) $r1->body);
        $this->assertStringContainsString('গ্রামের নাম', (string) $r1->body);

        // Turn 2: Customer sends ONLY their real name
        $r2 = $brain->handleIncoming($conv->fresh(), 'মোঃ রফিকুল ইসলাম', ['external_id' => 'r-2']);
        $this->assertNotNull($r2);
        $this->assertSame('collect_question', $r2->meta['kind'] ?? null);
        // Now ONLY village is missing — must specifically ask for village!
        $this->assertStringContainsString('গ্রামের নাম', (string) $r2->body);
        $this->assertSame('মোঃ রফিকুল ইসলাম', $conv->fresh()->customer_name);

        // Turn 3: Customer finally gives village name ("মির্জাপুর বাজার") -> FULL ORDER SUMMARY with breakdown!
        $r3 = $brain->handleIncoming($conv->fresh(), 'মির্জাপুর বাজার', ['external_id' => 'r-3']);
        $this->assertNotNull($r3);
        $this->assertSame('order_summary', $r3->meta['kind'] ?? null);
        $this->assertStringContainsString('মোঃ রফিকুল ইসলাম', (string) $r3->body);
        $this->assertStringContainsString('01712345678', (string) $r3->body);
        $this->assertStringContainsString('মির্জাপুর বাজার', (string) $r3->body);
        $this->assertStringContainsString('শেরপুর', (string) $r3->body);
        $this->assertStringContainsString('বগুড়া', (string) $r3->body);
        $this->assertStringContainsString('পণ্যের দাম: 1,200 টাকা', (string) $r3->body);
        $this->assertStringContainsString('ডেলিভারি চার্জ: 150 টাকা', (string) $r3->body);
        $this->assertStringContainsString('মোট: 1,350 টাকা', (string) $r3->body);
    }
}
